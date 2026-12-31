<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\VerificationCodes;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Courier\Actions\ApplyCourierStatus;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Enums\ShipmentStatusChangeSource;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Actions\ReleaseExpiredReservations;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockEnforcement;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\AdvanceOrderCourierStatus;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\ConfirmCodOrder;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\CorrectCodCollection;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\ResendUndeliveredOrder;
use App\Domain\Order\Actions\SendCodConfirmationCode;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ProductAcceptance;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\PartnerPayableRule;
use App\Domain\Order\Queries\OrderInvoiceDocument;
use App\Domain\Order\Queries\StorefrontProfitSummary;
use App\Domain\Order\Queries\WebsiteOrderPayload;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Risk\OrderHolds;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletService;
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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;

/*
 * A partial delivery and a damaged return (D65), worked through the owner's
 * own example: 2 × ৳1,300 with ৳120 delivery (৳2,720 COD), wholesale ৳750 a
 * unit. The customer keeps one and returns one.
 *
 *   - Collected ৳1,420: Banij takes ৳750 + ৳120 + a 1% Platform fee on the
 *     ৳1,300 product (৳13, D140); the Partner's profit is ৳537.
 *   - Collected ৳800: what was not paid comes off the product, so the fee is 1%
 *     of ৳680: ৳800 − ৳750 − ৳120 − ৳6.80 = −৳76.80, the Partner owes ৳76.80.
 *   - The returned unit carries the return charge (50% of ৳120 = ৳60) on
 *     whoever staff say is responsible, and comes back to Returns alone.
 *   - A returned unit found damaged costs its wholesale price (৳750) to the
 *     Partner or Banij, as staff decide.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-01 08:00:00'));
    $this->seed(RolesAndPermissionsSeeder::class);
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    FeeRule::query()->where('fee_type', FeeType::WebsiteDelivery->value)->delete();
    websiteTestFee(FeeType::WebsiteDelivery, 12000);

    $this->product = websiteTestProduct([
        'wholesale_price' => Money::fromDecimal('750.00', Currency::BDT),
        'minimum_selling_price' => Money::fromDecimal('1000.00', Currency::BDT),
        'maximum_selling_price' => Money::fromDecimal('2000.00', Currency::BDT),
        'suggested_selling_price' => Money::fromDecimal('1300.00', Currency::BDT),
    ]);
    $this->warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    $this->shelf = StockItem::create(['warehouse_id' => $this->warehouse->id, 'product_id' => $this->product->id, 'available' => 50]);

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
        'price' => Money::fromDecimal('1300.00', Currency::BDT),
        'published_at' => now(),
    ]);
});

function partialTaka(string $amount): Money
{
    return Money::fromDecimal($amount, Currency::BDT);
}

/** 2 × ৳1,300 + ৳120 on cash on delivery, its stock committed, handed to a courier. */
function partialShippedOrder(): Order
{
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website->refresh(), new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-PD-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => test()->product->sku, 'quantity' => 2]],
        claimedUnitPrices: [partialTaka('1300.00')],
        claimedTotals: [
            'subtotal' => partialTaka('2600.00'),
            'discount' => partialTaka('0.00'),
            'shipping' => partialTaka('120.00'),
            'tax' => partialTaka('0.00'),
            'grand_total' => partialTaka('2720.00'),
        ],
        paymentMethod: 'cod',
    ));

    foreach ($order->refresh()->items()->with('stockReservation')->get() as $line) {
        if ($line->stockReservation?->status === StockReservationStatus::Active) {
            app(StockReservations::class)->commit($line->stockReservation);
        }
    }

    Shipment::create([
        'order_id' => $order->id,
        'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->firstOrFail()->id,
        'warehouse_id' => test()->warehouse->id,
        'status' => OrderCourierStatus::Assigned,
        'tracking_number' => 'PD-'.Str::upper(Str::random(8)),
        'currency_code' => 'BDT',
        'delivery_charge' => partialTaka('120.00'),
        'cod_amount' => partialTaka('2720.00'),
    ]);

    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
    }

    return $order->refresh();
}

/** The customer kept `$kept` of the 2 and paid `$collected` (null: the kept units' full price). */
function partialRecord(Order $order, int $kept = 1, ?string $collected = null, ?string $reason = null, ChargeResponsibility $responsibility = ChargeResponsibility::Partner): OrderDeliveryOutcome
{
    $line = $order->items()->firstOrFail();

    return app(RecordDeliveryOutcome::class)->handle(test()->staff, $order->refresh(), new DeliveryOutcomeSubmission(
        outcome: DeliveryOutcome::PartiallyDelivered,
        collectedCod: $collected === null ? null : partialTaka($collected),
        adjustmentReason: $reason,
        returnStatus: ReturnProgress::Confirmed,
        responsibility: $responsibility,
        keptQuantities: [$line->public_id => $kept],
    ));
}

function partialProfit(Order $order): PartnerStorefrontProfit
{
    return PartnerStorefrontProfit::query()->where('order_id', $order->id)->firstOrFail();
}

/** Live charges on the order, as kind:party:amount. */
function partialCharges(Order $order): array
{
    return OrderDeliveryCharge::query()->where('order_id', $order->id)->where('entry_type', 'charge')->orderBy('id')->get()
        ->map(fn (OrderDeliveryCharge $charge) => "{$charge->kind->value}:{$charge->party->value}:{$charge->amount->toDecimal()}")
        ->all();
}

/**
 * Where the payment stands: for the customer, on Banij's own screens, and as a list reads it.
 *
 * @return array{customer: string|null, screen: string|null, list: string|null}
 */
function partialPaymentReadings(Order $order): array
{
    $order->refresh();

    return [
        'customer' => OrderPaymentState::forOrder($order)?->value,
        'screen' => OrderPaymentState::withProfit($order)?->value,
        'list' => DB::table('orders as o')->leftJoin('payments as p', 'p.id', '=', 'o.payment_id')->where('o.id', $order->id)
            ->selectRaw(OrderPaymentState::sqlWithProfit('o', 'p').' as state')->value('state'),
    ];
}

function partialBalance(): string
{
    $wallet = Wallet::query()->where('business_account_id', test()->account->id)->first();

    return $wallet === null ? '0.00' : $wallet->refresh()->total->toDecimal();
}

describe('the money on a partial delivery', function () {
    it('gives the Partner ৳537 when the customer keeps one and pays ৳1,420, and charges the ৳60 return', function () {
        $order = partialShippedOrder();

        $outcome = partialRecord($order);

        expect($outcome->product_acceptance)->toBe(ProductAcceptance::Partial)
            ->and($outcome->collected_cod_amount->toDecimal())->toBe('1420.00')
            ->and($outcome->cod_adjustment_amount->toDecimal())->toBe('0.00')
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::PartiallyDelivered)
            ->and(partialCharges($order))->toBe(['return_charge:partner:60.00']);

        $profit = partialProfit($order);
        expect($profit->profit_amount->toDecimal())->toBe('537.00')
            ->and($profit->cost_amount->toDecimal())->toBe('750.00')
            ->and($profit->status)->toBe(StorefrontProfitStatus::Holding);

        // 24 hours on, the profit is paid and the owed ৳60 return charge comes out of it.
        $this->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());

        expect(partialProfit($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(partialBalance())->toBe('477.00');
    });

    it('reads awaiting payment until the profit on what was kept is credited, then paid on every screen', function () {
        $order = partialShippedOrder();
        partialRecord($order);

        // The customer paid the courier; Banij's own screens wait for the Partner's profit.
        expect(partialPaymentReadings($order))->toBe(['customer' => 'paid', 'screen' => 'awaiting', 'list' => 'awaiting']);

        $this->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());

        expect(partialProfit($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(partialPaymentReadings($order))->toBe(['customer' => 'paid', 'screen' => 'paid', 'list' => 'paid']);

        // The order's own page and the staff list say so too.
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.payment.status', 'paid'));
        $this->actingAs($this->staff)->get(route('admin.orders.index', ['payment' => 'paid']))
            ->assertInertia(fn (Assert $page) => $page->where('orders.data', fn ($rows) => collect($rows)->contains(fn ($row) => $row['reference'] === $order->reference && $row['payment'] === 'paid')));

        // The invoice lists the whole order, so it says how much of it was paid, and asks for nothing more.
        $invoice = app(OrderInvoiceDocument::class)->for($order->refresh());
        expect($invoice['payment'])->toBe('paid')
            ->and($invoice['collect'])->toBeNull()
            ->and($invoice['paid_in_part'])->toBe(partialTaka('1420.00')->format());
    });

    it('charges the Partner the ৳76.80 shortfall when the customer keeps one but pays only ৳800', function () {
        $order = partialShippedOrder();

        $outcome = partialRecord($order, collected: '800.00', reason: 'Customer paid less for the kept item.');

        expect($outcome->cod_adjustment_amount->toDecimal())->toBe('620.00');

        $profit = partialProfit($order);
        expect($profit->profit_amount->toDecimal())->toBe('-76.80');

        $this->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());

        expect(partialCharges($order))->toBe(['return_charge:partner:60.00', 'cod_shortfall:partner:76.80'])
            ->and(partialProfit($order)->status)->toBe(StorefrontProfitStatus::NoProfit);
    });

    it('puts the return charge on whoever staff choose', function () {
        $order = partialShippedOrder();

        partialRecord($order, responsibility: ChargeResponsibility::Customer);

        expect(partialCharges($order))->toBe(['return_charge:customer:60.00'])
            ->and(partialProfit($order)->profit_amount->toDecimal())->toBe('537.00');
    });

    it('refuses what does not add up', function (array $kept, ?string $collected, ?string $reason, string $message) {
        $order = partialShippedOrder();
        $line = $order->items()->firstOrFail();

        expect(fn () => app(RecordDeliveryOutcome::class)->handle($this->staff, $order, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            collectedCod: $collected === null ? null : partialTaka($collected),
            adjustmentReason: $reason,
            returnStatus: ReturnProgress::Confirmed,
            responsibility: ChargeResponsibility::Partner,
            keptQuantities: array_key_exists('line', $kept) ? [$line->public_id => $kept['line']] : [],
        )))->toThrow(InvalidArgumentException::class, $message);

        expect(OrderDeliveryOutcome::query()->count())->toBe(0);
    })->with([
        'nothing kept' => [['line' => 0], null, null, 'kept nothing'],
        'everything kept' => [['line' => 2], null, null, 'kept everything'],
        'more than was sent' => [['line' => 3], null, null, 'between 0 and 2'],
        'more collected than the kept items cost' => [['line' => 1], '1500.00', null, 'between 0 and 1420.00'],
        'less collected with no reason' => [['line' => 1], '800.00', null, 'Say why'],
    ]);
});

describe('what comes back', function () {
    it('expects only the returned unit back in Returns', function () {
        $order = partialShippedOrder();

        partialRecord($order);

        $return = CourierReturn::query()->where('order_id', $order->id)->firstOrFail();
        expect($return->status)->toBe(CourierReturnStatus::WaitingForParcel)
            ->and($return->reason)->toBe('partially_delivered')
            ->and($return->items()->firstOrFail()->quantity_sent)->toBe(1)
            ->and($this->shelf->refresh()->processing)->toBe(2);

        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->firstOrFail()->public_id => ['restock' => 1, 'damaged' => 0]]);

        expect($this->shelf->refresh()->processing)->toBe(1)
            ->and($this->shelf->available)->toBe(49);
    });

    it('charges a damaged return\'s wholesale cost to whoever is responsible', function (ChargeParty $party) {
        $order = partialShippedOrder();
        partialRecord($order, responsibility: ChargeResponsibility::Customer);
        $return = CourierReturn::query()->where('order_id', $order->id)->firstOrFail();
        $line = $return->items()->firstOrFail();

        // Without saying who is responsible, nothing is received.
        expect(fn () => app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$line->public_id => ['restock' => 0, 'damaged' => 1]]))
            ->toThrow(ReturnRefused::class, 'Choose who is responsible');

        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$line->public_id => ['restock' => 0, 'damaged' => 1]], null, $party);

        expect(partialCharges($order))->toBe(['return_charge:customer:60.00', "return_damage:{$party->value}:750.00"])
            ->and($line->refresh()->damage_responsibility)->toBe($party->value)
            ->and($this->shelf->refresh()->damaged)->toBe(1);
    })->with([ChargeParty::Partner, ChargeParty::Banij]);
});

describe('a delivery that failed, with nothing paid (D55)', function () {
    /** The customer refused it and paid nothing; the Partner is responsible. */
    function partialFailed(Order $order, ReturnProgress $return = ReturnProgress::Confirmed): OrderDeliveryOutcome
    {
        return app(RecordDeliveryOutcome::class)->handle(test()->staff, $order->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            deliveryChargeCollected: partialTaka('0.00'),
            returnStatus: $return,
            responsibility: ChargeResponsibility::Partner,
        ));
    }

    it('takes the delivery charge and the return charge from the Partner\'s wallet, and the damaged item\'s price too', function () {
        websiteTestWallet($this->account, '1000.00');
        $order = partialShippedOrder();

        partialFailed($order);

        // ৳120 delivery the customer did not pay + ৳60 return charge = ৳180, taken at once.
        expect(partialCharges($order))->toBe(['delivery_shortfall:partner:120.00', 'return_charge:partner:60.00'])
            ->and(OrderDeliveryCharge::query()->where('order_id', $order->id)->pluck('status')->map->value->unique()->values()->all())->toBe(['posted'])
            ->and(partialBalance())->toBe('820.00');

        // Both units come back; one is damaged on the Partner's account: its wholesale price, ৳750, is taken too.
        $return = CourierReturn::query()->where('order_id', $order->id)->firstOrFail();
        expect($return->items()->firstOrFail()->quantity_sent)->toBe(2);

        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->firstOrFail()->public_id => ['restock' => 1, 'damaged' => 1]], null, ChargeParty::Partner);

        expect(partialCharges($order))->toBe(['delivery_shortfall:partner:120.00', 'return_charge:partner:60.00', 'return_damage:partner:750.00'])
            ->and(partialBalance())->toBe('70.00')
            ->and($this->shelf->refresh()->available)->toBe(49)
            ->and($this->shelf->damaged)->toBe(1)
            ->and($this->shelf->processing)->toBe(0);
    });

    it('charges the return only once the return is confirmed', function () {
        websiteTestWallet($this->account, '1000.00');
        $order = partialShippedOrder();

        partialFailed($order, ReturnProgress::Pending);

        expect(partialCharges($order))->toBe(['delivery_shortfall:partner:120.00'])
            ->and(partialBalance())->toBe('880.00');
    });

    it('keeps what the wallet cannot cover as owed, and collects it by itself at the next top-up', function () {
        $order = partialShippedOrder();

        partialFailed($order);

        expect(OrderDeliveryCharge::query()->where('order_id', $order->id)->pluck('status')->map->value->unique()->values()->all())->toBe(['outstanding'])
            ->and(partialBalance())->toBe('0.00');

        websiteTestWallet($this->account, '500.00');
        app(RecoverOutstandingCharges::class)->handle($this->account->id);

        expect(OrderDeliveryCharge::query()->where('order_id', $order->id)->pluck('status')->map->value->unique()->values()->all())->toBe(['settled'])
            ->and(partialBalance())->toBe('320.00');
    });
});

/** Banij's own gateway, answering yes to everything. */
function partialGatewayOn(): void
{
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
    Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']));
}

describe('a partial delivery paid online (D67)', function () {
    beforeEach(fn () => partialGatewayOn());

    /** The same 2 × ৳1,300 + ৳120, paid in full through Banij's gateway and handed to a courier. */
    function partialPaidOnline(): Order
    {
        $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];

        [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website->refresh(), new WebsiteOrderSubmission(
            deliveryLocation: deliveryTestLocation(),
            reference: 'SF-PO-'.Str::upper(Str::random(6)),
            idempotencyKey: (string) Str::uuid(),
            customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
            shippingAddress: $address,
            billingAddress: $address,
            items: [['sku' => test()->product->sku, 'quantity' => 2]],
            claimedUnitPrices: [partialTaka('1300.00')],
            claimedTotals: [
                'subtotal' => partialTaka('2600.00'),
                'discount' => partialTaka('0.00'),
                'shipping' => partialTaka('120.00'),
                'tax' => partialTaka('0.00'),
                'grand_total' => partialTaka('2720.00'),
            ],
            paymentMethod: 'online',
        ));

        $payment = $order->refresh()->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'sp-'.Str::random(8)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
        }

        return $order->refresh();
    }

    it('refunds the customer ৳1,300 for the item not kept, keeps the delivery paid, and holds the profit on the kept item until the refund is decided', function () {
        $order = partialPaidOnline();

        $outcome = partialRecord($order, responsibility: ChargeResponsibility::Partner);

        expect($outcome->product_acceptance)->toBe(ProductAcceptance::Partial)
            ->and($outcome->collected_cod_amount)->toBeNull()
            ->and(partialCharges($order))->toBe(['return_charge:partner:60.00']);

        $refund = RefundRequest::query()->where('payment_id', $order->payment_id)->sole();
        expect($refund->amount->toDecimal())->toBe('1300.00')
            ->and($refund->status)->toBe(RefundStatus::Requested);

        $profit = partialProfit($order);
        expect($profit->cost_amount->toDecimal())->toBe('750.00')
            ->and($profit->status_reason)->toBe('refund_open');

        // A corrected outcome opens no second refund while the first is open.
        partialRecord($order, responsibility: ChargeResponsibility::Partner);
        expect(RefundRequest::query()->where('payment_id', $order->payment_id)->count())->toBe(1);
    });
});

describe('a partial delivery nobody has counted', function () {
    /** Packed and handed over, which a courier's report needs. */
    function partialDispatch(Order $order): void
    {
        foreach ([OrderStatus::Processing, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::Shipped] as $step) {
            $order->refresh()->moveTo($step, new StatusChange(reason: 'Dispatched by the test.'), OrderStatusChangeSource::Staff);
        }
    }

    /** The courier's own word that part of the parcel was kept: nothing says how much. */
    function partialCourierSays(Order $order): void
    {
        $shipment = Shipment::query()->where('order_id', $order->id)->firstOrFail();

        partialDispatch($order);

        app(AdvanceOrderCourierStatus::class)->handle($order->refresh(), OrderCourierStatus::Assigned, test()->staff, 'Booked by the test.');

        app(ApplyCourierStatus::class)->handle($shipment, CourierProviderCode::Redx, 'partial-delivered', ShipmentStatusChangeSource::Webhook);

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::PartiallyDelivered)
            ->and(OrderDeliveryOutcome::query()->where('order_id', $order->id)->exists())->toBeFalse();
    }

    /** What staff say the customer kept, after the courier's word. */
    function partialCount(Order $order, int $kept, array $options = []): OrderDeliveryOutcome
    {
        return app(RecordDeliveryOutcome::class)->handle(test()->staff, $order->refresh(), new DeliveryOutcomeSubmission(...[
            'outcome' => DeliveryOutcome::PartiallyDelivered,
            'responsibility' => ChargeResponsibility::Partner,
            'keptQuantities' => [$order->items()->firstOrFail()->public_id => $kept],
            ...$options,
        ]));
    }

    /** Where the profit stands, why, and what the wallet holds, once the 24 hours are over. */
    function partialAfterHold(Order $order): array
    {
        test()->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());
        $profit = partialProfit($order);

        return [$profit->status->value, $profit->status_reason, partialBalance()];
    }

    it('pays no profit on the courier\'s word alone, and shows no figure as if it were earned', function () {
        $order = partialShippedOrder();

        partialCourierSays($order);

        expect(partialAfterHold($order))->toBe(['review_required', 'kept_not_recorded', '0.00']);

        $shown = app(StorefrontProfitSummary::class)->forOrder($order);
        expect($shown['profit'])->toBeNull()
            ->and($shown['breakdown'])->toBeNull()
            ->and($shown['release_at'])->toBeNull()
            ->and($shown['reason'])->toBe(__('storefront_profit.reasons.kept_not_recorded'))
            ->and(app(CorrectCodCollection::class)->refusal($order))->toBe(__('storefront_profit.cod.refused.kept_not_recorded'));
    });

    it('says on the server why its payment reads as it does, and changes nothing', function () {
        $order = partialShippedOrder();
        partialCourierSays($order);
        $report = function (string $orders): string {
            expect(Artisan::call('orders:payment', ['orders' => $orders]))->toBe(0);

            return (string) preg_replace('/ ?\.{2,} ?/', ' = ', Artisan::output());
        };

        expect($report($order->reference))
            ->toContain('What was kept = Not recorded yet')
            ->toContain('Staff and Partner see = Awaiting payment')
            ->toContain('Partner profit = Needs review');

        partialCount($order, 1);
        partialAfterHold($order);
        $before = [partialProfit($order)->getRawOriginal(), $order->refresh()->getRawOriginal(), partialBalance()];

        // Typed in small letters, beside one that does not exist.
        $said = $report(strtolower($order->reference).', ORD-000000-NOTHERE1');

        expect($said)
            ->toContain('What was kept = Recorded, collected 1420.00')
            ->toContain('Staff and Partner see = Paid')
            ->toContain('Customer sees = Paid')
            ->toContain('Partner profit = Credited')
            ->toContain('Credited to the wallet = '.partialProfit($order)->netCredited()->toDecimal())
            ->toContain('ORD-000000-NOTHERE1 = No such order')
            ->not->toContain((string) $order->customer['name'])
            ->and([partialProfit($order)->getRawOriginal(), $order->refresh()->getRawOriginal(), partialBalance()])->toBe($before)
            ->and(Artisan::call('orders:payment', ['orders' => ' , ']))->toBe(1)
            ->and(Artisan::call('orders:payment', ['orders' => 'ORD-000000-NOTHERE1']))->toBe(1);
    });

    it('never reads paid while nobody has counted, and has no payment due when the customer kept nothing', function () {
        websiteTestWallet($this->account, '500.00');
        $order = partialShippedOrder();
        partialCourierSays($order);

        expect(partialAfterHold($order)[0])->toBe('review_required')
            ->and(partialPaymentReadings($order))->toBe(['customer' => 'awaiting', 'screen' => 'awaiting', 'list' => 'awaiting']);

        partialCount($order, 0, ['deliveryChargeCollected' => partialTaka('100.00')]);

        expect(partialProfit($order)->status)->toBe(StorefrontProfitStatus::NoProfit)
            ->and(partialPaymentReadings($order))->toBe(['customer' => 'nothing_to_pay', 'screen' => 'nothing_to_pay', 'list' => 'nothing_to_pay']);

        // The staff list and its filter, the order's own page, and the Partner's list and page.
        $listed = fn (string $payment) => fn (Assert $page) => $page->where('orders.data', fn ($rows) => collect($rows)->contains(fn ($row) => $row['reference'] === $order->reference) === ($payment === 'nothing_to_pay'));

        foreach (['nothing_to_pay', 'awaiting', 'paid'] as $payment) {
            $this->actingAs($this->staff)->get(route('admin.orders.index', ['payment' => $payment]))->assertOk()->assertInertia($listed($payment));
        }

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.payment.status', 'nothing_to_pay'));

        $this->actingAs($this->account->owner)->get(route('orders.index', ['payment' => 'nothing_to_pay']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('orders.data', fn ($rows) => collect($rows)->contains(fn ($row) => $row['payment_label'] === 'No payment due' && $row['payment_tone'] === 'neutral')));

        $this->actingAs($this->account->owner)->get(route('store-orders.show', $order->public_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('order.payment', 'nothing_to_pay'));

        // The invoice lists the whole order and asks for none of it.
        $invoice = app(OrderInvoiceDocument::class)->for($order->refresh());
        expect($invoice['payment'])->toBe('nothing_to_pay')
            ->and($invoice['collect'])->toBeNull()
            ->and($invoice['paid_in_part'])->toBeNull();
    });

    it('reads as a failed delivery on both panels and to the customer once staff record that they paid the delivery charge only', function () {
        websiteTestWallet($this->account, '500.00');
        $order = partialShippedOrder();
        partialCourierSays($order);
        expect($order->refresh()->stage)->toBe(OrderStage::PartiallyDelivered);

        partialCount($order, 0, ['deliveryChargeCollected' => $order->delivery]);

        // The words change; the order's own delivery status, which decides what may be done next, does not.
        expect($order->refresh()->stage)->toBe(OrderStage::DeliveryFailed)
            ->and($order->delivery_status)->toBe(OrderDeliveryStatus::PartiallyDelivered)
            ->and($order->shownDeliveryStatus())->toBe(OrderDeliveryStatus::FailedDelivery);

        // The Partner: their list, its status filter, and the order's page.
        $this->actingAs($this->account->owner)->get(route('orders.index', ['status' => 'delivery_failed']))
            ->assertInertia(fn (Assert $page) => $page->where('orders.data', fn ($rows) => collect($rows)->pluck('status_label')->all() === ['Delivery failed']));
        $this->actingAs($this->account->owner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.progress.label', 'Delivery failed')
                ->where('order.delivery', 'failed_delivery')
                ->where('timeline.exception', 'delivery_failed'));

        // Staff: the tab it sits under, and the order's page.
        foreach (['delivery_failed' => true, 'partially_delivered' => false] as $tab => $listed) {
            $this->actingAs($this->staff)->get(route('admin.orders.index', ['tab' => $tab]))
                ->assertInertia(fn (Assert $page) => $page->where('orders.data', fn ($rows) => collect($rows)->contains('reference', $order->reference) === $listed));
        }
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.lifecycle.delivery.status_label', 'Failed delivery'));

        // The customer, on their store's tracking page.
        expect(app(WebsiteOrderPayload::class)->for($order))->toMatchArray(['stage' => 'delivery_failed', 'stage_label' => 'Delivery failed']);

        // Nothing is charged for a delivery they paid in full; the return is on whoever staff chose, once it is back.
        expect(partialCharges($order))->toBe([])->and(partialBalance())->toBe('500.00');
        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]]);
        expect(partialCharges($order))->toBe(['return_charge:partner:60.00'])
            ->and(partialBalance())->toBe('440.00')
            // Its parcel is back, and there is nothing left to do about it (D158).
            ->and($order->refresh()->stage)->toBe(OrderStage::Returned);

        // Counted before this was so: worked out again when it goes live.
        DB::table('orders')->where('id', $order->id)->update(['stage' => 'partially_delivered']);
        (require database_path('migrations/2027_03_29_100000_read_a_partly_delivered_order_by_what_was_kept.php'))->up();
        expect($order->refresh()->stage)->toBe(OrderStage::Returned);
    });

    it('is paid after all once staff correct a count of nothing, and has no payment due again when that was wrong', function () {
        websiteTestWallet($this->account, '500.00');
        $order = partialShippedOrder();
        partialCourierSays($order);
        $nothing = ['deliveryChargeCollected' => partialTaka('100.00')];

        partialCount($order, 0, $nothing);
        expect(partialPaymentReadings($order))->toBe(['customer' => 'nothing_to_pay', 'screen' => 'nothing_to_pay', 'list' => 'nothing_to_pay']);

        partialCount($order, 1);
        expect(partialPaymentReadings($order))->toBe(['customer' => 'paid', 'screen' => 'awaiting', 'list' => 'awaiting'])
            ->and($order->refresh()->stage)->toBe(OrderStage::PartiallyDelivered)
            ->and(partialAfterHold($order)[0])->toBe('released')
            ->and(partialPaymentReadings($order))->toBe(['customer' => 'paid', 'screen' => 'paid', 'list' => 'paid']);

        partialCount($order, 0, $nothing);
        expect(partialPaymentReadings($order))->toBe(['customer' => 'nothing_to_pay', 'screen' => 'nothing_to_pay', 'list' => 'nothing_to_pay']);
    });

    it('pays no profit on a partial delivery saved without what was kept', function () {
        $order = partialShippedOrder();

        app(RecordDeliveryOutcome::class)->handle(test()->staff, $order, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            deliveryChargeCollected: partialTaka('120.00'),
            returnStatus: ReturnProgress::Pending,
            responsibility: ChargeResponsibility::Partner,
        ));

        expect(partialAfterHold($order))->toBe(['review_required', 'kept_not_recorded', '0.00']);
    });

    it('pays what the kept item earned once staff record it, however late', function () {
        $order = partialShippedOrder();
        partialCourierSays($order);
        partialAfterHold($order);

        $outcome = partialCount($order, 1);

        expect($outcome->collected_cod_amount->toDecimal())->toBe('1420.00')
            ->and($outcome->product_acceptance)->toBe(ProductAcceptance::Partial)
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::PartiallyDelivered)
            ->and(CourierReturn::query()->where('order_id', $order->id)->sole()->items()->sole()->quantity_sent)->toBe(1)
            // The 24 hours were over already: the next sweep pays it.
            // Its 24 hours are over, so the Partner is not told to wait for them.
            ->and($this->account->owner->notifications()->get()->pluck('data.event')->all())->not->toContain('orders.storefront_profit_pending')
            ->and(partialAfterHold($order))->toBe(['released', null, '537.00'])
            ->and(partialProfit($order)->collected_amount->toDecimal())->toBe('1420.00');
    });

    it('keeps who confirmed the cash when the parcel arrives after the profit was paid', function () {
        $order = partialShippedOrder();
        partialCourierSays($order);
        partialCount($order, 1);
        partialAfterHold($order);

        $this->travelTo(now()->addDays(3));
        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle(testPlatformStaff(PlatformRole::SuperAdmin), $return, [$return->items()->sole()->public_id => ['restock' => 1, 'damaged' => 0]]);

        expect(partialProfit($order)->cod_confirmed_by)->toBe($this->staff->id)
            ->and(partialProfit($order)->profit_amount->toDecimal())->toBe('537.00');
    });

    it('settles an order the customer kept nothing of: no profit, and the return charged when it is back', function () {
        websiteTestWallet($this->account, '500.00');
        $order = partialShippedOrder();
        partialCourierSays($order);

        // What they paid for the delivery is said outright, never taken for nothing.
        expect(fn () => partialCount($order, 0))->toThrow(InvalidArgumentException::class, 'enter what they paid for the delivery')
            ->and(fn () => partialCount($order, 0, ['collectedCod' => partialTaka('120.00'), 'deliveryChargeCollected' => partialTaka('0.00')]))
            ->toThrow(InvalidArgumentException::class, 'enter what they paid for the delivery');

        $outcome = partialCount($order, 0, ['deliveryChargeCollected' => partialTaka('100.00')]);

        // ৳20 of the delivery charge was not paid.
        expect($outcome->product_acceptance)->toBe(ProductAcceptance::Refused)
            ->and($outcome->collected_cod_amount)->toBeNull()
            ->and(partialCharges($order))->toBe(['delivery_shortfall:partner:20.00'])
            ->and(partialAfterHold($order))->toBe(['no_profit', 'nothing_kept', '480.00'])
            ->and(partialProfit($order)->profit_amount->toDecimal())->toBe('0.00')
            ->and(partialProfit($order)->collected_amount->toDecimal())->toBe('100.00')
            ->and(app(CorrectCodCollection::class)->refusal($order->refresh()))->toBe(__('storefront_profit.cod.refused.nothing_kept'));

        // ৳100 of the ৳120 delivery was paid, and nothing else was owed at the door.
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('order.storefront_profit.cod.collected.amount', '100.00')
            ->where('order.storefront_profit.cod.short_by.amount', '20.00'));

        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]]);

        expect(partialCharges($order))->toBe(['delivery_shortfall:partner:20.00', 'return_charge:partner:60.00'])
            ->and(partialBalance())->toBe('420.00')
            ->and($this->shelf->refresh()->available)->toBe(50);
    });

    it('settles an order the customer kept all of: nothing comes back, and nobody pays for a return', function (?string $paid, ?string $reason, string $profit) {
        $order = partialShippedOrder();
        partialCourierSays($order);

        $outcome = partialCount($order, 2, [
            'responsibility' => null,
            'collectedCod' => $paid === null ? null : partialTaka($paid),
            'adjustmentReason' => $reason,
        ]);

        expect($outcome->product_acceptance)->toBe(ProductAcceptance::Accepted)
            ->and($outcome->return_status)->toBe(ReturnProgress::NotApplicable)
            ->and($outcome->return_charge_amount->toDecimal())->toBe('0.00')
            ->and(partialCharges($order))->toBe([])
            ->and(CourierReturn::query()->where('order_id', $order->id)->sole()->status)->toBe(CourierReturnStatus::Cancelled);

        // Nothing came back, so it is delivered, whatever the courier called it and whatever was paid.
        expect($order->refresh()->stage)->toBe(OrderStage::Delivered)
            ->and($order->delivery_status)->toBe(OrderDeliveryStatus::PartiallyDelivered)
            ->and($order->shownDeliveryStatus())->toBe(OrderDeliveryStatus::Delivered)
            ->and(app(WebsiteOrderPayload::class)->for($order))->toMatchArray(['stage' => 'delivered', 'stage_label' => 'Delivered']);
        $this->actingAs($this->account->owner)->get(route('orders.index', ['status' => 'delivered']))
            ->assertInertia(fn (Assert $page) => $page->where('orders.data', fn ($rows) => collect($rows)->pluck('status_label')->all() === ['Delivered']));
        $this->actingAs($this->account->owner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.progress.label', 'Delivered')
                ->where('order.delivery', 'delivered')
                ->where('timeline.exception', null));
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.lifecycle.delivery.status_label', 'Delivered'));

        expect(partialAfterHold($order))->toBe(['released', null, $profit])
            ->and(partialPaymentReadings($order))->toBe(['customer' => 'paid', 'screen' => 'paid', 'list' => 'paid']);
    })->with([
        'in full' => [null, null, '1074.00'],
        // ৳2,000 − ৳1,500 − ৳120 − 1% of the ৳1,880 the products came to.
        'paying less' => ['2000.00', 'One item had a scratch.', '361.20'],
    ]);

    it('counts what is already back, and charges the return at once', function () {
        websiteTestWallet($this->account, '500.00');
        $order = partialShippedOrder();
        partialCourierSays($order);

        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 1, 'damaged' => 0]], 'The customer kept the other.');

        expect(fn () => partialCount($order, 2))->toThrow(InvalidArgumentException::class, '1 already came back')
            ->and(OrderDeliveryOutcome::query()->count())->toBe(0);

        expect(partialCount($order, 1)->return_status)->toBe(ReturnProgress::Confirmed)
            ->and(partialCharges($order))->toBe(['return_charge:partner:60.00'])
            ->and(partialBalance())->toBe('440.00');
    });

    /** As it was until 2026-12-16: credited on the whole order, a day before this, under the COD fee (D140). */
    function partialCreditedEarly(Order $order, string $amount = '1072.80'): void
    {
        platformFeeBefore(fn () => app(SettleStorefrontProfit::class)->recalculate($order));
        $profit = partialProfit($order);
        $credit = app(WalletService::class)->credit(
            app(OpenWallet::class)->handle(test()->account, Currency::BDT), LedgerTransactionType::SalesCredit, partialTaka($amount),
            new PostingContext(source: 'partner_storefront_profit', description: 'Storefront profit', idempotencyKey: $profit->creditKey()), BalanceType::Withdrawable,
        );
        $profit->transitionTo(StorefrontProfitStatus::Released);
        $profit->forceFill(['status_reason' => null, 'released_amount' => partialTaka($amount), 'released_at' => now(), 'wallet_transaction_id' => $credit->id, 'collected_at' => now(), 'collected_amount' => partialTaka('2720.00')])->save();
        test()->travelTo(now()->addDay());
    }

    it('takes back what was paid before anybody counted', function (int $kept, ?string $paid, string $left, string $collected) {
        $order = partialShippedOrder();
        partialCourierSays($order);
        partialCreditedEarly($order);

        // Brought up to date again without a count, nothing is taken on a guess.
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        expect(partialBalance())->toBe('1072.80')
            ->and(Artisan::call('orders:partial-deliveries'))->toBe(0)
            ->and(Artisan::output())->toContain($order->reference)->toContain('1 (1072.80)');

        partialCount($order, $kept, [
            'responsibility' => $kept === 2 ? null : ChargeResponsibility::Banij,
            'collectedCod' => $paid === null ? null : partialTaka($paid),
            'adjustmentReason' => $paid === null ? null : 'Paid less at the door.',
            'deliveryChargeCollected' => $kept === 0 ? partialTaka('120.00') : null,
        ]);

        // The order page says what was really collected, not what was assumed.
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('order.storefront_profit.cod.collected.amount', $collected));

        expect(partialBalance())->toBe($left)
            ->and(Artisan::call('orders:partial-deliveries'))->toBe(0)
            ->and(Artisan::output())->not->toContain($order->reference);
    })->with([
        'one kept' => [1, null, '535.80', '1420.00'],
        'none kept' => [0, null, '0.00', '120.00'],
        'all kept, for less' => [2, '2000.00', '360.00', '2000.00'],
        'all kept, in full' => [2, null, '1072.80', '2720.00'],
    ]);

    it('pays the rest when what was kept earned more than the whole order did', function () {
        $order = partialShippedOrder();
        partialCourierSays($order);
        // As when the product sold at a loss is the one that came back: less was credited than the rest earned.
        partialCreditedEarly($order, '230.80');

        partialCount($order, 1);

        expect(partialProfit($order)->netCredited()->toDecimal())->toBe('535.80')
            ->and(partialProfit($order)->topUps()->sole()->amount->toDecimal())->toBe('305.00');
    });

    it('charges a loss the count finds after the profit was paid, as if it had been counted in time', function () {
        websiteTestWallet($this->account, '500.00');
        $order = partialShippedOrder();
        partialCourierSays($order);
        partialCreditedEarly($order);

        // ৳800 for one unit: ৳78 short of its wholesale price, the delivery and the COD charge (D65).
        partialCount($order, 1, ['responsibility' => ChargeResponsibility::Banij, 'collectedCod' => partialTaka('800.00'), 'adjustmentReason' => 'Paid less at the door.']);

        expect(partialCharges($order))->toBe(['cod_shortfall:partner:78.00'])
            ->and(partialBalance())->toBe('422.00')
            ->and(partialProfit($order)->status)->toBe(StorefrontProfitStatus::Reversed);

        app(SettleStorefrontProfit::class)->sync($order->refresh());
        expect(partialBalance())->toBe('422.00');
    });

    it('still receives the parcel after all of a paid profit was taken back', function () {
        $order = partialShippedOrder();
        partialCourierSays($order);
        partialCreditedEarly($order);
        partialCount($order, 0, ['deliveryChargeCollected' => partialTaka('120.00')]);
        expect(partialProfit($order)->status)->toBe(StorefrontProfitStatus::Reversed);

        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]]);

        expect($return->refresh()->status)->toBe(CourierReturnStatus::Received)
            ->and($this->shelf->refresh()->available)->toBe(50)
            ->and(partialCharges($order))->toBe(['return_charge:partner:60.00']);
    });

    it('never holds a price raised after the 24 hours against the Partner', function (?string $paid, array $charges) {
        PartnerPayableRule::startAt(now()->toImmutable());
        websiteTestWallet($this->account, '1000.00');
        $order = partialShippedOrder();
        partialCourierSays($order);

        $this->travelTo(now()->addDays(3));
        $this->product->refresh()->forceFill(['wholesale_price' => partialTaka('1400.00')])->save();
        $this->travelTo(now()->addDay());
        partialCount($order, 1, [
            'responsibility' => ChargeResponsibility::Banij,
            'collectedCod' => $paid === null ? null : partialTaka($paid),
            'adjustmentReason' => $paid === null ? null : 'Paid less at the door.',
        ]);
        partialAfterHold($order);

        expect(PartnerPayable::query()->count())->toBe(0)
            ->and(partialCharges($order))->toBe($charges);
    })->with([
        'paid in full: nothing owed' => [null, []],
        'paid less: what it was short by then' => ['800.00', ['cod_shortfall:partner:76.80']],
    ]);

    /*
     * Sent again after its parcel came back and was counted in (found 2026-12-17):
     * the units went out while the count still had them on the shelf, and a second
     * parcel received put them back a second time, out of another order's units.
     */
    it('takes a parcel counted back in out of stock again when it is sent again, so a second return counts it once', function () {
        websiteTestWallet($this->account, '1000.00');
        $order = partialShippedOrder();
        // Another order's units, being worked on: never to be mistaken for these.
        partialShippedOrder();
        $shelf = fn () => $this->shelf->refresh()->only(['available', 'processing', 'damaged']);
        expect($shelf())->toBe(['available' => 46, 'processing' => 4, 'damaged' => 0]);

        app(RecordDeliveryOutcome::class)->handle($this->staff, $order, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            deliveryChargeCollected: partialTaka('120.00'),
            responsibility: ChargeResponsibility::Partner,
        ));
        $first = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $first, [$first->items()->sole()->public_id => ['restock' => 1, 'damaged' => 1]], damageResponsibility: ChargeParty::Banij);
        expect($shelf())->toBe(['available' => 47, 'processing' => 2, 'damaged' => 1]);

        // The clock is held still in these tests: each step comes a little later, as it would.
        $this->travel(1)->hours();
        partialDispatch($order);
        app(ResendUndeliveredOrder::class)->handle($this->staff, $order->refresh(), partialTaka('0.00'), null, [], 'The customer asked for it again.');

        // Both go out again: the one back on the shelf, and one in place of the damaged one.
        expect($shelf())->toBe(['available' => 45, 'processing' => 4, 'damaged' => 1]);

        $this->travel(1)->days();

        foreach ([OrderDeliveryStatus::Shipped, OrderDeliveryStatus::FailedDelivery] as $step) {
            app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), $step, null, 'Nobody was home again.');
        }

        $second = CourierReturn::query()->where('order_id', $order->id)->where('status', CourierReturnStatus::WaitingForParcel->value)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $second, [$second->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]], returnChargeResponsibility: ChargeResponsibility::Banij);

        expect($shelf())->toBe(['available' => 47, 'processing' => 2, 'damaged' => 1]);
    });

    it('puts a parcel counted back in on the road again only by sending it again', function () {
        websiteTestWallet($this->account, '1000.00');
        $order = partialShippedOrder();
        app(RecordDeliveryOutcome::class)->handle($this->staff, $order, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            deliveryChargeCollected: partialTaka('120.00'),
            responsibility: ChargeResponsibility::Partner,
        ));
        $first = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $first, [$first->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]]);
        $refused = __('orders.admin.refused.parcel_back_send_again');

        // Its units are on the shelf: not delivered after all, nor handed to a courier, by any path.
        expect(fn () => app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::CourierAssigned, $this->staff, 'By hand.'))
            ->toThrow(InvalidArgumentException::class, $refused)
            ->and(fn () => app(RecordDeliveryOutcome::class)->handle($this->staff, $order->refresh(), new DeliveryOutcomeSubmission(outcome: DeliveryOutcome::Delivered)))
            ->toThrow(InvalidArgumentException::class, $refused)
            ->and($this->shelf->refresh()->only(['available', 'processing']))->toBe(['available' => 50, 'processing' => 0]);

        $this->travel(1)->hours();
        partialDispatch($order);
        app(ResendUndeliveredOrder::class)->handle($this->staff, $order->refresh(), partialTaka('0.00'), null, [], 'Sent again.');

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::CourierAssigned)
            ->and($this->shelf->refresh()->only(['available', 'processing']))->toBe(['available' => 48, 'processing' => 2]);
    });

    it('receives a parcel while its delivery is on hold, and goes out again only by being sent again', function () {
        websiteTestWallet($this->account, '1000.00');
        $order = partialShippedOrder();
        app(RecordDeliveryOutcome::class)->handle($this->staff, $order, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            deliveryChargeCollected: partialTaka('120.00'),
            returnStatus: ReturnProgress::Pending,
            responsibility: ChargeResponsibility::Partner,
        ));
        $advance = fn (OrderDeliveryStatus $to) => app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), $to, $this->staff, 'Stopped for a look.');
        $advance(OrderDeliveryStatus::OnHold);

        // Neither back to the courier nor to "not shipped", by hand or by booking one: only by sending it again.
        foreach ([OrderDeliveryStatus::NotShipped, OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped] as $to) {
            expect(fn () => $advance($to))->toThrow(InvalidArgumentException::class, __('orders.admin.refused.failed_send_again'));
        }

        // The parcel arrives while it is on hold: it is counted in and the return confirmed.
        $first = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $first, [$first->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]]);

        expect($first->refresh()->status)->toBe(CourierReturnStatus::Received)
            ->and($this->shelf->refresh()->only(['available', 'processing']))->toBe(['available' => 50, 'processing' => 0]);
    });

    it('asks for a held order to be let go on before it is sent again', function () {
        $order = partialShippedOrder();
        app(AdvanceOrderDeliveryStatus::class)->handle($order, OrderDeliveryStatus::FailedDelivery, $this->staff, 'Nobody was home.');
        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::OnHold, $this->staff, 'Stopped for a look.');
        $pdo = DB::connection()->getPdo();
        $pdo->exec('ALTER TABLE orders DISABLE TRIGGER USER');
        DB::table('orders')->where('id', $order->id)->update(['status' => OrderStatus::OnHold->value, 'held_at' => now(), 'hold_reason' => 'Held for a look.']);
        $pdo->exec('ALTER TABLE orders ENABLE TRIGGER USER');

        expect(app(ResendUndeliveredOrder::class)->refusal($order->refresh()))->toBe(__('undelivered.refused.order_held'));
    });

    it('counts the unit sent in place of one lost on the way', function () {
        websiteTestWallet($this->account, '1000.00');
        $order = partialShippedOrder();
        $shelf = fn () => $this->shelf->refresh()->only(['available', 'processing']);

        app(RecordDeliveryOutcome::class)->handle($this->staff, $order, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            deliveryChargeCollected: partialTaka('120.00'),
            responsibility: ChargeResponsibility::Partner,
        ));
        $first = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $first, [$first->items()->sole()->public_id => ['restock' => 1, 'damaged' => 0]], 'The courier lost one.');
        // The lost one is still counted as out, as it always was.
        expect($shelf())->toBe(['available' => 49, 'processing' => 1]);

        $this->travel(1)->hours();
        partialDispatch($order);
        app(ResendUndeliveredOrder::class)->handle($this->staff, $order->refresh(), partialTaka('0.00'), null, [], 'The customer asked for it again.');
        $this->travel(1)->days();

        foreach ([OrderDeliveryStatus::Shipped, OrderDeliveryStatus::FailedDelivery] as $step) {
            app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), $step, null, 'Nobody was home again.');
        }

        $second = CourierReturn::query()->where('order_id', $order->id)->where('status', CourierReturnStatus::WaitingForParcel->value)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $second, [$second->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]], returnChargeResponsibility: ChargeResponsibility::Banij);

        // 50, less the one lost: both sent the second time are back.
        expect($shelf())->toBe(['available' => 49, 'processing' => 1]);
    });

    it('takes the whole parcel out again when every unit of it was lost on the way', function () {
        websiteTestWallet($this->account, '1000.00');
        $order = partialShippedOrder();
        app(RecordDeliveryOutcome::class)->handle($this->staff, $order, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            deliveryChargeCollected: partialTaka('120.00'),
            responsibility: ChargeResponsibility::Partner,
        ));
        $first = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $first, [$first->items()->sole()->public_id => ['restock' => 0, 'damaged' => 0]], 'The courier lost the parcel.');

        $this->travel(1)->hours();
        partialDispatch($order);
        app(ResendUndeliveredOrder::class)->handle($this->staff, $order->refresh(), partialTaka('0.00'), null, [], 'Sent again from the shelf.');

        // The two lost stay counted as out; the two sent in their place leave the shelf.
        expect($this->shelf->refresh()->only(['available', 'processing']))->toBe(['available' => 46, 'processing' => 4]);
    });

    it('is not sent again when the units counted back in are no longer on the shelf', function () {
        $order = partialShippedOrder();
        app(RecordDeliveryOutcome::class)->handle($this->staff, $order, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            deliveryChargeCollected: partialTaka('120.00'),
            responsibility: ChargeResponsibility::Partner,
        ));
        $first = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $first, [$first->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]]);
        // Sold to someone else meanwhile: one unit is left.
        app(StockLedger::class)->move($this->shelf->refresh(), StockBucket::Available, null, 49, StockMovementType::Adjustment);
        partialDispatch($order);

        expect(fn () => app(ResendUndeliveredOrder::class)->handle($this->staff, $order->refresh(), partialTaka('0.00'), null, [], 'The customer asked for it again.'))
            ->toThrow(InvalidArgumentException::class, __('undelivered.refused.stock_gone', ['sku' => $this->product->sku]));

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::FailedDelivery)
            ->and(OrderRedelivery::query()->where('order_id', $order->id)->count())->toBe(0)
            ->and($this->shelf->refresh()->only(['available', 'processing']))->toBe(['available' => 1, 'processing' => 0]);
    });

    it('receives a parcel sent a second time before it is counted', function () {
        websiteTestWallet($this->account, '1000.00');
        $order = partialShippedOrder();
        app(RecordDeliveryOutcome::class)->handle($this->staff, $order, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            deliveryChargeCollected: partialTaka('120.00'),
            responsibility: ChargeResponsibility::Partner,
        ));
        partialDispatch($order);
        app(ResendUndeliveredOrder::class)->handle($this->staff, $order->refresh(), partialTaka('0.00'), null, [], 'The customer asked for it again.');

        foreach ([OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::PartiallyDelivered] as $step) {
            app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), $step, null, 'The courier says so.');
        }

        $return = CourierReturn::query()->where('order_id', $order->id)->where('status', CourierReturnStatus::WaitingForParcel->value)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 1, 'damaged' => 0]], 'One was kept.');

        expect($return->refresh()->status)->toBe(CourierReturnStatus::Received)
            ->and(partialCount($order, 1)->return_status)->toBe(ReturnProgress::Confirmed)
            ->and(partialCharges($order))->toBe(['return_charge:partner:60.00']);
    });

    it('asks for it on the order page, and takes nothing else there', function () {
        $order = partialShippedOrder();
        partialCourierSays($order);
        $line = $order->items()->firstOrFail();
        $page = fn () => $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id));
        $save = fn (array $data) => $this->actingAs($this->staff)->post(route('admin.orders.delivery-outcome.store', $order->public_id), $data);

        $page()->assertInertia(fn (Assert $shown) => $shown
            ->where('delivery_settlement.awaits_count', true)
            ->where('delivery_settlement.can_record', true)
            ->where('delivery_settlement.earns_profit', true)
            ->where('delivery_settlement.paid_profit', null));

        $save(['outcome' => 'delivered'])->assertSessionHasErrors(['outcome' => __('delivery_outcome.refused.count_only')]);
        $save(['outcome' => 'partially_delivered', 'responsibility' => 'partner'])->assertSessionHasErrors(['kept' => __('delivery_outcome.refused.partial_kept_required')]);
        // Something comes back, so somebody pays for its return.
        $save(['outcome' => 'partially_delivered', 'kept' => [$line->public_id => 1]])->assertSessionHasErrors('responsibility');

        $this->actingAs($this->staff)
            ->post(route('admin.orders.bulk.delivery'), ['orders' => [$order->public_id], 'outcome' => 'delivered'])
            ->assertSessionHasNoErrors();
        expect(OrderDeliveryOutcome::query()->count())->toBe(0);

        $this->actingAs($this->staff)
            ->postJson(route('admin.orders.delivery-outcome.preview', $order->public_id), ['outcome' => 'partially_delivered', 'kept' => [$line->public_id => 2], 'collected_cod' => '2000.00', 'adjustment_reason' => 'Scratched'])
            ->assertJsonPath('valid', true)
            ->assertJsonPath('preview.partner_profit.amount', '361.20')
            ->assertJsonPath('charges', []);

        $save(['outcome' => 'partially_delivered', 'kept' => [$line->public_id => 2]])->assertSessionHasNoErrors();

        // Somebody who opened the page before it was saved is refused too, under the lock.
        expect(fn () => app(RecordDeliveryOutcome::class)->handle($this->staff, $order->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered, responsibility: ChargeResponsibility::Partner, keptQuantities: [$line->public_id => 1],
        ), updating: true))->toThrow(InvalidArgumentException::class, __('delivery_outcome.refused.settled'));

        // Recorded once; after that there is nothing left to ask.
        $page()->assertInertia(fn (Assert $shown) => $shown
            ->where('delivery_settlement.awaits_count', false)
            ->where('delivery_settlement.can_record', false));
        $save(['outcome' => 'partially_delivered', 'kept' => [$line->public_id => 1], 'responsibility' => 'partner'])
            ->assertSessionHasErrors(['outcome' => __('delivery_outcome.refused.settled')]);
    });
});

describe('a partial delivery paid online that nobody has counted', function () {
    beforeEach(fn () => partialGatewayOn());

    it('waits for the count, then refunds the goods not kept', function (int $kept, string $refunded) {
        $order = partialPaidOnline();
        foreach ([OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::PartiallyDelivered] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'The courier says so.'), OrderStatusChangeSource::Staff);
        }
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(partialAfterHold($order))->toBe(['review_required', 'kept_not_recorded', '0.00'])
            // Nothing is paid on the day it would have been, so no day is shown.
            ->and(app(StorefrontProfitSummary::class)->forOrder($order)['release_at'])->toBeNull();

        partialCount($order, $kept);

        // The delivery charge they paid stays paid.
        $refund = RefundRequest::query()->where('payment_id', $order->payment_id)->sole();
        expect($refund->amount->toDecimal())->toBe($refunded)
            ->and(partialAfterHold($order)[2])->toBe('0.00');

        // Sent back, and the same count confirmed as its parcel arrives: nothing more is refunded.
        $refund->transitionTo(RefundStatus::Approved)->save();
        $refund->transitionTo(RefundStatus::Processed)->save();
        app(RecordDeliveryOutcome::class)->handle($this->staff, $order->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            returnStatus: ReturnProgress::Confirmed,
            responsibility: ChargeResponsibility::Partner,
            keptQuantities: [$order->items()->sole()->public_id => $kept],
        ));

        expect(RefundRequest::query()->where('payment_id', $order->payment_id)->count())->toBe(1);
    })->with(['one kept' => [1, '1300.00'], 'none kept' => [0, '2600.00']]);
});

/*
 * A part of a cash-on-delivery line picked from another warehouse, where nothing
 * of the line's own holds it (stock not blocking orders, and the line's own hold
 * ran out before the customer confirmed): taken with the order's confirmation, as
 * its own hold would have been (2026-12-17). It lapsed before, and the units left
 * uncounted.
 */
describe('a cash-on-delivery part picked from a warehouse', function () {
    beforeEach(function () {
        app(StockEnforcement::class)->switchTo(false, $this->staff, 'Partners must always be able to order.');
        $this->website->forceFill(['sms_verification_enabled' => true])->save();
        $this->ctg = StockItem::create(['warehouse_id' => Warehouse::create(['code' => 'CTG', 'name' => 'Chattogram'])->id, 'product_id' => $this->product->id, 'available' => 10]);
    });

    function partialCodPlaced(): Order
    {
        $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];

        [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website->refresh(), new WebsiteOrderSubmission(
            deliveryLocation: deliveryTestLocation(),
            reference: 'SF-CP-'.Str::upper(Str::random(6)),
            idempotencyKey: (string) Str::uuid(),
            customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
            shippingAddress: $address,
            billingAddress: $address,
            items: [['sku' => test()->product->sku, 'quantity' => 2]],
            claimedUnitPrices: [partialTaka('1300.00')],
            claimedTotals: [
                'subtotal' => partialTaka('2600.00'),
                'discount' => partialTaka('0.00'),
                'shipping' => partialTaka('120.00'),
                'tax' => partialTaka('0.00'),
                'grand_total' => partialTaka('2720.00'),
            ],
            paymentMethod: 'cod',
        ));

        expect($order->status)->toBe(OrderStatus::CustomerVerificationPending);
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Ran out before the customer confirmed.');

        return $order->refresh();
    }

    function partialCodPick(Order $order): OrderItemAllocation
    {
        return app(AllocateOrderLineSource::class)->handle(
            $order->items()->sole(), AllocationSourceType::Warehouse, test()->ctg->warehouse->public_id, test()->staff, 'Closer to the customer.', quantity: 1,
        );
    }

    it('takes it at once on an order already confirmed', function () {
        $order = partialCodPlaced();
        app(ConfirmCodOrder::class)->handle($order, app(VerificationCodes::class)->issue(SendCodConfirmationCode::PURPOSE, $order->public_id));
        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed);

        partialCodPick($order);

        $this->travel(1)->days();
        app(ReleaseExpiredReservations::class)->handle();
        expect($this->ctg->refresh()->only(['available', 'reserved', 'processing']))->toBe(['available' => 9, 'reserved' => 0, 'processing' => 1]);
    });

    it('takes it at once with a courier booked, and keeps it while a held order waits for its review', function () {
        $booked = partialCodPlaced();
        app(ConfirmCodOrder::class)->handle($booked, app(VerificationCodes::class)->issue(SendCodConfirmationCode::PURPOSE, $booked->public_id));
        $pdo = DB::connection()->getPdo();
        $pdo->exec('ALTER TABLE orders DISABLE TRIGGER USER');
        DB::table('orders')->where('id', $booked->id)->update(['status' => OrderStatus::CourierAssigned->value]);
        $pdo->exec('ALTER TABLE orders ENABLE TRIGGER USER');
        partialCodPick($booked->refresh());
        expect($this->ctg->refresh()->processing)->toBe(1);

        // Waiting for its customer, then held for a look: the part waits with it.
        $waiting = partialCodPlaced();
        $part = partialCodPick($waiting);
        DB::transaction(fn () => app(OrderHolds::class)->hold(Order::query()->lockForUpdate()->findOrFail($waiting->id), OrderStatus::Confirmed));
        expect($part->reservation->refresh()->expires_at->greaterThan(now()->addMonths(6)))->toBeTrue();
    });

    it('keeps the window of a part on a held order the Partner\'s gateway is paying', function () {
        $order = partialCodPlaced();
        $order->payment->forceFill(['gateway' => 'partner_sslcommerz'])->save();
        $pdo = DB::connection()->getPdo();
        $pdo->exec('ALTER TABLE orders DISABLE TRIGGER USER');
        DB::table('orders')->where('id', $order->id)->update(['status' => OrderStatus::OnHold->value, 'held_at' => now(), 'hold_reason' => 'Waiting for the Partner\'s Wallet.']);
        $pdo->exec('ALTER TABLE orders ENABLE TRIGGER USER');

        $part = partialCodPick($order->refresh());

        expect($part->reservation->expires_at->lessThan(now()->addDay()))->toBeTrue();
    });

    it('holds it while the customer may confirm, and takes it when they do', function () {
        $order = partialCodPlaced();

        $part = partialCodPick($order);
        expect($part->reservation->expires_at->equalTo($order->payment->expires_at))->toBeTrue();

        $code = app(VerificationCodes::class)->issue(SendCodConfirmationCode::PURPOSE, $order->public_id);
        app(ConfirmCodOrder::class)->handle($order->refresh(), $code);

        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($this->ctg->refresh()->only(['available', 'reserved', 'processing']))->toBe(['available' => 9, 'reserved' => 0, 'processing' => 1]);
    });
});
