<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ProductAcceptance;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * A partial delivery and a damaged return (D65), worked through the owner's
 * own example: 2 × ৳1,300 with ৳120 delivery (৳2,720 COD), wholesale ৳750 a
 * unit. The customer keeps one and returns one.
 *
 *   - Collected ৳1,420: Banij takes ৳750 + ৳120 + 1% (৳14.20); the Partner's
 *     profit is ৳535.80.
 *   - Collected ৳800: ৳800 − ৳750 − ৳120 − ৳8 = −৳78, the Partner owes ৳78.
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
        PackageFeature::DropshippingEnabled->value => '1',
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

function partialBalance(): string
{
    $wallet = Wallet::query()->where('business_account_id', test()->account->id)->first();

    return $wallet === null ? '0.00' : $wallet->refresh()->total->toDecimal();
}

describe('the money on a partial delivery', function () {
    it('gives the Partner ৳535.80 when the customer keeps one and pays ৳1,420, and charges the ৳60 return', function () {
        $order = partialShippedOrder();

        $outcome = partialRecord($order);

        expect($outcome->product_acceptance)->toBe(ProductAcceptance::Partial)
            ->and($outcome->collected_cod_amount->toDecimal())->toBe('1420.00')
            ->and($outcome->cod_adjustment_amount->toDecimal())->toBe('0.00')
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::PartiallyDelivered)
            ->and(partialCharges($order))->toBe(['return_charge:partner:60.00']);

        $profit = partialProfit($order);
        expect($profit->profit_amount->toDecimal())->toBe('535.80')
            ->and($profit->cost_amount->toDecimal())->toBe('750.00')
            ->and($profit->status)->toBe(StorefrontProfitStatus::Holding);

        // 24 hours on, the profit is paid and the owed ৳60 return charge comes out of it.
        $this->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());

        expect(partialProfit($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(partialBalance())->toBe('475.80');
    });

    it('charges the Partner the ৳78 shortfall when the customer keeps one but pays only ৳800', function () {
        $order = partialShippedOrder();

        $outcome = partialRecord($order, collected: '800.00', reason: 'Customer paid less for the kept item.');

        expect($outcome->cod_adjustment_amount->toDecimal())->toBe('620.00');

        $profit = partialProfit($order);
        expect($profit->profit_amount->toDecimal())->toBe('-78.00');

        $this->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());

        expect(partialCharges($order))->toBe(['return_charge:partner:60.00', 'cod_shortfall:partner:78.00'])
            ->and(partialProfit($order)->status)->toBe(StorefrontProfitStatus::NoProfit);
    });

    it('puts the return charge on whoever staff choose', function () {
        $order = partialShippedOrder();

        partialRecord($order, responsibility: ChargeResponsibility::Customer);

        expect(partialCharges($order))->toBe(['return_charge:customer:60.00'])
            ->and(partialProfit($order)->profit_amount->toDecimal())->toBe('535.80');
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

describe('a partial delivery paid online (D67)', function () {
    beforeEach(function () {
        $settings = app(SettingsRepository::class);
        $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
        $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
        $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
        Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']));
    });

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
