<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Actions\ResendUndeliveredOrder;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\DeliveryAttemptLimit;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Queries\OrderInvoiceDocument;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Domain\Order\ReturnChargeRate;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Models\StoredFile;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Delivery outcomes (D55): staff confirm what happened to a shipped order, and
 * the money follows exactly — a reduced COD collection, a delivery charge paid
 * without the goods, a failed delivery, the return charge, who bears what, and
 * owed charges collected once the wallet can pay.
 *
 * Every order here: one unit at ৳2,600 with a ৳120 delivery charge, from
 * Banij's stock at a ৳1,500 wholesale price. Customer pays ৳2,720.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-01 08:00:00'));
    $this->seed(RolesAndPermissionsSeeder::class);
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    FeeRule::query()->where('fee_type', FeeType::WebsiteDelivery->value)->delete();
    websiteTestFee(FeeType::WebsiteDelivery, 12000);

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
    Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']));

    $this->product = websiteTestProduct();
    $warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->product->id, 'available' => 50]);

    $this->staff = testPlatformStaff(PlatformRole::OrderManager);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['sms_verification_enabled' => false]);

    WebsiteProduct::create([
        'website_id' => $this->website->id,
        'business_account_id' => $this->account->id,
        'product_id' => $this->product->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);
});

function deliveryOutcomeTaka(string $amount): Money
{
    return Money::fromDecimal($amount, Currency::BDT);
}

/** One unit at ৳2,600 plus ৳120 delivery, placed and handed to the courier. */
function deliveryOutcomeShippedOrder(string $method = 'cod', bool $ship = true): Order
{
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website->refresh(), new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-DO-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => test()->product->sku, 'quantity' => 1]],
        claimedUnitPrices: [deliveryOutcomeTaka('2600.00')],
        claimedTotals: [
            'subtotal' => deliveryOutcomeTaka('2600.00'),
            'discount' => deliveryOutcomeTaka('0.00'),
            'shipping' => deliveryOutcomeTaka('120.00'),
            'tax' => deliveryOutcomeTaka('0.00'),
            'grand_total' => deliveryOutcomeTaka('2720.00'),
        ],
        paymentMethod: $method,
    ));

    if ($method === 'online') {
        $payment = $order->refresh()->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'sp-'.Str::random(8)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());
    }

    foreach ($ship ? [OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped] : [] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
    }

    return $order->refresh();
}

function deliveryOutcomeRecord(Order $order, DeliveryOutcome $outcome, array $fields = []): OrderDeliveryOutcome
{
    return app(RecordDeliveryOutcome::class)->handle(test()->staff, $order->refresh(), new DeliveryOutcomeSubmission(...['outcome' => $outcome, ...$fields]));
}

/** Live charges on the order, as kind:party:amount:status. */
function deliveryOutcomeCharges(Order $order): array
{
    return OrderDeliveryCharge::query()->where('order_id', $order->id)->where('entry_type', 'charge')->orderBy('id')->get()
        ->map(fn (OrderDeliveryCharge $charge) => "{$charge->kind->value}:{$charge->party->value}:{$charge->amount->toDecimal()}:{$charge->status->value}")
        ->all();
}

function deliveryOutcomeBalance(BusinessAccount $account): string
{
    $wallet = Wallet::query()->where('business_account_id', $account->id)->first();

    return $wallet === null ? '0.00' : $wallet->refresh()->total->toDecimal();
}

function deliveryOutcomeSweep(CarbonImmutable $at): void
{
    test()->travelTo($at);
    app(ReleaseDueStorefrontProfits::class)->handle($at);
}

function deliveryOutcomeProfit(Order $order): PartnerStorefrontProfit
{
    return PartnerStorefrontProfit::query()->where('order_id', $order->id)->firstOrFail();
}

describe('a successful delivery', function () {
    it('credits the full profit 24 hours after delivery when the whole amount was collected', function () {
        $order = deliveryOutcomeShippedOrder();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 10:00:00'));

        $outcome = deliveryOutcomeRecord($order, DeliveryOutcome::Delivered);

        expect($outcome->delivery_status_after)->toBe(OrderDeliveryStatus::Delivered)
            ->and($outcome->collected_cod_amount->toDecimal())->toBe('2720.00')
            ->and($outcome->cod_adjustment_amount->toDecimal())->toBe('0.00')
            ->and(deliveryOutcomeCharges($order))->toBe([]);

        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-02 10:00:00'));

        $profit = deliveryOutcomeProfit($order);
        // ৳2,720 − ৳120 delivery − ৳1,500 wholesale − ৳26 Platform fee (1% of the ৳2,600 product).
        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and($profit->released_amount->toDecimal())->toBe('1074.00');
    });
});

describe('a delivery with a reduced COD amount', function () {
    it('keeps the original total, records the adjustment, works the Platform fee out on what was left of the products and credits the rest after 24 hours', function () {
        $order = deliveryOutcomeShippedOrder();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 10:00:00'));

        $outcome = deliveryOutcomeRecord($order, DeliveryOutcome::Delivered, [
            'collectedCod' => deliveryOutcomeTaka('2520.00'),
            'adjustmentReason' => 'Customer and Partner agreed ৳200 off at the door',
        ]);

        expect($outcome->original_cod_amount->toDecimal())->toBe('2720.00')
            ->and($outcome->collected_cod_amount->toDecimal())->toBe('2520.00')
            ->and($outcome->cod_adjustment_amount->toDecimal())->toBe('200.00')
            ->and($order->refresh()->total->toDecimal())->toBe('2720.00');

        // Not credited before the hold ends, and never sent to review.
        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-02 09:59:59'));
        expect(deliveryOutcomeProfit($order)->status)->toBe(StorefrontProfitStatus::Holding);

        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-02 10:00:00'));

        $profit = deliveryOutcomeProfit($order);
        // ৳2,720 − ৳120 − ৳1,500 − ৳24 (1% of the ৳2,600 product less the ৳200) − ৳200 adjustment.
        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and($profit->released_amount->toDecimal())->toBe('876.00')
            ->and($profit->breakdown['cod_adjustment'])->toBe('200.00')
            ->and($profit->breakdown['platform_fee'])->toBe('24.00')
            // Banij's wholesale price and delivery charge are not reduced.
            ->and($profit->breakdown['banij_receivable'])->toBe('1644.00');
    });

    it('refuses a reduced collection without a reason, and more than the order total', function () {
        $order = deliveryOutcomeShippedOrder();

        expect(fn () => deliveryOutcomeRecord($order, DeliveryOutcome::Delivered, ['collectedCod' => deliveryOutcomeTaka('2520.00')]))
            ->toThrow(InvalidArgumentException::class, 'Say why')
            ->and(fn () => deliveryOutcomeRecord($order, DeliveryOutcome::Delivered, ['collectedCod' => deliveryOutcomeTaka('2800.00')]))
            ->toThrow(InvalidArgumentException::class)
            ->and(OrderDeliveryOutcome::query()->where('order_id', $order->id)->exists())->toBeFalse();
    });

    it('charges the Partner what a deep reduction left them owing, after the hold, and collects it once the wallet can pay', function () {
        $order = deliveryOutcomeShippedOrder();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 10:00:00'));

        // ৳1,320 collected: profit = ৳2,720 − ৳120 − ৳1,500 − ৳12 − ৳1,400 = −৳312.
        deliveryOutcomeRecord($order, DeliveryOutcome::Delivered, [
            'collectedCod' => deliveryOutcomeTaka('1320.00'),
            'adjustmentReason' => 'Most of the order was refused at the door',
        ]);

        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-02 10:00:00'));

        expect(deliveryOutcomeProfit($order)->status)->toBe(StorefrontProfitStatus::NoProfit)
            ->and(deliveryOutcomeProfit($order)->status_reason)->toBe('cod_shortfall')
            ->and(deliveryOutcomeCharges($order))->toBe(['cod_shortfall:partner:312.00:outstanding'])
            ->and(deliveryOutcomeBalance($this->account))->toBe('0.00');

        // A second sweep charges nothing more.
        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-02 10:01:00'));
        expect(deliveryOutcomeCharges($order))->toHaveCount(1);

        // Money arrives: the owed shortfall is collected from it at once.
        websiteTestWallet($this->account, '500.00');

        expect(deliveryOutcomeCharges($order))->toBe(['cod_shortfall:partner:312.00:settled'])
            ->and(deliveryOutcomeBalance($this->account))->toBe('188.00');
    });
});

describe('correcting the cash collected from the COD box', function () {
    it('works the profit out again from the corrected amount and credits it when the hold ends', function () {
        $order = deliveryOutcomeShippedOrder();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 10:00:00'));
        deliveryOutcomeRecord($order, DeliveryOutcome::Delivered);

        $this->travelTo(CarbonImmutable::parse('2026-11-01 15:00:00'));
        $this->actingAs($this->staff)
            ->post(route('admin.orders.storefront-cod-collection.store', $order->public_id), [
                'amount_collected' => '2520.00',
                'adjustment_reason' => 'The courier handed over ৳200 less',
            ])
            ->assertSessionHasNoErrors();

        $outcome = OrderDeliveryOutcome::currentFor($order->refresh());
        expect($outcome->revision)->toBe(2)
            ->and($outcome->outcome)->toBe(DeliveryOutcome::Delivered)
            ->and($outcome->collected_cod_amount->toDecimal())->toBe('2520.00')
            ->and($outcome->cod_adjustment_amount->toDecimal())->toBe('200.00')
            ->and(deliveryOutcomeProfit($order)->status)->toBe(StorefrontProfitStatus::Holding);

        // Still 24 hours from delivery, and the same figures as a reduced
        // collection recorded from the start.
        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-02 10:00:00'));

        $profit = deliveryOutcomeProfit($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and($profit->released_amount->toDecimal())->toBe('876.00');
    });

    it('may be corrected again until the profit is credited, on an order delivered without an outcome of its own', function () {
        $order = deliveryOutcomeShippedOrder();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 10:00:00'));
        foreach ([OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'courier'), OrderStatusChangeSource::Staff);
        }

        $correct = fn (string $amount, ?string $reason = null) => $this->actingAs($this->staff)
            ->post(route('admin.orders.storefront-cod-collection.store', $order->public_id), array_filter(['amount_collected' => $amount, 'adjustment_reason' => $reason]));

        $correct('2520.00', 'Short at the door')->assertSessionHasNoErrors();
        $correct('2720.00')->assertSessionHasNoErrors();

        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-02 10:00:00'));
        expect(deliveryOutcomeProfit($order)->released_amount->toDecimal())->toBe('1074.00');

        // Credited: the money has moved, so it is locked.
        $correct('2520.00', 'Too late')->assertSessionHasErrors(['amount_collected' => __('storefront_profit.cod.refused.credited')]);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.storefront_profit.cod.can_edit', false)
                ->where('order.storefront_profit.cod.collected.amount', '2720.00')
                ->where('order.storefront_profit.cod.locked_reason', __('storefront_profit.cod.refused.credited')));
    });

    it('asks why less was collected, previews without writing, and waits for delivery', function () {
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)
            ->post(route('admin.orders.storefront-cod-collection.store', $order->public_id), ['amount_collected' => '2720.00'])
            ->assertSessionHasErrors(['amount_collected' => __('storefront_profit.cod.refused.not_delivered')]);

        deliveryOutcomeRecord($order, DeliveryOutcome::Delivered);

        $this->actingAs($this->staff)
            ->post(route('admin.orders.storefront-cod-collection.store', $order->public_id), ['amount_collected' => '2520.00'])
            ->assertSessionHasErrors(['amount_collected' => __('delivery_outcome.refused.adjustment_reason_required')]);

        $this->actingAs($this->staff)
            ->postJson(route('admin.orders.storefront-cod-collection.preview', $order->public_id), ['amount_collected' => '2520.00', 'adjustment_reason' => 'Short'])
            ->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonPath('preview.partner_profit.amount', '876.00');

        expect(OrderDeliveryOutcome::query()->where('order_id', $order->id)->count())->toBe(1);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.storefront_profit.cod.can_edit', true)
                ->where('order.storefront_profit.cod.collected.amount', '2720.00')
                ->where('order.storefront_profit.cod.short_by', null));
    });
});

describe('a partial delivery where only the delivery charge was paid', function () {
    it('distributes no profit, charges nothing for a delivery the customer paid in full, and keeps the return pending', function () {
        $order = deliveryOutcomeShippedOrder();
        websiteTestWallet($this->account, '1000.00');

        $outcome = deliveryOutcomeRecord($order, DeliveryOutcome::PartiallyDelivered, [
            'deliveryChargeCollected' => deliveryOutcomeTaka('120.00'),
            'courierReference' => 'SF-12345',
        ]);

        expect($outcome->delivery_status_after)->toBe(OrderDeliveryStatus::PartiallyDelivered)
            ->and($outcome->return_status)->toBe(ReturnProgress::Pending)
            ->and($outcome->return_charge_amount->toDecimal())->toBe('60.00')
            ->and(deliveryOutcomeCharges($order))->toBe([])
            ->and(deliveryOutcomeBalance($this->account))->toBe('1000.00');

        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-05 10:00:00'));
        expect(PartnerStorefrontProfit::query()->where('order_id', $order->id)->value('status'))->not->toBe(StorefrontProfitStatus::Released->value);
    });

    it('charges only the return charge once the return is confirmed', function () {
        $order = deliveryOutcomeShippedOrder();
        websiteTestWallet($this->account, '1000.00');

        deliveryOutcomeRecord($order, DeliveryOutcome::DeliveryChargeCollected, ['deliveryChargeCollected' => deliveryOutcomeTaka('120.00')]);
        expect(deliveryOutcomeCharges($order))->toBe([]);

        deliveryOutcomeRecord($order, DeliveryOutcome::Returned, [
            'deliveryChargeCollected' => deliveryOutcomeTaka('120.00'),
            'responsibility' => ChargeResponsibility::Partner,
        ]);

        expect(deliveryOutcomeCharges($order))->toBe(['return_charge:partner:60.00:posted'])
            ->and(deliveryOutcomeBalance($this->account))->toBe('940.00')
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Returned);
    });
});

describe('a failed delivery with nothing paid', function () {
    it('puts the delivery charge and the return charge on whoever staff choose, and asks rather than assuming', function () {
        $order = deliveryOutcomeShippedOrder();

        expect(fn () => deliveryOutcomeRecord($order, DeliveryOutcome::Returned))
            ->toThrow(InvalidArgumentException::class, 'Choose who bears the ৳180.00');

        deliveryOutcomeRecord($order, DeliveryOutcome::Returned, ['responsibility' => ChargeResponsibility::Customer]);

        // Recoverable from the customer, never taken from the Partner.
        expect(deliveryOutcomeCharges($order))->toBe([
            'delivery_shortfall:customer:120.00:recoverable',
            'return_charge:customer:60.00:recoverable',
        ])->and(deliveryOutcomeBalance($this->account))->toBe('0.00');
    });

    it('records the Partner\'s share as pending when the wallet cannot cover it, and collects it from the next top-up', function () {
        $order = deliveryOutcomeShippedOrder();
        websiteTestWallet($this->account, '50.00');

        deliveryOutcomeRecord($order, DeliveryOutcome::Returned, ['responsibility' => ChargeResponsibility::Partner]);

        // ৳50 covers neither: both are pending, never waived, never a negative balance.
        expect(deliveryOutcomeCharges($order))->toBe([
            'delivery_shortfall:partner:120.00:outstanding',
            'return_charge:partner:60.00:outstanding',
        ])->and(deliveryOutcomeBalance($this->account))->toBe('50.00');

        // ৳250 now: both collected, oldest first.
        websiteTestWallet($this->account, '200.00');

        expect(deliveryOutcomeCharges($order))->toBe([
            'delivery_shortfall:partner:120.00:settled',
            'return_charge:partner:60.00:settled',
        ])->and(deliveryOutcomeBalance($this->account))->toBe('70.00');

        // Collected once: another credit and the sweep take nothing more.
        websiteTestWallet($this->account, '10.00');
        app(RecoverOutstandingCharges::class)->handle();
        expect(deliveryOutcomeBalance($this->account))->toBe('80.00');
    });

    it('splits a shared responsibility exactly, and refuses shares that do not add up', function () {
        $order = deliveryOutcomeShippedOrder();
        websiteTestWallet($this->account, '500.00');

        expect(fn () => deliveryOutcomeRecord($order, DeliveryOutcome::Returned, [
            'responsibility' => ChargeResponsibility::Shared,
            'split' => ['partner' => deliveryOutcomeTaka('100.00'), 'courier' => deliveryOutcomeTaka('50.00')],
        ]))->toThrow(InvalidArgumentException::class, 'add up to ৳150.00');

        deliveryOutcomeRecord($order, DeliveryOutcome::Returned, [
            'responsibility' => ChargeResponsibility::Shared,
            'split' => ['partner' => deliveryOutcomeTaka('100.00'), 'courier' => deliveryOutcomeTaka('80.00')],
        ]);

        expect(deliveryOutcomeCharges($order))->toBe([
            'delivery_shortfall:partner:100.00:posted',
            'delivery_shortfall:courier:20.00:recoverable',
            'return_charge:courier:60.00:recoverable',
        ])->and(deliveryOutcomeBalance($this->account))->toBe('400.00');
    });
});

/**
 * Where the payment stands: for the customer, on Banij's own screens, and as a list reads it.
 *
 * @return list<string|null>
 */
function deliveryOutcomePayment(Order $order): array
{
    $order->refresh();

    return [
        OrderPaymentState::forOrder($order)?->value,
        OrderPaymentState::withProfit($order)?->value,
        DB::table('orders as o')->leftJoin('payments as p', 'p.id', '=', 'o.payment_id')->where('o.id', $order->id)
            ->selectRaw(OrderPaymentState::sqlWithProfit('o', 'p').' as state')->value('state'),
    ];
}

/** Moves the order's delivery by hand, one step at a time. */
function deliveryOutcomeMove(Order $order, OrderDeliveryStatus ...$steps): void
{
    foreach ($steps as $step) {
        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), $step, test()->staff, 'By the test.');
    }
}

describe('what the payment of an order that came back reads as (D55, 2026-12-28)', function () {
    it('has no payment due once the delivery failed, on every screen and on the invoice, whoever pays the charges', function () {
        $order = deliveryOutcomeShippedOrder();
        expect(deliveryOutcomePayment($order))->toBe(['awaiting', 'awaiting', 'awaiting']);

        deliveryOutcomeRecord($order, DeliveryOutcome::FailedDelivery, ['responsibility' => ChargeResponsibility::Partner]);
        expect(deliveryOutcomePayment($order))->toBe(['nothing_to_pay', 'nothing_to_pay', 'nothing_to_pay']);

        foreach (['nothing_to_pay' => true, 'awaiting' => false, 'paid' => false] as $payment => $listed) {
            $this->actingAs($this->staff)->get(route('admin.orders.index', ['payment' => $payment]))
                ->assertInertia(fn (Assert $page) => $page->where('orders.data', fn ($rows) => collect($rows)->contains('reference', $order->reference) === $listed));
        }

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.payment.status', 'nothing_to_pay'));
        $this->actingAs($this->account->owner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.payment', 'nothing_to_pay'));

        expect(app(OrderInvoiceDocument::class)->for($order))->toMatchArray(['payment' => 'nothing_to_pay', 'collect' => null, 'paid_in_part' => null]);
    });

    it('awaits its payment again once it is sent again, and is paid when it arrives after all', function () {
        $order = undeliveredFailedOrder('cod');
        expect(deliveryOutcomePayment($order))->toBe(['nothing_to_pay', 'nothing_to_pay', 'nothing_to_pay']);

        undeliveredResend($order);
        expect(deliveryOutcomePayment($order))->toBe(['awaiting', 'awaiting', 'awaiting'])
            ->and(app(OrderInvoiceDocument::class)->for($order)['collect'])->toBe($order->total->format());

        $order->refresh()->moveDeliveryTo(OrderDeliveryStatus::Shipped, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        deliveryOutcomeRecord($order, DeliveryOutcome::Delivered);
        deliveryOutcomeSweep(now()->addHours(25)->toImmutable());
        expect(deliveryOutcomePayment($order))->toBe(['paid', 'paid', 'paid']);
    });

    it('has no payment due while a parcel that never arrived is on its way back, and once it is back', function () {
        $order = undeliveredFailedOrder('cod');

        foreach ([OrderDeliveryStatus::ReturnRequested, OrderDeliveryStatus::Returned, OrderDeliveryStatus::Refunded] as $step) {
            deliveryOutcomeMove($order, $step);
            expect(deliveryOutcomePayment($order))->toBe(['nothing_to_pay', 'nothing_to_pay', 'nothing_to_pay'], $step->value);
        }
    });

    it('keeps an order the customer received as paid while they only ask to send it back, and has no payment due once it is back', function () {
        $order = deliveryOutcomeShippedOrder();
        foreach ([OrderStatus::Processing, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::Shipped] as $step) {
            $order->refresh()->moveTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }
        deliveryOutcomeRecord($order, DeliveryOutcome::Delivered);

        deliveryOutcomeMove($order, OrderDeliveryStatus::ReturnRequested);
        expect(deliveryOutcomePayment($order))->toBe(['paid', 'awaiting', 'awaiting']);

        deliveryOutcomeMove($order, OrderDeliveryStatus::Returned);
        expect(deliveryOutcomePayment($order))->toBe(['nothing_to_pay', 'nothing_to_pay', 'nothing_to_pay']);
    });

    it('leaves an order paid online as paid, whatever happened to its parcel', function () {
        $order = undeliveredFailedOrder('online');

        expect(deliveryOutcomePayment($order))->toBe(['paid', 'paid', 'paid']);
    });
});

describe('the return charge rate', function () {
    it('follows the administrator\'s setting, 50% by default, and freezes the rate on the outcome', function () {
        expect(app(ReturnChargeRate::class)->percent())->toBe('50.00');

        app(ReturnChargeRate::class)->configure($this->staff, 'percent', '40');
        $order = deliveryOutcomeShippedOrder();

        $outcome = deliveryOutcomeRecord($order, DeliveryOutcome::Returned, ['responsibility' => ChargeResponsibility::Banij]);

        expect($outcome->return_charge_percent)->toBe('40.00')
            ->and($outcome->return_charge_amount->toDecimal())->toBe('48.00')
            ->and(deliveryOutcomeCharges($order))->toBe([
                'delivery_shortfall:banij:120.00:recorded',
                'return_charge:banij:48.00:recorded',
            ]);
    });
});

describe('corrections', function () {
    it('reverses what no longer stands and gives the Partner back what was taken, never editing history', function () {
        $order = deliveryOutcomeShippedOrder();
        websiteTestWallet($this->account, '500.00');

        $first = deliveryOutcomeRecord($order, DeliveryOutcome::Returned, ['responsibility' => ChargeResponsibility::Partner]);
        expect(deliveryOutcomeBalance($this->account))->toBe('320.00');

        // The same outcome again changes nothing.
        deliveryOutcomeRecord($order, DeliveryOutcome::Returned, ['responsibility' => ChargeResponsibility::Partner]);
        expect(deliveryOutcomeBalance($this->account))->toBe('320.00')
            ->and(OrderDeliveryCharge::query()->where('order_id', $order->id)->count())->toBe(2);

        // It was the courier's fault after all.
        $third = deliveryOutcomeRecord($order, DeliveryOutcome::Returned, [
            'responsibility' => ChargeResponsibility::Courier,
            'remarks' => 'Courier lost the first attempt',
        ]);

        expect($third->revision)->toBe(3)
            ->and($third->supersedes_id)->not->toBeNull()
            ->and(OrderDeliveryOutcome::query()->whereKey($first->id)->value('responsibility'))->toBe(ChargeResponsibility::Partner)
            ->and(deliveryOutcomeBalance($this->account))->toBe('500.00')
            ->and(deliveryOutcomeCharges($order))->toBe([
                'delivery_shortfall:partner:120.00:reversed',
                'return_charge:partner:60.00:reversed',
                'delivery_shortfall:courier:120.00:recoverable',
                'return_charge:courier:60.00:recoverable',
            ])
            ->and(OrderDeliveryCharge::query()->where('order_id', $order->id)->where('entry_type', 'reversal')->count())->toBe(2);
    });

    it('cannot be rewritten or deleted in the database', function () {
        $order = deliveryOutcomeShippedOrder();
        $outcome = deliveryOutcomeRecord($order, DeliveryOutcome::Returned, ['responsibility' => ChargeResponsibility::Banij]);

        expect(fn () => DB::table('order_delivery_outcomes')->where('id', $outcome->id)->update(['remarks' => 'changed']))->toThrow(QueryException::class)
            ->and(fn () => DB::table('order_delivery_charges')->where('order_id', $order->id)->update(['amount' => '1.00']))->toThrow(QueryException::class)
            ->and(fn () => DB::table('order_delivery_charges')->where('order_id', $order->id)->delete())->toThrow(QueryException::class);
    });
});

describe('an order paid online', function () {
    it('collects nothing at the door, and on a return charges no delivery shortfall: the customer already paid it', function () {
        $order = deliveryOutcomeShippedOrder('online');

        expect(fn () => deliveryOutcomeRecord($order, DeliveryOutcome::Delivered, ['collectedCod' => deliveryOutcomeTaka('2720.00')]))
            ->toThrow(InvalidArgumentException::class, 'paid online');

        $outcome = deliveryOutcomeRecord($order, DeliveryOutcome::Returned, ['responsibility' => ChargeResponsibility::Partner]);

        expect($outcome->payment_method)->toBe('online')
            ->and($outcome->original_cod_amount->toDecimal())->toBe('0.00')
            ->and($outcome->delivery_charge_collected->toDecimal())->toBe('120.00')
            ->and(deliveryOutcomeCharges($order))->toBe(['return_charge:partner:60.00:outstanding']);
    });
});

describe('who may record it', function () {
    it('refuses an order that has not been shipped', function () {
        $order = deliveryOutcomeShippedOrder(ship: false);

        expect(fn () => deliveryOutcomeRecord($order, DeliveryOutcome::Delivered))->toThrow(InvalidArgumentException::class, 'not been shipped');
    });
});

describe('what staff choose from (D55, amended 2026-12-14)', function () {
    it('offers out for delivery, delivered, partially delivered and failed delivery, and nothing else', function () {
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('delivery_settlement.outcomes', fn ($outcomes) => collect($outcomes)->pluck('value')->all() === ['out_for_delivery', 'delivered', 'partially_delivered', 'failed_delivery']));

        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), ['outcome' => DeliveryOutcome::InTransit->value])
            ->assertSessionHasErrors('outcome');

        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), ['outcome' => DeliveryOutcome::OutForDelivery->value])
            ->assertSessionHasNoErrors();

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::OutForDelivery);
    });

    it('refuses an order the courier has not taken yet, even once it is booked', function () {
        $order = deliveryOutcomeShippedOrder(ship: false);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);

        expect(fn () => deliveryOutcomeRecord($order, DeliveryOutcome::Delivered))->toThrow(InvalidArgumentException::class, 'not been shipped');

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('delivery_settlement.can_record', false));
    });
});

describe('updated only while shipped (2026-12-14)', function () {
    it('is offered for a shipped order and no longer once it is delivered or failed', function () {
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('delivery_settlement.can_record', true));

        deliveryOutcomeRecord($order, DeliveryOutcome::Delivered);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('delivery_settlement.can_record', false));

        // Saving is refused too, with the reason, and nothing new is recorded.
        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), [
                'outcome' => DeliveryOutcome::PartiallyDelivered->value,
                'responsibility' => ChargeResponsibility::Partner->value,
            ])
            ->assertSessionHasErrors(['outcome' => __('delivery_outcome.refused.settled')]);

        expect(OrderDeliveryOutcome::query()->where('order_id', $order->id)->count())->toBe(1);
    });

    it('is offered once staff move the order to Shipped, before the courier reports the pickup', function () {
        // As on the live site: dispatched by its step, the delivery still reads Courier assigned.
        $order = deliveryOutcomeShippedOrder(ship: false);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        foreach ([OrderStatus::Processing, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::Shipped] as $step) {
            $order->refresh()->moveTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }
        $order->refresh();

        // On its way, so the edit notice says so rather than "cancelled or refunded".
        expect(app(OrderRevisionEligibility::class)->blocker($order))->toBe('in_transit');

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('delivery_settlement.can_record', true));

        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), [
                'outcome' => DeliveryOutcome::OutForDelivery->value,
            ])
            ->assertSessionHasNoErrors();

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::OutForDelivery);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('delivery_settlement.can_record', true));

        deliveryOutcomeRecord($order, DeliveryOutcome::Delivered);

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Delivered);
    });

    it('updates a shipped order with its courier booked from the grid too', function () {
        $order = deliveryOutcomeShippedOrder(ship: false);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        foreach ([OrderStatus::Processing, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::Shipped] as $step) {
            $order->refresh()->moveTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }

        $this->actingAs($this->staff)
            ->post(route('admin.orders.bulk.delivery'), [
                'orders' => [$order->public_id],
                'outcome' => DeliveryOutcome::Delivered->value,
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('bulk_result.changed', 1);

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Delivered);
    });

    it('refuses an order on hold, on the order and in the grid, and moves nothing', function () {
        $order = deliveryOutcomeShippedOrder(ship: false);
        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::OnHold] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }

        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), [
                'outcome' => DeliveryOutcome::Delivered->value,
            ])
            ->assertSessionHasErrors(['outcome' => __('delivery_outcome.refused.settled')]);

        $this->actingAs($this->staff)
            ->post(route('admin.orders.bulk.delivery'), [
                'orders' => [$order->public_id],
                'outcome' => DeliveryOutcome::Delivered->value,
            ])
            ->assertInertiaFlash('bulk_result.changed', 0);

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::OnHold)
            ->and(OrderDeliveryOutcome::query()->where('order_id', $order->id)->exists())->toBeFalse();
    });

    it('says a shipped order whose delivery failed is closed, not on its way', function () {
        $order = deliveryOutcomeShippedOrder(ship: false);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        foreach ([OrderStatus::Processing, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::Shipped] as $step) {
            $order->refresh()->moveTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }

        deliveryOutcomeRecord($order, DeliveryOutcome::FailedDelivery, ['responsibility' => ChargeResponsibility::Banij]);

        expect($order->refresh()->status)->toBe(OrderStatus::Shipped)
            ->and(app(OrderRevisionEligibility::class)->blocker($order))->toBe('closed');
    });

    it('is no longer offered once the delivery has failed', function () {
        $order = deliveryOutcomeShippedOrder();

        deliveryOutcomeRecord($order, DeliveryOutcome::FailedDelivery, ['responsibility' => ChargeResponsibility::Banij]);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('delivery_settlement.can_record', false));
    });
});

describe('who pays the return charge (2026-12-14)', function () {
    it('is asked for every failed delivery on the order page, and is the one the return charge goes to', function () {
        $order = deliveryOutcomeShippedOrder();

        // The customer paid the whole delivery charge: nothing owed now, but the parcel still comes back.
        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), [
                'outcome' => DeliveryOutcome::FailedDelivery->value,
                'delivery_charge_collected' => '120.00',
            ])
            ->assertSessionHasErrors('responsibility');

        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), [
                'outcome' => DeliveryOutcome::FailedDelivery->value,
                'delivery_charge_collected' => '120.00',
                'responsibility' => ChargeResponsibility::Banij->value,
            ])
            ->assertSessionHasNoErrors();

        $outcome = OrderDeliveryOutcome::query()->where('order_id', $order->id)->sole();

        expect($outcome->responsibility)->toBe(ChargeResponsibility::Banij)
            ->and($outcome->return_status)->toBe(ReturnProgress::Pending)
            ->and(deliveryOutcomeCharges($order))->toBe([]);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('delivery_settlement.return_charge.amount', '60.00'));
    });
});

describe('the Update delivery status modal', function () {
    it('previews the settlement from the server and writes nothing', function () {
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)
            ->postJson(route('admin.orders.delivery-outcome.preview', $order->public_id), [
                'outcome' => DeliveryOutcome::FailedDelivery->value,
                // Asked for, and still only waiting: the return is confirmed when the parcel is received.
                'return_status' => ReturnProgress::Confirmed->value,
                'responsibility' => ChargeResponsibility::Partner->value,
            ])
            ->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonPath('return_status', ReturnProgress::Pending->value)
            ->assertJsonPath('charges.0.kind', 'delivery_shortfall')
            ->assertJsonPath('charges.0.amount.amount', '120.00')
            ->assertJsonCount(1, 'charges');

        // An incomplete choice is answered in words, not with an error page.
        $this->actingAs($this->staff)
            ->postJson(route('admin.orders.delivery-outcome.preview', $order->public_id), [
                'outcome' => DeliveryOutcome::FailedDelivery->value,
            ])
            ->assertOk()
            ->assertJsonPath('valid', false)
            ->assertJsonPath('message', __('delivery_outcome.refused.responsibility_required', ['amount' => '120.00']));

        expect(OrderDeliveryOutcome::query()->where('order_id', $order->id)->exists())->toBeFalse()
            ->and(OrderDeliveryCharge::query()->where('order_id', $order->id)->exists())->toBeFalse();
    });

    it('records the outcome and shows it on the order page', function () {
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)
            ->from(route('admin.orders.show', $order->public_id))
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), [
                'outcome' => DeliveryOutcome::Delivered->value,
                'collected_cod' => '2520.00',
                'adjustment_reason' => 'Agreed ৳200 off at the door',
                'courier_reference' => 'CN-7781',
            ])
            ->assertRedirect(route('admin.orders.show', $order->public_id))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                // Delivered: nothing left to update (2026-12-14).
                ->where('delivery_settlement.can_record', false)
                ->where('delivery_settlement.delivery_status.value', OrderDeliveryStatus::Delivered->value)
                ->where('delivery_settlement.history.0.outcome', DeliveryOutcome::Delivered->value)
                ->where('delivery_settlement.history.0.collected_cod.amount', '2520.00')
                ->where('delivery_settlement.history.0.cod_adjustment.amount', '200.00')
                ->where('delivery_settlement.history.0.courier_reference', 'CN-7781'));
    });

    it('keeps the evidence photo in managed storage, where R2 takes it when R2 is on (D66)', function () {
        Storage::fake('private');
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), [
                'outcome' => DeliveryOutcome::Delivered->value,
                'collected_cod' => '2720.00',
                'evidence' => UploadedFile::fake()->image('pod.jpg', 400, 300),
            ])
            ->assertSessionHasNoErrors();

        $path = OrderDeliveryOutcome::query()->where('order_id', $order->id)->value('evidence_path');
        $stored = StoredFile::query()->where('path', $path)->first();

        expect($path)->toStartWith('delivery-evidence/'.$order->public_id.'/')
            ->and($stored?->disk)->toBe('private')
            ->and($stored?->visibility)->toBe(StorageVisibility::Private)
            ->and($stored?->created_by)->toBe($this->staff->id);
        Storage::disk('private')->assertExists($path);
    });

    it('turns a refused outcome into a form error and keeps nothing', function () {
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), [
                'outcome' => DeliveryOutcome::Delivered->value,
                'collected_cod' => '2520.00',
            ])
            ->assertSessionHasErrors('outcome');

        $this->actingAs($this->staff)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), [
                'outcome' => DeliveryOutcome::Delivered->value,
                'collected_cod' => '2520.005',
            ])
            ->assertSessionHasErrors('collected_cod');

        expect(OrderDeliveryOutcome::query()->where('order_id', $order->id)->exists())->toBeFalse();
    });

    it('is refused to staff who may not move the order, and the panel is hidden until it ships', function () {
        $order = deliveryOutcomeShippedOrder();
        $viewer = testPlatformStaff(PlatformRole::ReportViewer);

        $this->actingAs($viewer)
            ->post(route('admin.orders.delivery-outcome.store', $order->public_id), ['outcome' => DeliveryOutcome::Delivered->value])
            ->assertForbidden();
        $this->actingAs($viewer)
            ->postJson(route('admin.orders.delivery-outcome.preview', $order->public_id), ['outcome' => DeliveryOutcome::Delivered->value])
            ->assertForbidden();

        $unshipped = deliveryOutcomeShippedOrder(ship: false);
        $this->actingAs($this->staff)->get(route('admin.orders.show', $unshipped->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('delivery_settlement', null));
    });
});

describe('the return charge setting (D55, amended 2026-12-14)', function () {
    it('is shown on the delivery settings page and changed as a percentage by an administrator only', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($admin)->get(route('admin.delivery-settings.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('return_charge.mode', 'percent')
                ->where('return_charge.percent', '50.00'));

        $this->actingAs($admin)->put(route('admin.gateways.return-charge.update'), ['mode' => 'percent', 'percent' => '101'])
            ->assertSessionHasErrors('percent');
        $this->actingAs($this->staff)->put(route('admin.gateways.return-charge.update'), ['mode' => 'percent', 'percent' => '40'])
            ->assertForbidden();

        $this->actingAs($admin)->put(route('admin.gateways.return-charge.update'), ['mode' => 'percent', 'percent' => '40'])
            ->assertSessionHasNoErrors();

        expect(app(ReturnChargeRate::class)->percent())->toBe('40.00');
    });

    it('can be one fixed amount for every return, which a failed delivery then charges', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($admin)->put(route('admin.gateways.return-charge.update'), ['mode' => 'fixed'])
            ->assertSessionHasErrors('amount');

        $this->actingAs($admin)->put(route('admin.gateways.return-charge.update'), ['mode' => 'fixed', 'amount' => '45.00'])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(route('admin.delivery-settings.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('return_charge.mode', 'fixed')
                ->where('return_charge.amount.amount', '45.00'));

        $order = deliveryOutcomeShippedOrder();
        $outcome = deliveryOutcomeRecord($order, DeliveryOutcome::FailedDelivery, [
            'returnStatus' => ReturnProgress::Confirmed,
            'responsibility' => ChargeResponsibility::Partner,
        ]);

        expect($outcome->return_charge_amount->toDecimal())->toBe('45.00')
            ->and($outcome->return_charge_percent)->toBeNull();
    });
});

/*
 * Undelivered orders (D56): sent again where possible, refunded only when the
 * customer asks, and never automatically.
 */

/** An order whose delivery failed and whose parcel came back, at the Partner's cost. */
function undeliveredFailedOrder(string $method = 'online'): Order
{
    $order = deliveryOutcomeShippedOrder($method);
    deliveryOutcomeRecord($order, DeliveryOutcome::FailedDelivery, [
        'returnStatus' => ReturnProgress::Confirmed,
        'responsibility' => ChargeResponsibility::Partner,
        ...($method === 'cod' ? ['deliveryChargeCollected' => deliveryOutcomeTaka('0.00')] : []),
    ]);

    return $order->refresh();
}

function undeliveredResend(Order $order, string $charge = '120.00', ?ChargeResponsibility $responsibility = ChargeResponsibility::Partner, array $split = []): OrderRedelivery
{
    return app(ResendUndeliveredOrder::class)->handle(test()->staff, $order->refresh(), deliveryOutcomeTaka($charge), $responsibility, $split, 'Customer confirmed by phone');
}

describe('sending an undelivered order again', function () {
    it('sends it back to the courier, charges the extra trip to whoever staff choose, and keeps the failed attempt\'s charges when the new one succeeds', function () {
        $order = undeliveredFailedOrder();

        expect(deliveryOutcomeCharges($order))->toBe(['return_charge:partner:60.00:outstanding']);

        $resend = undeliveredResend($order);

        expect($resend->attempt)->toBe(2)
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::CourierAssigned)
            ->and(deliveryOutcomeCharges($order))->toBe([
                'return_charge:partner:60.00:outstanding',
                'redelivery:partner:120.00:outstanding',
            ]);

        $order->refresh()->moveDeliveryTo(OrderDeliveryStatus::Shipped, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        $outcome = deliveryOutcomeRecord($order, DeliveryOutcome::Delivered);

        // The second attempt's outcome corrects only itself: the first attempt's return charge stands.
        expect($outcome->attempt)->toBe(2)
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Delivered)
            ->and(deliveryOutcomeCharges($order))->toBe([
                'return_charge:partner:60.00:outstanding',
                'redelivery:partner:120.00:outstanding',
            ]);
    });

    it('asks who pays rather than assuming, needs a reason, and sends for free when there is no extra cost', function () {
        $order = undeliveredFailedOrder();

        expect(fn () => undeliveredResend($order, '120.00', null))->toThrow(InvalidArgumentException::class, 'Choose who pays the ৳120.00')
            ->and(fn () => app(ResendUndeliveredOrder::class)->handle($this->staff, $order->refresh(), deliveryOutcomeTaka('0.00'), null, [], '  '))
            ->toThrow(InvalidArgumentException::class, 'Give a reason');

        $resend = undeliveredResend($order, '0.00', null);

        expect($resend->charge_amount->toDecimal())->toBe('0.00')
            ->and($resend->responsibility)->toBeNull()
            ->and(deliveryOutcomeCharges($order))->toBe(['return_charge:partner:60.00:outstanding']);
    });

    it('goes out again only by being sent again, never by moving its delivery by hand', function () {
        $order = undeliveredFailedOrder();
        $refused = __('orders.admin.refused.failed_send_again');
        $move = fn (string $to) => $this->actingAs($this->staff)->post(route('admin.orders.delivery-status.advance', $order->public_id), ['status' => $to, 'reason' => 'Moved by hand.']);
        $page = fn () => $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id));

        $page()->assertInertia(fn (Assert $shown) => $shown
            ->where('order.lifecycle.delivery.available_actions', fn ($actions) => ! collect($actions)->contains('courier_assigned') && collect($actions)->contains('on_hold'))
            ->where('order.lifecycle.delivery.locked_reason', $refused));

        $move('courier_assigned')->assertSessionHasErrors(['status' => $refused]);

        // Stopped on hold, it is still not put back on the road by hand.
        $move('on_hold')->assertSessionHasNoErrors();
        foreach (['courier_assigned', 'shipped', 'out_for_delivery'] as $to) {
            $move($to)->assertSessionHasErrors(['status' => $refused]);
        }

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::OnHold)
            ->and(OrderRedelivery::query()->where('order_id', $order->id)->count())->toBe(0);
        $page()->assertInertia(fn (Assert $shown) => $shown->where('delivery_settlement.undelivered.can_resend', true));

        // Sent again, from there too: the attempt and its charge are recorded.
        $resend = undeliveredResend($order);

        expect($resend->attempt)->toBe(2)
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::CourierAssigned);
    });

    it('ends refunded when the refund completes while its delivery is on hold', function () {
        $order = undeliveredFailedOrder();
        $refund = app(RequestUndeliveredRefund::class)->handle($this->staff, $order, 'Customer cancelled')->refundRequest;
        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::OnHold, $this->staff, 'Stopped for a look.');

        $refund->transitionTo(RefundStatus::Approved)->save();
        $refund->transitionTo(RefundStatus::Processed)->save();

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Refunded);
    });

    it('splits a shared trip exactly and refuses one that does not add up', function () {
        $order = undeliveredFailedOrder();

        expect(fn () => undeliveredResend($order, '120.00', ChargeResponsibility::Shared, ['banij' => deliveryOutcomeTaka('50.00')]))
            ->toThrow(InvalidArgumentException::class);

        undeliveredResend($order, '120.00', ChargeResponsibility::Shared, [
            'banij' => deliveryOutcomeTaka('70.00'),
            'courier' => deliveryOutcomeTaka('50.00'),
        ]);

        expect(deliveryOutcomeCharges($order))->toBe([
            'return_charge:partner:60.00:outstanding',
            'redelivery:banij:70.00:recorded',
            'redelivery:courier:50.00:recoverable',
        ]);
    });

    it('stops at the delivery attempt limit, and only an order whose delivery failed can be sent again', function () {
        app(DeliveryAttemptLimit::class)->configure(testPlatformStaff(PlatformRole::SuperAdmin), 2);
        $order = undeliveredFailedOrder();

        undeliveredResend($order, '0.00', null);
        expect(fn () => undeliveredResend($order, '0.00', null))->toThrow(InvalidArgumentException::class, 'Only an order whose delivery failed');

        $order->refresh()->moveDeliveryTo(OrderDeliveryStatus::Shipped, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        deliveryOutcomeRecord($order, DeliveryOutcome::FailedDelivery, ['returnStatus' => ReturnProgress::Pending]);

        expect(fn () => undeliveredResend($order, '0.00', null))->toThrow(InvalidArgumentException::class, 'All 2 delivery attempts have been used');
    });
});

describe('refunding an undelivered order the customer no longer wants', function () {
    it('opens a refund of the goods and the delivery for an administrator to decide, and ends the order as refunded once the money is back', function () {
        $order = undeliveredFailedOrder();

        $row = app(RequestUndeliveredRefund::class)->handle($this->staff, $order, 'Customer called and cancelled');
        $refund = $row->refundRequest;

        // Everything the customer paid for the order: ৳2,600 goods + ৳120 delivery.
        expect($row->amount->toDecimal())->toBe('2720.00')
            ->and($row->status)->toBe(UndeliveredRefundStatus::Requested)
            ->and($refund->status)->toBe(RefundStatus::Requested)
            ->and($refund->amount->toDecimal())->toBe('2720.00')
            // Nothing moves by itself, and the order cannot be sent again meanwhile.
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::FailedDelivery)
            ->and(fn () => undeliveredResend($order, '0.00', null))->toThrow(InvalidArgumentException::class, 'already in progress')
            ->and(fn () => app(RequestUndeliveredRefund::class)->handle($this->staff, $order->refresh(), 'again'))->toThrow(InvalidArgumentException::class, 'already in progress');

        $refund->transitionTo(RefundStatus::Approved)->save();
        $refund->transitionTo(RefundStatus::Processed)->save();

        expect($row->refresh()->status)->toBe(UndeliveredRefundStatus::Completed)
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Refunded)
            ->and(deliveryOutcomeProfit($order)->status)->toBe(StorefrontProfitStatus::Cancelled)
            // The failed attempt's return charge still stands.
            ->and(deliveryOutcomeCharges($order))->toBe(['return_charge:partner:60.00:outstanding']);
    });

    it('leaves the order undelivered when an administrator refuses the refund, so it can be sent again', function () {
        $order = undeliveredFailedOrder();
        $row = app(RequestUndeliveredRefund::class)->handle($this->staff, $order, 'Customer called and cancelled');

        $row->refundRequest->transitionTo(RefundStatus::Rejected)->save();

        expect($row->refresh()->status)->toBe(UndeliveredRefundStatus::Rejected)
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::FailedDelivery)
            ->and(undeliveredResend($order, '0.00', null)->attempt)->toBe(2);
    });

    it('refuses cash on delivery and an order that was delivered', function () {
        $cod = undeliveredFailedOrder('cod');

        expect(fn () => app(RequestUndeliveredRefund::class)->handle($this->staff, $cod, 'x'))->toThrow(InvalidArgumentException::class, 'paid online');

        $delivered = deliveryOutcomeShippedOrder('online');
        deliveryOutcomeRecord($delivered, DeliveryOutcome::Delivered);

        expect(fn () => app(RequestUndeliveredRefund::class)->handle($this->staff, $delivered->refresh(), 'x'))->toThrow(InvalidArgumentException::class, 'never delivered');
    });
});

describe('the undelivered order screen', function () {
    it('shows the attempt and both choices, and sends and refunds through them', function () {
        $order = undeliveredFailedOrder();

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('delivery_settlement.undelivered.attempt', 1)
                ->where('delivery_settlement.undelivered.limit', 3)
                ->where('delivery_settlement.undelivered.can_resend', true)
                ->where('delivery_settlement.undelivered.can_refund', true)
                ->where('delivery_settlement.undelivered.suggested_charge', '120.00')
                ->where('delivery_settlement.undelivered.refund_amount.amount', '2720.00'));

        $this->actingAs($this->staff)
            ->post(route('admin.orders.undelivered.resend', $order->public_id), ['charge' => '120.00', 'reason' => 'Try again'])
            ->assertSessionHasErrors('resend');

        $this->actingAs($this->staff)
            ->post(route('admin.orders.undelivered.resend', $order->public_id), ['charge' => '120.00', 'responsibility' => 'banij', 'reason' => 'Try again'])
            ->assertSessionHasNoErrors();

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::CourierAssigned);

        $order->refresh()->moveDeliveryTo(OrderDeliveryStatus::Shipped, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        deliveryOutcomeRecord($order, DeliveryOutcome::FailedDelivery, ['returnStatus' => ReturnProgress::Pending]);

        $this->actingAs($this->staff)
            ->post(route('admin.orders.undelivered.refund', $order->public_id), ['reason' => 'Customer no longer wants it'])
            ->assertSessionHasNoErrors();

        expect(OrderUndeliveredRefund::liveFor($order))->not->toBeNull();
    });

    it('is refused to staff who may not move the order, and the attempt limit is an administrator\'s setting', function () {
        $order = undeliveredFailedOrder();
        $viewer = testPlatformStaff(PlatformRole::ReportViewer);

        $this->actingAs($viewer)->post(route('admin.orders.undelivered.resend', $order->public_id), ['charge' => '0', 'reason' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.orders.undelivered.refund', $order->public_id), ['reason' => 'x'])->assertForbidden();

        $admin = testPlatformStaff(PlatformRole::SuperAdmin);
        $this->actingAs($this->staff)->put(route('admin.gateways.delivery-attempts.update'), ['attempts' => 4])->assertForbidden();
        $this->actingAs($admin)->put(route('admin.gateways.delivery-attempts.update'), ['attempts' => 11])->assertSessionHasErrors('attempts');
        $this->actingAs($admin)->put(route('admin.gateways.delivery-attempts.update'), ['attempts' => 4])->assertSessionHasNoErrors();

        expect(app(DeliveryAttemptLimit::class)->attempts())->toBe(4);
    });
});

describe('the undelivered orders list', function () {
    it('shows every order that did not reach its customer by where it stands, and leaves delivered ones out', function () {
        $awaiting = undeliveredFailedOrder();
        $resent = undeliveredFailedOrder();
        undeliveredResend($resent, '0.00', null);
        $refundRequested = undeliveredFailedOrder();
        app(RequestUndeliveredRefund::class)->handle($this->staff, $refundRequested, 'Customer cancelled');
        $refunded = undeliveredFailedOrder();
        $refund = app(RequestUndeliveredRefund::class)->handle($this->staff, $refunded, 'Customer cancelled')->refundRequest;
        $refund->transitionTo(RefundStatus::Approved)->save();
        $refund->transitionTo(RefundStatus::Processed)->save();
        $delivered = deliveryOutcomeShippedOrder();
        deliveryOutcomeRecord($delivered, DeliveryOutcome::Delivered);

        $this->actingAs($this->staff)->get(route('admin.orders.undelivered.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/orders/undelivered')
                ->where('filters.state', 'open')
                ->where('counts', ['open' => 3, 'awaiting' => 1, 'resent' => 1, 'refund_requested' => 1, 'refunded' => 1])
                ->has('orders.data', 3)
                ->where('orders.data', fn ($rows) => collect($rows)->pluck('state', 'reference')->sortKeys()->all() === collect([
                    $awaiting->reference => 'awaiting',
                    $resent->reference => 'resent',
                    $refundRequested->reference => 'refund_requested',
                ])->sortKeys()->all()));

        $this->actingAs($this->staff)->get(route('admin.orders.undelivered.index', ['state' => 'refunded']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.data.0.reference', $refunded->reference)
                ->where('orders.data.0.online', true));

        $this->actingAs($this->staff)->get(route('admin.orders.undelivered.index', ['state' => 'resent']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.reference', $resent->reference)
                ->where('orders.data.0.attempt', 2)
                ->where('orders.data.0.limit', 3));

        $this->actingAs($this->staff)->get(route('admin.orders.undelivered.index', ['search' => $awaiting->reference]))
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.reference', $awaiting->reference));
    });

    it('filters by partner, store and how it is paid, and its tiles count the same', function () {
        $online = undeliveredFailedOrder();
        $cod = undeliveredFailedOrder('cod');
        $mine = ['id' => $online->businessAccount->public_id, 'name' => $online->businessAccount->name];
        $find = fn (array $query) => $this->actingAs($this->staff)->get(route('admin.orders.undelivered.index', $query));

        $find([])->assertInertia(fn (Assert $page) => $page
            ->has('orders.data', 2)
            ->where('options.partners', [$mine])
            ->where('options.stores', [['id' => $online->website->public_id, 'name' => $online->website->name]]));

        foreach (['online' => $online, 'cod' => $cod] as $payment => $order) {
            $find(['payment' => $payment])->assertInertia(fn (Assert $page) => $page
                ->where('filters.payment', $payment)
                ->where('counts.open', 1)
                ->has('orders.data', 1)
                ->where('orders.data.0.reference', $order->reference));
        }

        $find(['partner' => $mine['id'], 'store' => $online->website->public_id])->assertInertia(fn (Assert $page) => $page->has('orders.data', 2));
        $find(['partner' => 'someone-else'])->assertInertia(fn (Assert $page) => $page->has('orders.data', 0)->where('counts.open', 0));
        $find(['store' => 'another-shop'])->assertInertia(fn (Assert $page) => $page->has('orders.data', 0));
        $find(['payment' => 'barter'])->assertInertia(fn (Assert $page) => $page->has('orders.data', 2)->where('filters.payment', null));
    });

    it('finds an undelivered order by its reference in small letters without dashes', function () {
        $awaiting = undeliveredFailedOrder();
        undeliveredFailedOrder();

        $this->actingAs($this->staff)->get(route('admin.orders.undelivered.index', ['search' => strtolower(str_replace('-', '', $awaiting->reference))]))
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 1)->where('orders.data.0.reference', $awaiting->reference));
    });

    it('is only for staff who may see orders', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
            ->get(route('admin.orders.undelivered.index'))
            ->assertForbidden();
    });
});

describe('a partial delivery for many orders at once (D55, amended 2026-12-14)', function () {
    it('records a customer who kept nothing and paid their own delivery charge as a failed delivery waiting for its parcel', function () {
        $order = deliveryOutcomeShippedOrder();

        // The return charge is still to come, so who pays it is asked even with nothing owed now.
        $this->actingAs($this->staff)
            ->post(route('admin.orders.bulk.delivery'), [
                'orders' => [$order->public_id],
                'outcome' => 'partially_delivered',
                'partial_kind' => 'paid_delivery',
            ])
            ->assertSessionHasErrors('responsibility');

        $this->actingAs($this->staff)
            ->post(route('admin.orders.bulk.delivery'), [
                'orders' => [$order->public_id],
                'outcome' => 'partially_delivered',
                'partial_kind' => 'paid_delivery',
                'responsibility' => 'partner',
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('bulk_result.changed', 1)
            // Said as the status it got, which is not "Partially delivered".
            ->assertInertiaFlash('toast.message', '1 order updated to '.DeliveryOutcome::FailedDelivery->label());

        $outcome = OrderDeliveryOutcome::query()->where('order_id', $order->id)->sole();

        expect($outcome->outcome)->toBe(DeliveryOutcome::FailedDelivery)
            ->and($outcome->delivery_charge_collected->toDecimal())->toBe('120.00')
            ->and($outcome->return_status)->toBe(ReturnProgress::Pending)
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::FailedDelivery);
    });

    it('takes the amount entered for each order when a customer paid less than the delivery charge', function () {
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)
            ->post(route('admin.orders.bulk.delivery'), [
                'orders' => [$order->public_id],
                'outcome' => 'partially_delivered',
                'partial_kind' => 'none',
                'responsibility' => 'banij',
                'amounts' => [$order->public_id => '50.00'],
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', '1 order updated to '.DeliveryOutcome::FailedDelivery->label());

        $outcome = OrderDeliveryOutcome::query()->where('order_id', $order->id)->sole();

        expect($outcome->delivery_charge_collected->toDecimal())->toBe('50.00')
            ->and($outcome->responsibility)->toBe(ChargeResponsibility::Banij)
            ->and(collect(deliveryOutcomeCharges($order))->contains(fn (string $charge) => str_starts_with($charge, 'delivery_shortfall:banij:70.00:')))->toBeTrue();
    });

    it('records a customer who kept everything but paid less as delivered, with what was collected and why', function () {
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)
            ->post(route('admin.orders.bulk.delivery'), [
                'orders' => [$order->public_id],
                'outcome' => 'partially_delivered',
                'partial_kind' => 'all',
                'responsibility' => 'partner',
                'amounts' => [$order->public_id => '2500.00'],
                'remarks' => 'Customer had a dent and paid less.',
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('bulk_result.changed', 1)
            ->assertInertiaFlash('toast.message', '1 order updated to '.DeliveryOutcome::Delivered->label());

        $outcome = OrderDeliveryOutcome::query()->where('order_id', $order->id)->sole();

        expect($outcome->outcome)->toBe(DeliveryOutcome::Delivered)
            ->and($outcome->collected_cod_amount->toDecimal())->toBe('2500.00')
            ->and($outcome->adjustment_reason)->toBe('Customer had a dent and paid less.')
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Delivered);
    });
});

describe('recording one delivery outcome for many orders at once (D60)', function () {
    it('records each shipped order as delivered in full, leaves one already delivered alone, and names the order it does not fit', function () {
        $first = deliveryOutcomeShippedOrder();
        $second = deliveryOutcomeShippedOrder();
        $done = deliveryOutcomeShippedOrder();
        deliveryOutcomeRecord($done, DeliveryOutcome::Delivered);
        $unshipped = deliveryOutcomeShippedOrder(ship: false);

        $this->actingAs($this->staff)
            ->post(route('admin.orders.bulk.delivery'), [
                'orders' => [$first->public_id, $second->public_id, $done->public_id, $unshipped->public_id],
                'outcome' => 'delivered',
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('bulk_result.changed', 2)
            ->assertInertiaFlash('bulk_result.unchanged', 1)
            ->assertInertiaFlash('bulk_result.refused.0.reference', $unshipped->reference);

        foreach ([$first, $second] as $order) {
            $outcome = OrderDeliveryOutcome::query()->where('order_id', $order->id)->sole();

            expect($outcome->outcome)->toBe(DeliveryOutcome::Delivered)
                ->and($outcome->collected_cod_amount->toDecimal())->toBe('2720.00')
                ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Delivered);
        }

        expect(OrderDeliveryOutcome::query()->where('order_id', $done->id)->count())->toBe(1)
            ->and(AuditLog::query()->where('action', 'order.bulk_delivery_outcome')->sole()->after['changed'])->toBe(2);
    });

    it('puts the charges of a failed delivery on the one party chosen, order by order', function () {
        $orders = [deliveryOutcomeShippedOrder(), deliveryOutcomeShippedOrder()];

        $this->actingAs($this->staff)
            ->post(route('admin.orders.bulk.delivery'), [
                'orders' => array_map(fn (Order $order) => $order->public_id, $orders),
                'outcome' => 'failed_delivery',
                'responsibility' => 'partner',
                'return_status' => 'pending',
            ])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('bulk_result.changed', 2);

        foreach ($orders as $order) {
            expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::FailedDelivery)
                ->and(OrderDeliveryOutcome::query()->where('order_id', $order->id)->value('responsibility'))->toBe(ChargeResponsibility::Partner)
                ->and(deliveryOutcomeCharges($order))->not->toBe([]);
        }
    });

    it('names Partner or Banij only, never a shared split, and only to staff who may work orders', function () {
        $order = deliveryOutcomeShippedOrder();
        $post = fn (array $fields) => $this->post(route('admin.orders.bulk.delivery'), ['orders' => [$order->public_id], ...$fields]);

        $this->actingAs($this->staff);
        // Partially delivered asks what the customer kept.
        $post(['outcome' => 'partially_delivered'])->assertSessionHasErrors('partial_kind');
        $post(['outcome' => 'failed_delivery', 'responsibility' => 'shared'])->assertSessionHasErrors('responsibility');
        $post(['outcome' => 'failed_delivery', 'responsibility' => 'customer'])->assertSessionHasErrors('responsibility');
        $post(['outcome' => 'failed_delivery', 'responsibility' => 'courier'])->assertSessionHasErrors('responsibility');

        $this->actingAs(testPlatformStaff(PlatformRole::KycManager));
        $post(['outcome' => 'delivered'])->assertForbidden();

        expect(OrderDeliveryOutcome::query()->where('order_id', $order->id)->exists())->toBeFalse();
    });
});
