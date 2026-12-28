<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\VerificationCodes;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Actions\ReceivePartnerPurchase;
use App\Domain\Inventory\Actions\ReleaseExpiredReservations;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockAllocation;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockAllocations;
use App\Domain\Order\Actions\AmendOrder;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\ConfirmCodOrder;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Actions\SendCodConfirmationCode;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\RevisionAdjustmentKind;
use App\Domain\Order\Enums\RevisionLineChange;
use App\Domain\Order\Enums\RevisionPaymentConsequence;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Queries\CodConfirmationState;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\Actions\DeleteProductFromWebsite;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * The Order Details editor's one save (D38, amended 2026-11-26): customer,
 * address, lines, prices, discount and delivery as one applied revision —
 * priced on the server, stock through the reservations, money followed, the
 * Partner's profit recalculated.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    websiteTestFee(FeeType::WebsiteDelivery, 0);
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
    Http::preventStrayRequests();
    Http::fake(['*sslcommerz*' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1'])]);

    $this->product = websiteTestProduct();
    $this->other = websiteTestProduct(['name' => 'Silk scarf']);
    $warehouse = Warehouse::create(['code' => 'AMD', 'name' => 'Dhaka', 'is_default' => true]);
    StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->product->id, 'available' => 50]);
    StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->other->id, 'available' => 50]);
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ProductPublishLimit->value => null]);
    $this->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['sms_verification_enabled' => false]);
    amendOrderList($this->website, $this->account, $this->product, '2600.00');
    amendOrderList($this->website, $this->account, $this->other, '3000.00');
});

function amendOrderList(Website $website, BusinessAccount $account, Product $product, string $price): void
{
    WebsiteProduct::create([
        'website_id' => $website->id, 'business_account_id' => $account->id, 'product_id' => $product->id,
        'status' => WebsiteProductStatus::Published, 'sync_status' => WebsiteSyncStatus::Pending, 'currency_code' => 'BDT',
        'price' => Money::fromDecimal($price, Currency::BDT), 'published_at' => now(),
    ]);
}

function amendOrderPlace(int $quantity = 2, string $method = 'cod', ?string $coupon = null, string $discount = '0.00'): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    $total = $money('2600.00')->multipliedBy($quantity);

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website, new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(), reference: 'SF-AM-'.Str::upper(Str::random(6)), idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address, billingAddress: $address,
        items: [['sku' => test()->product->sku, 'quantity' => $quantity]], claimedUnitPrices: [$money('2600.00')],
        claimedTotals: ['subtotal' => $total, 'discount' => $money($discount), 'shipping' => $money('0.00'), 'tax' => $money('0.00'), 'grand_total' => $total->minus($money($discount))],
        paymentMethod: $method,
        couponCode: $coupon,
    ));

    return $order->refresh();
}

/**
 * @param  list<array{id: string|null, sku: string|null, quantity: int, unit_price: string|null}>|null  $lines
 * @param  array<string, mixed>  $extra
 */
function amendOrderRequest(Order $order, ?array $lines = null, array $extra = []): OrderAmendment
{
    return new OrderAmendment(
        details: new OrderDetailsRevision(
            customer: $extra['customer'] ?? [],
            shippingAddress: $extra['shipping_address'] ?? [],
            billingAddress: [],
            customerNote: null,
            noteGiven: false,
            reason: $extra['reason'] ?? 'Customer called to change the order.',
            internalNote: null,
            baseRevision: $extra['base'] ?? $order->refresh()->revision_number,
            idempotencyKey: $extra['key'] ?? (string) Str::uuid(),
        ),
        lines: $lines,
        discount: $extra['discount'] ?? null,
        delivery: $extra['delivery'] ?? null,
        passwordConfirmed: $extra['password'] ?? false,
        twoFactorEnabled: $extra['password'] ?? false,
    );
}

function amendOrderLine(Order $order, int $quantity, ?string $unitPrice = null): array
{
    return ['id' => $order->items()->first()->public_id, 'sku' => null, 'quantity' => $quantity, 'unit_price' => $unitPrice];
}

function amendOrderApply(Order $order, OrderAmendment $request, ?User $actor = null): OrderRevision
{
    return app(AmendOrder::class)->handle($actor ?? test()->staff, $order->refresh(), $request);
}

describe('what an order must keep', function () {
    it('refuses a staff edit that leaves the name, mobile number or address empty', function (array $extra, string $field) {
        $order = amendOrderPlace(2);

        expect(fn () => amendOrderApply($order, amendOrderRequest($order, null, $extra)))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->field)->toBe($field));

        expect($order->refresh()->revision_number)->toBe(0);
    })->with([
        'the name' => [['customer' => ['name' => '']], 'customer.name'],
        'the mobile number' => [['customer' => ['mobile' => ' ']], 'customer.mobile'],
        'the address' => [['shipping_address' => ['line1' => '']], 'shipping_address.line1'],
    ]);
});

describe('lines and stock', function () {
    it('changes a quantity by superseding the line, moving its stock and the unpaid payment with it', function () {
        $order = amendOrderPlace(2);
        $old = $order->items()->first();
        $oldReservation = $old->stockReservation;

        $revision = amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        $order->refresh();
        $line = $order->items()->sole();

        expect($order->total->toDecimal())->toBe('7800.00')
            ->and($order->payment->amount->toDecimal())->toBe('7800.00')
            ->and($order->payment->allocationsBalance())->toBeTrue()
            ->and($line->quantity)->toBe(3)
            ->and($line->introduced_by_revision_id)->toBe($revision->id)
            ->and($line->platform_retained_amount?->toDecimal())->toBe('7500.00')
            ->and($old->refresh()->superseded_by_revision_id)->toBe($revision->id)
            // Central stock the confirmed order had committed: the two units go
            // back to sale, three are held for the new line.
            ->and($oldReservation->refresh()->status)->toBe(StockReservationStatus::Committed)
            ->and($line->stockReservation->quantity)->toBe(3)
            ->and(StockItem::query()->where('product_id', $this->product->id)->first()->only(['available', 'processing']))->toBe(['available' => 47, 'processing' => 3])
            ->and($revision->payment_consequence)->toBe(RevisionPaymentConsequence::CodAmountUpdated)
            ->and($revision->total_difference->toDecimal())->toBe('2600.00')
            ->and($revision->lines()->sole()->change)->toBe(RevisionLineChange::QuantityChanged)
            ->and($revision->adjustments()->pluck('kind')->all())->toContain(RevisionAdjustmentKind::StockReturnedFromProcessing, RevisionAdjustmentKind::StockReserved, RevisionAdjustmentKind::PaymentAmountUpdated)
            ->and($revision->stock_difference)->toBe([['sku' => $line->sku, 'before' => 2, 'after' => 3]]);
    });

    it('changes an order whose product was deleted from the website since', function () {
        $order = amendOrderPlace(2);
        $selection = WebsiteProduct::query()->where('product_id', $this->product->id)->sole();
        app(DeleteProductFromWebsite::class)->handle($selection, $this->staff);

        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        expect($order->refresh()->total->toDecimal())->toBe('7800.00')
            ->and($order->items()->sole()->website_product_id)->toBe($selection->id);
    });

    it('adds a product at the website\'s price and removes another', function () {
        $order = amendOrderPlace(2);

        $revision = amendOrderApply($order, amendOrderRequest($order, [
            ['id' => null, 'sku' => $this->other->sku, 'quantity' => 1, 'unit_price' => null],
        ]));

        $order->refresh();

        expect($order->items()->pluck('sku')->all())->toBe([$this->other->sku])
            ->and($order->total->toDecimal())->toBe('3000.00')
            ->and($order->allItems()->count())->toBe(2)
            ->and($revision->lines()->pluck('change')->map->value->sort()->values()->all())->toBe(['added', 'removed'])
            ->and(StockItem::query()->where('product_id', $this->product->id)->value('available'))->toBe(50)
            ->and(StockItem::query()->where('product_id', $this->other->id)->value('available'))->toBe(49);
    });

    it('keeps a coupon\'s discount on the line it was given for when another line is added (D44)', function () {
        $coupon = $this->website->coupons()->create(['code' => 'EID400', 'type' => 'fixed', 'amount_off' => Money::fromDecimal('400.00', Currency::BDT), 'currency_code' => 'BDT', 'applies_to' => 'products']);
        $coupon->products()->sync([$this->product->id]);
        $order = amendOrderPlace(2, coupon: 'EID400', discount: '400.00');

        amendOrderApply($order, amendOrderRequest($order, [
            amendOrderLine($order, 2),
            ['id' => null, 'sku' => $this->other->sku, 'quantity' => 1, 'unit_price' => null],
        ]));

        $lines = $order->refresh()->items()->get()->keyBy('sku');

        expect($lines[$this->product->sku]->discount->toDecimal())->toBe('400.00')
            ->and($lines[$this->other->sku]->discount->toDecimal())->toBe('0.00')
            ->and($order->discount->toDecimal())->toBe('400.00')
            ->and($order->total->toDecimal())->toBe('7800.00');
    });

    it('refuses more units than there is stock for, and changes nothing', function () {
        $order = amendOrderPlace(2);
        $buckets = fn () => StockItem::query()->where('product_id', $this->product->id)->first()->only(['available', 'reserved', 'processing']);
        $before = $buckets();

        expect(fn () => amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 60)])))
            ->toThrow(OrderRevisionRefused::class, __('orders.revision.refused.insufficient_stock', ['sku' => $this->product->sku, 'quantity' => 60]));

        expect($order->refresh()->total->toDecimal())->toBe('5200.00')
            ->and(OrderRevision::query()->where('order_id', $order->id)->count())->toBe(0)
            ->and($buckets())->toBe($before);
    });
});

describe('the Partner\'s own stock and profit', function () {
    it('releases a Conditional Partner\'s hold and takes the new quantity from their lots, oldest first, charging no purchase cost again', function () {
        $this->account->forceFill(['account_type' => AccountType::Conditional])->save();
        foreach ([[1, '1000.00', '2026-10-01'], [4, '1200.00', '2026-10-05']] as [$quantity, $unit, $paidAt]) {
            $purchase = Order::factory()->create(['business_account_id' => $this->account->id, 'wholesale_destination' => WholesaleDestination::Warehouse, 'paid_at' => CarbonImmutable::parse($paidAt)]);
            $price = Money::fromDecimal($unit, Currency::BDT);
            $purchase->items()->create([
                'line_number' => 1, 'product_id' => $this->product->id, 'sku' => $this->product->sku, 'product_name' => 'x', 'quantity' => $quantity,
                'currency_code' => 'BDT', 'unit_price' => $price, 'line_subtotal' => $price->multipliedBy($quantity), 'line_total' => $price->multipliedBy($quantity),
            ]);
            app(ReceivePartnerPurchase::class)->handle($purchase->refresh());
        }
        $order = amendOrderPlace(2);
        $held = $order->items()->first()->stockReservation;

        $preview = app(AmendOrder::class)->preview($this->staff, $order, amendOrderRequest($order, [amendOrderLine($order, 3)]));
        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        $line = $order->refresh()->items()->sole();
        expect($held->refresh()->status)->toBe(StockReservationStatus::Released)
            ->and($line->stockReservation->isPartnerSourced())->toBeTrue()
            ->and($line->stockReservation->status)->toBe(StockReservationStatus::Active)
            ->and($line->platform_retained_amount)->toBeNull()
            // 1 × ৳1,000 + 2 × ৳1,200: the oldest lot first, already paid for (formula 4).
            ->and($preview['profit']['prepaid_cost']['amount'])->toBe('3400.00')
            ->and($preview['profit']['product_base_price']['amount'])->toBe('0.00')
            // Only the 1% Platform fee on the ৳7,800 of products comes off.
            ->and($preview['profit']['platform_fee']['amount'])->toBe('78.00')
            ->and($preview['profit']['partner_profit']['amount'])->toBe('7722.00');
    });

    it('settles the Partner\'s profit on the amended lines', function () {
        $order = amendOrderPlace(2);
        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        $order->refresh();
        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }
        $profit = app(SettleStorefrontProfit::class)->confirmCodCollection($this->staff, $order->refresh(), $order->total);

        // Three units at the ৳1,500 wholesale price, less the 1% Platform fee (৳78).
        expect($profit->selling_amount?->toDecimal())->toBe('7800.00')
            ->and($profit->cost_amount?->toDecimal())->toBe('4500.00')
            ->and($profit->profit_amount?->toDecimal())->toBe('3222.00');
    });
});

describe('prices and money', function () {
    it('asks for a confirmed password before changing a price, then reprices on the server', function () {
        $order = amendOrderPlace(2);

        try {
            amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 2, '2550.00')]));
            $this->fail('A price change went through without confirmation.');
        } catch (OrderRevisionRefused $refused) {
            expect($refused->refusal)->toBe('confirmation_required');
        }

        $revision = amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 2, '2550.00')], ['password' => true]));

        expect($order->refresh()->total->toDecimal())->toBe('5100.00')
            ->and($revision->sections)->toContain('pricing')
            ->and($revision->lines()->sole()->change)->toBe(RevisionLineChange::PriceChanged);
    });

    it('shares an order discount exactly and charges the delivery charge on top', function () {
        $order = amendOrderPlace(2);

        amendOrderApply($order, amendOrderRequest($order, null, ['discount' => '200.00', 'delivery' => '100.00', 'password' => true]));

        $order->refresh();
        $line = $order->items()->sole();

        expect($order->subtotal->toDecimal())->toBe('5200.00')
            ->and($order->discount->toDecimal())->toBe('200.00')
            ->and($order->delivery->toDecimal())->toBe('100.00')
            ->and($order->total->toDecimal())->toBe('5100.00')
            ->and($line->discount->toDecimal())->toBe('200.00')
            ->and($order->payment->amount->toDecimal())->toBe('5100.00');
    });

    it('lists a price change in the revision history as money, without Banij\'s own record keys', function () {
        config(['inertia.ssr.enabled' => false]);
        $order = amendOrderPlace(2);

        amendOrderApply($order, amendOrderRequest($order, null, ['discount' => '200.00', 'delivery' => '100.00', 'password' => true]));

        $this->actingAs($this->staff)
            ->get(route('admin.orders.show', $order->public_id))
            ->assertOk()
            ->assertInertia(function ($page) {
                $changes = collect($page->toArray()['props']['revision']['history'][0]['changes'])->keyBy('field');

                expect($changes['discount']['before'])->toBe('৳0.00')
                    ->and($changes['discount']['after'])->toBe('৳200.00')
                    ->and($changes['total']['after'])->toBe('৳5,100.00')
                    ->and($changes->keys())->not->toContain('delivery_fee_rule_id')
                    ->and($changes->keys())->not->toContain('delivery_district_id');
            });
    });

    it('gives units set aside for the business back to it when a confirmed order is edited', function () {
        $stock = StockItem::query()->where('product_id', $this->product->id)->sole();
        app(StockAllocations::class)->allocate($stock, $this->account, 20);
        $order = amendOrderPlace(5, 'online');
        $payment = $order->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'am-'.Str::random(6)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());

        amendOrderApply($order->refresh(), amendOrderRequest($order, [amendOrderLine($order, 3)]));

        expect(StockAllocation::query()->sole()->quantity)->toBe(17)
            ->and([$stock->refresh()->available, $stock->allocated, $stock->processing])->toBe([30, 17, 3]);
    });

    // Found 2026-12-27: changed while on hold, an order still waiting for its customer had
    // its stock taken as if they had confirmed or paid, so afterwards they could not.
    it('keeps what a held order waiting for its customer needs, however long, and lets them go on', function (string $method) {
        $this->website->forceFill(['sms_verification_enabled' => true])->save();
        $order = amendOrderPlace(2, $method);
        app(HoldOrder::class)->handle($order, $this->staff, 'The customer wants one more.');
        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));
        $line = $order->refresh()->items()->sole();
        $shelf = fn () => StockItem::query()->where('product_id', $this->product->id)->first()->only(['available', 'reserved', 'processing']);

        expect($order->status)->toBe(OrderStatus::OnHold)
            ->and($line->stockReservation->status)->toBe(StockReservationStatus::Active)
            ->and($shelf())->toBe(['available' => 47, 'reserved' => 3, 'processing' => 0]);

        $this->travel(3)->days();
        app(ReleaseExpiredReservations::class)->handle();
        expect($shelf())->toBe(['available' => 47, 'reserved' => 3, 'processing' => 0]);
        app(ReleaseOrderHold::class)->handle($order, $this->staff);

        if ($method === 'cod') {
            $code = app(VerificationCodes::class)->issue(SendCodConfirmationCode::PURPOSE, app(SendCodConfirmationCode::class)->identifierFor($order->refresh()));
            app(ConfirmCodOrder::class)->handle($order, $code);
        } else {
            $payment = $order->refresh()->payment;
            $payment->transitionTo(PaymentStatus::Initiated)->save();
            $payment->transitionTo(PaymentStatus::Paid);
            $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'am-'.Str::random(8)])->save();
            app(ConfirmOrderPayment::class)->handle($payment->refresh());
        }

        expect($order->refresh()->status)->toBe($method === 'cod' ? OrderStatus::Confirmed : OrderStatus::Paid)
            ->and($shelf())->toBe(['available' => 47, 'reserved' => 0, 'processing' => 3]);
    })->with(['to be confirmed by code' => 'cod', 'to be paid online' => 'online']);

    it('confirms an order the customer pays for after staff changed its products', function () {
        $order = amendOrderPlace(2, 'online');
        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        $payment = $order->refresh()->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'am-'.Str::random(6)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());

        $stock = StockItem::query()->where('product_id', $this->product->id)->sole();
        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and([$stock->available, $stock->reserved, $stock->processing])->toBe([47, 0, 3]);
    });

    it('requests a refund of exactly the difference on a paid order, and never lets a paid total grow', function () {
        $order = amendOrderPlace(2, 'online');
        $payment = $order->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'am-'.Str::random(6)])->save();

        expect(fn () => amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)])))
            ->toThrow(OrderRevisionRefused::class, __('orders.revision.refused.paid_total_cannot_increase'));

        $revision = amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 1)]));

        $refund = RefundRequest::query()->where('payment_id', $payment->id)->sole();
        expect($revision->payment_consequence)->toBe(RevisionPaymentConsequence::RefundDue)
            ->and($refund->amount->toDecimal())->toBe('2600.00')
            ->and($payment->refresh()->amount->toDecimal())->toBe('5200.00')
            ->and($order->refresh()->total->toDecimal())->toBe('2600.00');
    });

    it('asks for both when part of an order made smaller comes back before its difference is refunded (D75)', function (bool $approved) {
        $order = amendOrderPlace(3, 'online');
        $payment = $order->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'am-'.Str::random(6)])->save();
        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 2)]));
        $edit = RefundRequest::query()->where('payment_id', $payment->id)->sole();
        if ($approved) {
            $edit->transitionTo(RefundStatus::Approved)->save();
        }

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }
        app(RecordDeliveryOutcome::class)->handle($this->staff, $order->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            responsibility: ChargeResponsibility::Banij,
            keptQuantities: [$order->items()->sole()->public_id => 1],
        ));

        // ৳2,600 for the edit and ৳2,600 for what was not kept, once each.
        $open = RefundRequest::query()->where('payment_id', $payment->id)->whereIn('status', ['requested', 'approved'])->orderBy('id')->get();
        expect($open->map(fn (RefundRequest $refund) => $refund->amount->toDecimal())->all())->toBe($approved ? ['2600.00', '2600.00'] : ['5200.00'])
            ->and($edit->refresh()->status)->toBe($approved ? RefundStatus::Approved : RefundStatus::Rejected);
    })->with(['approved already' => true, 'nobody has decided it' => false]);

    it('pays the Partner for what is left of the order once the difference is decided (D75)', function (RefundStatus $decided) {
        $order = amendOrderPlace(2, 'online');
        $payment = $order->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'am-'.Str::random(6)])->save();
        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 1)]));

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }

        $profit = fn () => app(SettleStorefrontProfit::class)->sync($order->refresh());
        expect($profit()->status_reason)->toBe('refund_open');

        $refund = RefundRequest::query()->where('payment_id', $payment->id)->sole();
        if ($decided === RefundStatus::Processed) {
            $refund->transitionTo(RefundStatus::Approved)->save();
            // Turned down by the gateway, it is still to be given back: the profit goes on waiting.
            $refund->transitionTo(RefundStatus::Failed)->save();
            expect($profit()->status_reason)->toBe('refund_open');
        }
        $refund->transitionTo($decided)->save();

        // Never "the amount collected does not match": the difference was never part of the sale.
        expect($profit()->status_reason)->not->toBe('collection_mismatch')->not->toBe('refund_open');
    })->with(['given back' => RefundStatus::Processed, 'refused' => RefundStatus::Rejected]);
});

describe('the rules around it', function () {
    it('refuses an address change once a courier holds the order', function () {
        $order = amendOrderPlace(2);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);

        expect(fn () => amendOrderApply($order, amendOrderRequest($order, null, ['shipping_address' => ['line1' => 'House 99']])))
            ->toThrow(OrderRevisionRefused::class, __('orders.revision.refused.courier_booked'));
    });

    it('refuses a stale editor and applies the same request once', function () {
        $order = amendOrderPlace(2);
        $request = amendOrderRequest($order, [amendOrderLine($order, 3)], ['key' => 'same-key']);

        $first = amendOrderApply($order, $request);
        $again = amendOrderApply($order, $request);

        expect($again->id)->toBe($first->id)
            ->and(OrderRevision::query()->where('order_id', $order->id)->count())->toBe(1)
            ->and(fn () => amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 4)], ['base' => 0])))
            ->toThrow(OrderRevisionRefused::class, __('orders.revision.refused.revision_changed'));
    });

    it('needs the items permission to change lines', function () {
        $order = amendOrderPlace(2);
        $staff = User::factory()->staff()->withTwoFactor()->create();
        $staff->givePermissionTo('order.edit_customer');

        expect(fn () => amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]), $staff))
            ->toThrow(AuthorizationException::class);
    });

    it('audits the change without the customer\'s details', function () {
        $order = amendOrderPlace(2);

        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)], ['shipping_address' => ['line1' => 'House 77, Road 4']]));

        $log = AuditLog::query()->where('action', 'order.revised')->latest('id')->first();
        $text = json_encode([$log->before, $log->after]);

        expect($text)->not->toContain('House 77')->not->toContain('Ayesha')
            ->and($log->after['total'])->toBe('7800.00');
    });
});

describe('over HTTP', function () {
    it('previews as JSON and saves through the editor', function () {
        $order = amendOrderPlace(2);
        $line = $order->items()->first();
        $payload = [
            'lines' => [['id' => $line->public_id, 'quantity' => 3]],
            'base_revision' => 0,
            'idempotency_key' => 'http-amend-1',
        ];

        $this->actingAs($this->staff)
            ->postJson(route('admin.orders.amendment-preview', $order->public_id), $payload)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('totals.total.amount', '7800.00');

        $this->actingAs($this->staff)
            ->post(route('admin.orders.revisions.amend', $order->public_id), [...$payload, 'reason' => 'Customer asked for one more.'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        expect($order->refresh()->total->toDecimal())->toBe('7800.00');
    });

    it('leaves a deleted product out of what the editor offers, without failing the page', function () {
        config(['inertia.ssr.enabled' => false]);
        $order = amendOrderPlace(2);
        $this->other->delete();

        $this->actingAs($this->staff)
            ->get(route('admin.orders.show', $order->public_id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('revision.amend.products_url', route('admin.orders.amendment-products', $order->public_id))
                ->has('revision.amend.lines.0.image')
                ->has('order.lines.0.image'));

        $this->actingAs($this->staff)
            ->getJson(route('admin.orders.amendment-products', $order->public_id))
            ->assertOk()
            ->assertJson(fn ($json) => $json->where('data', fn ($options) => collect($options)->pluck('sku')->all() === [$this->product->sku]));
    });

    it('searches the order\'s storefront for products to add, by name or SKU', function () {
        $order = amendOrderPlace(2);

        $this->actingAs($this->staff)
            ->getJson(route('admin.orders.amendment-products', [$order->public_id, 'search' => $this->other->sku]))
            ->assertOk()
            ->assertJsonPath('data.0.sku', $this->other->sku)
            ->assertJsonCount(1, 'data');
    });

    it('changes a price only once it is confirmed who is asking, and then the same request does it', function () {
        $order = amendOrderPlace(2);
        $url = route('admin.orders.revisions.amend', $order->public_id);
        $payload = [
            'discount' => '100.00',
            'reason' => 'Goodwill discount for the delay.',
            'base_revision' => 0,
            'idempotency_key' => 'http-amend-2',
        ];
        $screen = ['X-Inertia' => 'true', 'X-Confirm-In-Place' => '1'];
        $before = $order->refresh()->total->toDecimal();

        $this->actingAs($this->staff)->post($url, $payload, $screen)->assertStatus(423)->assertHeader('X-Confirm-In-Place', 'user');
        $this->post($url, $payload)->assertRedirect(route('password.confirm'));
        expect($order->refresh()->total->toDecimal())->toBe($before);

        $this->postJson(route('password.confirm.store'), ['password' => 'wrong-password'])->assertJsonValidationErrors('password');
        $this->postJson(route('password.confirm.store'), ['password' => 'password'])->assertCreated();
        $this->post($url, $payload, $screen)->assertSessionHasNoErrors()->assertRedirect();

        expect($order->refresh()->total->toDecimal())->toBe('5100.00');
    });
});

describe('the Platform fee when an order is changed (D140)', function () {
    /** What it comes to on the order as it stands now. */
    function amendOrderPlatformFee(Order $order): string
    {
        $calculator = app(StorefrontProfitCalculator::class);
        $order = Order::query()->findOrFail($order->id);

        return $calculator->totals($order, $calculator->lines($order))['platform_fee']->toDecimal();
    }

    it('follows the products at the rate in force while the order awaits payment, and keeps the change on record', function (Closure $change, string $products, string $fee) {
        $order = amendOrderPlace(2);
        app(ChangePlatformFeeRates::class)->handle($this->staff, ['partner_cod' => ['enabled' => true, 'percent' => '9']]);

        amendOrderApply($order, $change($order));

        $audit = AuditLog::query()->where('action', 'platform_fee.recalculated')->sole();

        expect(amendOrderPlatformFee($order))->toBe($fee)
            ->and($audit->before)->toEqual(['products' => '5200.00', 'amount' => '468.00'])
            ->and($audit->after['products'])->toBe($products)
            ->and($audit->after['amount'])->toBe($fee)
            ->and($audit->after['order'])->toBe($order->reference)
            ->and($audit->actor_id)->toBe($this->staff->id)
            // Nothing is fixed, and nothing taken, before the profit is paid.
            ->and(PlatformFee::query()->count())->toBe(0)
            ->and(PlatformFeeEntry::query()->count())->toBe(0);
    })->with([
        'more units' => [fn (Order $order) => amendOrderRequest($order, [amendOrderLine($order, 3)]), '7800.00', '702.00'],
        'fewer units' => [fn (Order $order) => amendOrderRequest($order, [amendOrderLine($order, 1)]), '2600.00', '234.00'],
        'a product added' => [fn (Order $order) => amendOrderRequest($order, [amendOrderLine($order, 2), ['id' => null, 'sku' => test()->other->sku, 'quantity' => 1, 'unit_price' => null]]), '8200.00', '738.00'],
        'a product swapped for another' => [fn (Order $order) => amendOrderRequest($order, [['id' => null, 'sku' => test()->other->sku, 'quantity' => 1, 'unit_price' => null]]), '3000.00', '270.00'],
        'a lower price' => [fn (Order $order) => amendOrderRequest($order, [amendOrderLine($order, 2, '2550.00')], ['password' => true]), '5100.00', '459.00'],
        'a discount' => [fn (Order $order) => amendOrderRequest($order, null, ['discount' => '200.00', 'password' => true]), '5000.00', '450.00'],
    ]);

    it('stays at the rate an order was paid online under when it is changed after', function () {
        $rates = fn (string $percent) => app(ChangePlatformFeeRates::class)->handle($this->staff, ['partner_online' => ['enabled' => true, 'percent' => $percent]]);
        $rates('2');
        $order = amendOrderPlace(2, 'online');
        $payment = $order->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'am-'.Str::random(6)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());
        $rates('9');

        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 1)]));

        // 2% of the ৳2,600 left; what the order was paid under is as it was.
        expect(amendOrderPlatformFee($order))->toBe('52.00')
            ->and(AuditLog::query()->where('action', 'platform_fee.recalculated')->sole()->after['amount'])->toBe('52.00')
            ->and(PlatformFee::query()->sole()->amount->toDecimal())->toBe('104.00');
    });

    it('is not touched by the delivery charge alone', function () {
        $order = amendOrderPlace(2);

        amendOrderApply($order, amendOrderRequest($order, null, ['delivery' => '100.00', 'password' => true]));

        expect($order->refresh()->total->toDecimal())->toBe('5300.00')
            ->and(amendOrderPlatformFee($order))->toBe('52.00')
            ->and(AuditLog::query()->where('action', 'platform_fee.recalculated')->exists())->toBeFalse();
    });
});

describe('the preview', function () {
    it('shows the totals, money and Partner profit saving would give, and writes nothing', function () {
        $order = amendOrderPlace(2);
        $items = OrderItem::query()->count();

        $preview = app(AmendOrder::class)->preview($this->staff, $order, amendOrderRequest($order, [amendOrderLine($order, 3)], ['reason' => '']));

        expect($preview['ok'])->toBeTrue()
            ->and($preview['totals']['total']['amount'])->toBe('7800.00')
            ->and($preview['totals']['difference']['amount'])->toBe('2600.00')
            ->and($preview['payment_consequence'])->toBe('cod_amount_updated')
            ->and($preview['profit']['net_selling']['amount'])->toBe('7800.00')
            ->and($preview['profit']['product_base_price']['amount'])->toBe('4500.00')
            ->and($preview['profit']['delivery_charge']['amount'])->toBe('0.00')
            ->and($preview['profit']['platform_fee']['amount'])->toBe('78.00')
            ->and($preview['profit']['platform_fee_percent'])->toBe('1')
            ->and($preview['profit']['partner_profit']['amount'])->toBe('3222.00')
            // The base price and the Platform fee Banij keeps.
            ->and($preview['profit']['banij_receivable']['amount'])->toBe('4578.00')
            ->and($order->refresh()->total->toDecimal())->toBe('5200.00')
            ->and(OrderItem::query()->count())->toBe($items)
            ->and(OrderRevision::query()->count())->toBe(0);
    });

    it('shows the Platform fee on an order placed before it and not paid yet, and no COD charge', function () {
        platformFeeNotYet();
        $order = amendOrderPlace(2);
        platformFeeBegins();

        $preview = app(AmendOrder::class)->preview($this->staff, $order->refresh(), amendOrderRequest($order, [amendOrderLine($order, 3)]));

        // 1% of the ৳7,800 of products.
        expect($preview['profit'])->not->toHaveKey('cod_charge')
            ->and($preview['profit']['platform_fee']['amount'])->toBe('78.00')
            ->and($preview['profit']['partner_profit']['amount'])->toBe('3222.00');
    });

    it('explains a refusal instead of throwing', function () {
        $order = amendOrderPlace(2);

        $preview = app(AmendOrder::class)->preview($this->staff, $order, amendOrderRequest($order, [amendOrderLine($order, 0)]));

        expect($preview['ok'])->toBeFalse()
            ->and($preview['refusal'])->toBe('quantity_invalid');
    });
});

describe('a Conditional account\'s wallet when the order changes (D67)', function () {
    beforeEach(function () {
        // Wholesale ৳1,500 a unit, no delivery charge: two units need ৳3,000 of cover.
        $this->account->forceFill(['account_type' => AccountType::Conditional])->save();
        websiteTestWallet($this->account, '3000.00');
    });

    it('refuses a change the wallet cannot cover, saying how much is needed, and changes nothing', function () {
        $order = amendOrderPlace(2);

        expect(fn () => amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)])))
            ->toThrow(OrderRevisionRefused::class, '4,500');

        expect($order->refresh()->revision_number)->toBe(0)
            ->and($order->items()->sole()->quantity)->toBe(2);
    });

    it('takes the change once the wallet covers it', function () {
        $order = amendOrderPlace(2);
        websiteTestWallet($this->account, '1500.00');

        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        expect($order->refresh()->items()->sole()->quantity)->toBe(3);
    });

    it('never refuses a change that asks for less, even when the wallet has since run down', function () {
        $order = amendOrderPlace(2);
        $wallet = Wallet::query()->where('business_account_id', $this->account->id)->firstOrFail();
        app(WalletService::class)->debit(
            $wallet,
            LedgerTransactionType::ServiceFeeDebit,
            Money::fromDecimal('2900.00', Currency::BDT),
            new PostingContext(source: 'test', description: 'Spent elsewhere'),
        );

        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 1)]));

        expect($order->refresh()->items()->sole()->quantity)->toBe(1);
    });

    it('does not ask a Non-Conditional account', function () {
        $order = amendOrderPlace(2);
        $this->account->forceFill(['account_type' => AccountType::NonConditional])->save();

        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 5)]));

        expect($order->refresh()->items()->sole()->quantity)->toBe(5);
    });
});

// Found 2026-12-28: its stock is set aside again under a new reference, and for that it was
// refused as if it had been paid on the Partner's own gateway.
describe('an order whose cancellation was taken back', function () {
    /** Cancelled by staff before anybody paid, and taken back. */
    function amendOrderTakeBack(Order $order): Order
    {
        app(CancelStoreOrder::class)->handle($order->refresh(), test()->staff, 'Cancelled by mistake.');
        app(ReinstateCancelledOrder::class)->handle($order->refresh(), test()->staff, 'They want it after all.');

        return $order->refresh();
    }

    /** @return array{available: int, reserved: int, processing: int} */
    function amendOrderShelf(Product $product): array
    {
        return StockItem::query()->where('product_id', $product->id)->sole()->only(['available', 'reserved', 'processing']);
    }

    it('changes a product like on any other order, letting go the stock set aside again', function (bool $codeNeeded, array $before, array $after) {
        $this->website->forceFill(['sms_verification_enabled' => $codeNeeded])->save();
        $order = amendOrderTakeBack(amendOrderPlace(2));
        $setAsideAgain = OrderLineReservation::current($order->items()->sole());
        expect(amendOrderShelf($this->product))->toBe($before);

        $revision = amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        expect(amendOrderShelf($this->product))->toBe($after)
            ->and($order->refresh()->total->toDecimal())->toBe('7800.00')
            ->and($order->payment->amount->toDecimal())->toBe('7800.00')
            ->and($order->items()->sole()->stockReservation->quantity)->toBe(3)
            // The history names the hold that was let go: the one it stood on.
            ->and($revision->adjustments()->orderBy('id')->first()->subject_id)->toBe($setAsideAgain->id);
    })->with([
        'confirmed' => [false, ['available' => 48, 'reserved' => 0, 'processing' => 2], ['available' => 47, 'reserved' => 0, 'processing' => 3]],
        'waiting for its customer to confirm' => [true, ['available' => 48, 'reserved' => 2, 'processing' => 0], ['available' => 47, 'reserved' => 3, 'processing' => 0]],
    ]);

    it('takes the change from the Partner\'s own units where the order was filled from them', function () {
        $own = websiteTestOwnsSelection(WebsiteProduct::query()->where('product_id', $this->product->id)->sole(), 5);
        $order = amendOrderTakeBack(amendOrderPlace(2));

        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        expect($own->refresh()->only(['available', 'reserved', 'processing']))->toBe(['available' => 2, 'reserved' => 3, 'processing' => 0])
            ->and(amendOrderShelf($this->product))->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0]);
    });

    it('keeps the stock right however often it is changed, cancelled and taken back', function () {
        $order = amendOrderTakeBack(amendOrderPlace(2));
        amendOrderApply($order, amendOrderRequest($order, [
            amendOrderLine($order, 3),
            ['id' => null, 'sku' => $this->other->sku, 'quantity' => 1, 'unit_price' => null],
        ]));
        amendOrderTakeBack($order);

        // One product goes, the other stays as it is.
        amendOrderApply($order, amendOrderRequest($order, [
            ['id' => $order->items()->where('sku', $this->other->sku)->sole()->public_id, 'sku' => null, 'quantity' => 1, 'unit_price' => null],
        ]));

        expect(amendOrderShelf($this->product))->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0])
            ->and(amendOrderShelf($this->other))->toBe(['available' => 49, 'reserved' => 0, 'processing' => 1])
            ->and($order->refresh()->total->toDecimal())->toBe('3000.00');

        app(CancelStoreOrder::class)->handle($order, $this->staff, 'Cancelled for good.');

        expect(amendOrderShelf($this->product)['available'])->toBe(50)
            ->and(amendOrderShelf($this->other))->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0]);
    });

    it('is changed by staff and by its Partner from their own pages', function (Closure $panel) {
        $order = amendOrderTakeBack(amendOrderPlace(2));
        [$user, $preview, $answer, $save] = $panel($order);
        $payload = ['lines' => [['id' => $order->items()->sole()->public_id, 'quantity' => 3]], 'base_revision' => 0, 'idempotency_key' => 'taken-back-1'];

        $this->actingAs($user)->postJson($preview, $payload)->assertJsonPath($answer, true);
        $this->post($save, [...$payload, 'reason' => 'The customer asked for one more.'])->assertSessionHasNoErrors();

        expect($order->refresh()->items()->sole()->quantity)->toBe(3);
    })->with([
        'staff' => [fn (Order $order) => [test()->staff, route('admin.orders.amendment-preview', $order->public_id), 'ok', route('admin.orders.revisions.amend', $order->public_id)]],
        'the Partner' => [fn (Order $order) => [test()->account->owner, route('store-orders.lines.preview', $order->public_id), 'data.ok', route('store-orders.lines', $order->public_id)]],
    ]);

    it('pays its Partner on the products as they were changed', function () {
        $order = amendOrderTakeBack(amendOrderPlace(2));
        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }
        $profit = app(SettleStorefrontProfit::class)->confirmCodCollection($this->staff, $order->refresh(), $order->total);

        // Three units at the ৳1,500 wholesale price, less the 1% Platform fee (৳78).
        expect($profit->cost_amount?->toDecimal())->toBe('4500.00')
            ->and($profit->profit_amount?->toDecimal())->toBe('3222.00');
    });
});

// Found 2026-12-28: a changed product was held as at a new checkout, whatever time its customer
// had left: 15 minutes where they had an hour to pay, a new day where they had hours to confirm.
describe('how long a changed product is kept', function () {
    it('keeps it for as long as its customer has to pay', function (Closure $goesOn) {
        $order = amendOrderPlace(2, 'online');
        $goesOn($order);

        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));
        $this->travel(58)->minutes();
        app(ExpireUnpaidOrders::class)->handle();
        app(ReleaseExpiredReservations::class)->handle();

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and(amendOrderShelf($this->product))->toBe(['available' => 47, 'reserved' => 3, 'processing' => 0]);

        $payment = $order->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'am-'.Str::random(8)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(amendOrderShelf($this->product))->toBe(['available' => 47, 'reserved' => 0, 'processing' => 3]);
    })->with([
        'its cancellation taken back' => [fn (Order $order) => amendOrderTakeBack($order)],
        'let go on after a hold' => [function (Order $order) {
            app(HoldOrder::class)->handle($order, test()->staff, 'A question about the size.');
            app(ReleaseOrderHold::class)->handle($order->refresh(), test()->staff);
        }],
    ]);

    it('leaves a customer who has to confirm the deadline they had', function () {
        $this->freezeSecond();
        $this->website->forceFill(['sms_verification_enabled' => true])->save();
        $order = amendOrderPlace(2);
        $deadline = now()->addDay()->toIso8601String();

        $this->travel(10)->hours();
        amendOrderApply($order, amendOrderRequest($order, [amendOrderLine($order, 3)]));

        expect(app(CodConfirmationState::class)->for($order->refresh())['expires_at'])->toBe($deadline);
    });
});
