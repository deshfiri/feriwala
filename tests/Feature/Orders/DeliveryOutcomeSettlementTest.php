<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\ReturnChargeRate;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        // ৳2,720 − ৳120 delivery − ৳1,500 wholesale − ৳27.20 COD charge (1% of ৳2,720).
        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and($profit->released_amount->toDecimal())->toBe('1072.80');
    });
});

describe('a delivery with a reduced COD amount', function () {
    it('keeps the original total, records the adjustment, works the COD charge out on what was collected and credits the rest after 24 hours', function () {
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
        // ৳2,720 − ৳120 − ৳1,500 − ৳25.20 (1% of the ৳2,520 collected) − ৳200 adjustment.
        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and($profit->released_amount->toDecimal())->toBe('874.80')
            ->and($profit->breakdown['cod_adjustment'])->toBe('200.00')
            ->and($profit->breakdown['cod_charge'])->toBe('25.20')
            // Banij's wholesale price and delivery charge are not reduced.
            ->and($profit->breakdown['banij_receivable'])->toBe('1645.20');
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

        // ৳1,320 collected: profit = ৳2,720 − ৳120 − ৳1,500 − ৳13.20 − ৳1,400 = −৳313.20.
        deliveryOutcomeRecord($order, DeliveryOutcome::Delivered, [
            'collectedCod' => deliveryOutcomeTaka('1320.00'),
            'adjustmentReason' => 'Most of the order was refused at the door',
        ]);

        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-02 10:00:00'));

        expect(deliveryOutcomeProfit($order)->status)->toBe(StorefrontProfitStatus::NoProfit)
            ->and(deliveryOutcomeProfit($order)->status_reason)->toBe('cod_shortfall')
            ->and(deliveryOutcomeCharges($order))->toBe(['cod_shortfall:partner:313.20:outstanding'])
            ->and(deliveryOutcomeBalance($this->account))->toBe('0.00');

        // A second sweep charges nothing more.
        deliveryOutcomeSweep(CarbonImmutable::parse('2026-11-02 10:01:00'));
        expect(deliveryOutcomeCharges($order))->toHaveCount(1);

        // Money arrives: the owed shortfall is collected from it at once.
        websiteTestWallet($this->account, '500.00');

        expect(deliveryOutcomeCharges($order))->toBe(['cod_shortfall:partner:313.20:settled'])
            ->and(deliveryOutcomeBalance($this->account))->toBe('186.80');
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

describe('the return charge rate', function () {
    it('follows the administrator\'s setting, 50% by default, and freezes the rate on the outcome', function () {
        expect(app(ReturnChargeRate::class)->percent())->toBe('50.00');

        app(ReturnChargeRate::class)->configure($this->staff, '40');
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

describe('the Update delivery status modal', function () {
    it('previews the settlement from the server and writes nothing', function () {
        $order = deliveryOutcomeShippedOrder();

        $this->actingAs($this->staff)
            ->postJson(route('admin.orders.delivery-outcome.preview', $order->public_id), [
                'outcome' => DeliveryOutcome::FailedDelivery->value,
                'return_status' => ReturnProgress::Confirmed->value,
                'responsibility' => ChargeResponsibility::Partner->value,
            ])
            ->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonPath('return_charge.amount', '60.00')
            ->assertJsonPath('charges.0.kind', 'delivery_shortfall')
            ->assertJsonPath('charges.0.amount.amount', '120.00')
            ->assertJsonPath('charges.1.kind', 'return_charge')
            ->assertJsonPath('charges.1.amount.amount', '60.00');

        // An incomplete choice is answered in words, not with an error page.
        $this->actingAs($this->staff)
            ->postJson(route('admin.orders.delivery-outcome.preview', $order->public_id), [
                'outcome' => DeliveryOutcome::FailedDelivery->value,
                'return_status' => ReturnProgress::Confirmed->value,
            ])
            ->assertOk()
            ->assertJsonPath('valid', false)
            ->assertJsonPath('message', __('delivery_outcome.refused.responsibility_required', ['amount' => '180.00']));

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
                ->where('delivery_settlement.can_record', true)
                ->where('delivery_settlement.delivery_status.value', OrderDeliveryStatus::Delivered->value)
                ->where('delivery_settlement.history.0.outcome', DeliveryOutcome::Delivered->value)
                ->where('delivery_settlement.history.0.collected_cod.amount', '2520.00')
                ->where('delivery_settlement.history.0.cod_adjustment.amount', '200.00')
                ->where('delivery_settlement.history.0.courier_reference', 'CN-7781'));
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

describe('the return charge rate setting', function () {
    it('is shown and changed on the payments settings page by an administrator only', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($admin)->get(route('admin.gateways.switches'))
            ->assertInertia(fn (Assert $page) => $page->where('return_charge.percent', '50.00'));

        $this->actingAs($admin)->put(route('admin.gateways.return-charge.update'), ['percent' => '101'])
            ->assertSessionHasErrors('percent');
        $this->actingAs($this->staff)->put(route('admin.gateways.return-charge.update'), ['percent' => '40'])
            ->assertForbidden();

        $this->actingAs($admin)->put(route('admin.gateways.return-charge.update'), ['percent' => '40'])
            ->assertSessionHasNoErrors();

        expect(app(ReturnChargeRate::class)->percent())->toBe('40.00');
    });
});
