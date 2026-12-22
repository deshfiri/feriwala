<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\CorrectCodCollection;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerPayableEntry;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\PartnerPayableRule;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Events\WalletCredited;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A storefront sale that came to less than the product's wholesale price (D72).
 *
 * The owner's example: the wholesale price was ৳400, the Partner sold at ৳500,
 * and by the time the profit was due it had become ৳550. Paid online, so nothing
 * but the ৳50 is missing. It is charged when the profit would have been paid,
 * taken from the wallet as far as the wallet can carry it, and the rest waits.
 */

beforeEach(function () {
    config(['cache.default' => 'array']);
    waiveWalletCoverCheck();
    $this->travelTo(CarbonImmutable::parse('2026-11-01 08:00:00'));
    $this->seed(RolesAndPermissionsSeeder::class);

    $settings = app(SettingsRepository::class);
    $settings->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    websiteTestFee(FeeType::WebsiteDelivery, 0);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
    Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']));

    payableRuleFrom('2026-10-01 00:00:00');
    // No online payment fee, so the example's figures stand on their own.
    payableGatewayFee('0');

    $taka = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $this->product = websiteTestProduct([
        'wholesale_price' => $taka('400.00'), 'minimum_selling_price' => $taka('420.00'),
        'maximum_selling_price' => $taka('900.00'), 'suggested_selling_price' => $taka('500.00'),
    ]);
    $warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->product->id, 'available' => 50]);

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
        'price' => Money::fromDecimal('500.00', Currency::BDT),
        'published_at' => now(),
    ]);
    $this->delivered = CarbonImmutable::parse('2026-11-01 14:00:00');
});

function payableRuleFrom(string $at): void
{
    DB::table('settings')->where('key', PartnerPayableRule::STARTS_AT)->delete();
    app(SettingsRepository::class)->flush();
    PartnerPayableRule::startAt(CarbonImmutable::parse($at));
}

function payableGatewayFee(string $percent): void
{
    app(PaymentGatewayFee::class)->configure(testPlatformStaff(PlatformRole::SuperAdmin), $percent, false);
}

function payableWholesalePrice(string $price): void
{
    /** @var Product $product */
    $product = test()->product->refresh();
    $product->forceFill(['wholesale_price' => Money::fromDecimal($price, Currency::BDT)])->save();
}

/** A paid storefront order for `$quantity` units at ৳500 each. */
function payableSale(int $quantity = 1, string $method = 'online'): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    $subtotal = $money('500.00')->multipliedBy($quantity);

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website, new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-PB-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => test()->product->sku, 'quantity' => $quantity]],
        claimedUnitPrices: [$money('500.00')],
        claimedTotals: ['subtotal' => $subtotal, 'discount' => $money('0.00'), 'shipping' => $money('0.00'), 'tax' => $money('0.00'), 'grand_total' => $subtotal],
        paymentMethod: $method,
    ));

    if ($method !== 'cod') {
        $payment = $order->refresh()->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'pb-'.Str::random(8)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());
    }

    return $order->refresh();
}

function payableDeliver(Order $order): void
{
    $at = test()->delivered;
    test()->travelTo($at);

    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test', at: $at->subHour()), OrderStatusChangeSource::Staff);
    }

    $order->moveDeliveryTo(OrderDeliveryStatus::Delivered, new StatusChange(reason: 'test', at: $at), OrderStatusChangeSource::Staff);
    app(SettleStorefrontProfit::class)->sync($order->refresh());
}

/** The 24 hours after delivery end and the sweep runs. */
function payableHoldEnds(int $hours = 25): void
{
    $at = test()->delivered->addHours($hours);
    test()->travelTo($at);
    app(ReleaseDueStorefrontProfits::class)->handle($at);
}

/** Sold at ৳500 against ৳400, which is ৳550 by the time the profit is due. */
function payableShortSale(int $quantity = 1): Order
{
    $order = payableSale($quantity);
    payableWholesalePrice('550.00');
    payableDeliver($order);
    payableHoldEnds();

    return $order->refresh();
}

function payableWallet(): Wallet
{
    return app(OpenWallet::class)->handle(test()->account, Currency::BDT)->refresh();
}

function payableFund(string $amount, BalanceType $kind = BalanceType::PlatformCredit): void
{
    app(WalletService::class)->credit(
        payableWallet(),
        $kind === BalanceType::PlatformCredit ? LedgerTransactionType::TopUpCredit : LedgerTransactionType::SalesCredit,
        Money::fromDecimal($amount, Currency::BDT),
        new PostingContext(source: 'test', description: 'Money arrives', idempotencyKey: 'payable-fund-'.Str::random(10)),
        $kind,
    );
}

function payableOf(Order $order): PartnerPayable
{
    return PartnerPayable::query()->where('order_id', $order->id)->firstOrFail();
}

/** @return list<string> */
function payableEntries(Order $order): array
{
    return payableOf($order)->entries()->get()->map(fn (PartnerPayableEntry $entry) => $entry->type.':'.$entry->amount->toDecimal())->all();
}

/** Units of the order's first line come back on a finished return. */
function payableReturn(Order $order, int $units, string $status = 'completed'): int
{
    $id = DB::table('order_returns')->insertGetId([
        'public_id' => (string) Str::ulid(), 'reference' => 'RT-'.Str::upper(Str::random(8)), 'order_id' => $order->id,
        'business_account_id' => $order->business_account_id, 'website_id' => $order->website_id, 'source' => 'staff', 'status' => $status,
        'reason' => 'Customer changed their mind', 'requested_at' => now(), 'received_at' => $status === 'requested' ? null : now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('order_return_items')->insert([
        'public_id' => (string) Str::ulid(), 'order_return_id' => $id, 'order_item_id' => $order->items->first()->id,
        'quantity' => $units, 'approved_quantity' => $units, 'received_quantity' => $status === 'requested' ? 0 : $units, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

describe('raising what is owed', function () {
    it('owes the difference when the wholesale price rose above the selling price', function () {
        $order = payableShortSale();
        $payable = payableOf($order);

        expect($payable->original_amount->toDecimal())->toBe('50.00')
            ->and($payable->remaining()->toDecimal())->toBe('50.00')
            ->and($payable->status)->toBe(PartnerPayableStatus::Pending)
            ->and($payable->reference)->toStartWith('PBL-')
            ->and($payable->details['lines'][0])->toMatchArray([
                'quantity' => 1, 'selling_unit_price' => '500.00', 'wholesale_unit_price' => '550.00',
                'wholesale_unit_price_when_sold' => '400.00', 'shortfall' => '50.00',
            ])
            ->and(payableWallet()->total->toDecimal())->toBe('0.00');

        $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole();
        expect($profit->status)->toBe(StorefrontProfitStatus::NoProfit)->and($profit->status_reason)->toBe('wholesale_shortfall');
    });

    it('takes it from the wallet at once when the wallet has it', function () {
        payableFund('300.00');
        $order = payableShortSale(2);

        expect(payableOf($order)->status)->toBe(PartnerPayableStatus::Paid)
            ->and(payableOf($order)->settled_at)->not->toBeNull()
            ->and(payableEntries($order))->toBe(['recovered:100.00'])
            ->and(payableWallet()->total->toDecimal())->toBe('200.00')
            ->and(WalletTransaction::query()->where('type', LedgerTransactionType::PartnerPayableDebit->value)->count())->toBe(1);
    });

    it('charges nothing before the 24 hours are over', function () {
        payableFund('300.00');
        $order = payableSale();
        payableWholesalePrice('550.00');
        payableDeliver($order);

        // A loss waiting out the hold is not a profit on its way, and says what it is.
        $this->actingAs($this->account->owner)->get(route('wallet.show'))->assertInertia(fn (Assert $page) => $page
            ->where('pending_storefront_profit.count', 0)
            ->where('pending_storefront_profit.next_release_at', null)
            ->where('storefront_profits.data.0.settlement', null)
            ->where('storefront_profits.data.0.reason', __('storefront_profit.reasons.wholesale_shortfall')));

        payableHoldEnds(23);

        expect(PartnerPayable::query()->count())->toBe(0)->and(payableWallet()->total->toDecimal())->toBe('300.00');

        payableHoldEnds(24);
        expect(payableEntries($order))->toBe(['recovered:50.00']);
    });

    it('raises it once however often the order is worked out again', function () {
        $order = payableShortSale();
        $settle = app(SettleStorefrontProfit::class);
        $settle->sync($order);
        $settle->release(PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole()->id);
        payableHoldEnds(60);

        expect(PartnerPayable::query()->count())->toBe(1)->and(payableOf($order)->original_amount->toDecimal())->toBe('50.00');
    });

    it('never follows a wholesale price that changes afterwards', function () {
        $order = payableShortSale();

        foreach (['900.00', '100.00'] as $price) {
            payableWholesalePrice($price);
            app(SettleStorefrontProfit::class)->sync($order);
            expect(payableOf($order)->remaining()->toDecimal())->toBe('50.00')
                ->and(payableOf($order)->status)->toBe(PartnerPayableStatus::Pending);
        }

        expect(PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole()->profit_amount->toDecimal())->toBe('-50.00');
    });

    it('charges a sale delivered before the rule started too, with no person deciding (D86)', function () {
        payableRuleFrom('2026-11-02 00:00:00');
        payableFund('300.00');
        $order = payableShortSale();

        expect(payableOf($order)->original_amount->toDecimal())->toBe('50.00')
            ->and(payableWallet()->total->toDecimal())->toBe('250.00')
            ->and(PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole()->status_reason)->toBe('wholesale_shortfall');
    });

    it('owes the cash on delivery charge with it, and says so', function () {
        $order = payableSale(method: 'cod');
        payableWholesalePrice('550.00');
        payableDeliver($order);
        payableHoldEnds();

        expect(payableOf($order)->original_amount->toDecimal())->toBe('55.00')
            ->and(payableOf($order)->details['breakdown'])->toEqual(['below_wholesale' => '50.00', 'fees' => '5.00', 'earned_on_other_products' => '0.00', 'total' => '55.00'])
            // Its cash can no longer be restated once it was charged.
            ->and(app(CorrectCodCollection::class)->refusal($order))->toBe(__('storefront_profit.cod.refused.shortfall_charged'));
    });

    it('owes the online payment fee the Partner covers with it, on its own line', function () {
        payableGatewayFee('3');
        $order = payableShortSale();

        expect(payableOf($order)->original_amount->toDecimal())->toBe('65.00')
            ->and(payableOf($order)->details['breakdown'])->toEqual(['below_wholesale' => '50.00', 'fees' => '15.00', 'earned_on_other_products' => '0.00', 'total' => '65.00']);
    });

    it('charges a loss worked out on a price staff typed in as well (D86)', function () {
        payableFund('900.00');
        $order = payableSale();
        $item = $order->items()->sole();
        DB::table('order_item_wholesale_backfills')->insert([
            'public_id' => (string) Str::ulid(), 'order_id' => $order->id, 'order_item_id' => $item->id, 'currency_code' => 'BDT', 'unit_price' => '1200.00',
            'reason' => 'Typed from the price list', 'reference' => 'FIN-1', 'created_at' => now(),
        ]);
        payableWholesalePrice('550.00');
        payableDeliver($order);
        payableHoldEnds();

        expect(payableOf($order)->original_amount->toDecimal())->toBe('50.00')
            ->and(PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole()->status)->toBe(StorefrontProfitStatus::NoProfit)
            ->and(payableWallet()->total->toDecimal())->toBe('850.00');
    });

    it('charges nothing for a price raised after the 24 hours were over', function () {
        payableFund('900.00');
        $order = payableSale();
        payableWholesalePrice('500.00');
        payableDeliver($order);
        payableHoldEnds();
        expect(PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole()->status_reason)->toBe('zero_profit');

        // Months later the price goes up: the sale covered its cost when it counted.
        payableWholesalePrice('600.00');
        app(SettleStorefrontProfit::class)->recalculate($order->refresh());
        payableHoldEnds(24 * 60);

        expect(PartnerPayable::query()->count())->toBe(0)
            ->and(PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole()->status)->toBe(StorefrontProfitStatus::ReviewRequired)
            ->and(payableWallet()->total->toDecimal())->toBe('900.00');
    });

    it('charges what was short when the hold ended, when a case kept it waiting longer', function () {
        $order = payableSale();
        payableWholesalePrice('550.00');
        payableDeliver($order);
        $return = payableReturn($order, 1, 'requested');
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        // The case outlasts the hold, and the price rises again meanwhile.
        payableHoldEnds(72);
        payableWholesalePrice('800.00');
        app(SettleStorefrontProfit::class)->recalculate($order->refresh());
        DB::table('order_returns')->where('id', $return)->update(['status' => 'rejected', 'decided_at' => now(), 'decision_note' => 'Not covered.']);
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        payableHoldEnds(73);

        expect(payableOf($order)->original_amount->toDecimal())->toBe('50.00')
            ->and(payableOf($order)->details['lines'][0]['wholesale_unit_price'])->toBe('550.00');
    });

    it('owes a loss of fees alone, once, whatever the price does afterwards (D86)', function () {
        $order = payableSale(method: 'cod');
        payableWholesalePrice('500.00');
        payableDeliver($order);
        payableHoldEnds();
        $profit = fn () => PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole();
        expect($profit()->profit_amount->toDecimal())->toBe('-5.00')->and($profit()->status_reason)->toBe('wholesale_shortfall');

        foreach (['495.00', '502.00'] as $later) {
            payableWholesalePrice($later);
            app(SettleStorefrontProfit::class)->recalculate($order->refresh());
            payableHoldEnds(24 * 40);
        }

        expect(PartnerPayable::query()->count())->toBe(1)
            ->and(payableOf($order)->original_amount->toDecimal())->toBe('5.00')
            ->and(payableOf($order)->details['breakdown'])->toEqual(['below_wholesale' => '0.00', 'fees' => '5.00', 'earned_on_other_products' => '0.00', 'total' => '5.00']);
    });

    it('never charges a reduced collection for a loss only a later price made', function () {
        $order = payableSale(method: 'cod');
        payableWholesalePrice('450.00');
        payableDeliver($order);
        app(CorrectCodCollection::class)->handle(testPlatformStaff(PlatformRole::SuperAdmin), $order->refresh(), Money::fromDecimal('480.00', Currency::BDT), 'The customer was let off twenty taka.');
        $return = payableReturn($order, 1, 'requested');
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        payableHoldEnds(72);
        payableWholesalePrice('600.00');
        app(SettleStorefrontProfit::class)->recalculate($order->refresh());
        DB::table('order_returns')->where('id', $return)->update(['status' => 'rejected', 'decided_at' => now(), 'decision_note' => 'Not covered.']);
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        payableHoldEnds(73);

        expect(DB::table('order_delivery_charges')->where('order_id', $order->id)->where('kind', 'cod_shortfall')->count())->toBe(0)
            ->and(PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole()->status)->toBe(StorefrontProfitStatus::ReviewRequired);
    });

    it('leaves a parcel the courier says was partly kept with a person, until somebody records how much', function () {
        $order = payableSale(2, 'cod');
        payableWholesalePrice('550.00');
        $this->travelTo($this->delivered);

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::PartiallyDelivered] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'courier', at: $this->delivered), OrderStatusChangeSource::Staff);
        }

        app(SettleStorefrontProfit::class)->sync($order->refresh());
        payableHoldEnds();

        $profit = fn () => PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole();
        expect(PartnerPayable::query()->count())->toBe(0)
            ->and($profit()->status)->toBe(StorefrontProfitStatus::ReviewRequired)
            ->and($profit()->status_reason)->toBe('kept_not_recorded');

        // One of the two was kept: only its loss is owed, once that is recorded (D74).
        app(RecordDeliveryOutcome::class)->handle(testPlatformStaff(PlatformRole::SuperAdmin), $order->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            responsibility: ChargeResponsibility::Banij,
            keptQuantities: [$order->items()->sole()->public_id => 1],
        ));
        payableHoldEnds();

        expect(PartnerPayable::query()->where('order_id', $order->id)->sole()->original_amount->toDecimal())->toBe($profit()->profit_amount->negated()->toDecimal())
            ->and($profit()->status_reason)->toBe('wholesale_shortfall');
    });

    it('charges a loss on a price or discount whoever typed it on the order (D86)', function (array $asked, string $madeBy) {
        $order = payableSale();
        $revision = OrderRevision::query()->create([
            'order_id' => $order->id, 'revision_number' => 1, 'status' => 'applied', 'sections' => ['pricing'], 'made_by' => $madeBy,
            'requested_by' => $this->account->owner->id, 'applied_by' => $this->account->owner->id, 'reason' => 'The price was changed on the order.',
            'before_snapshot' => [], 'requested_snapshot' => $asked, 'final_snapshot' => [], 'currency_code' => 'BDT', 'total_before' => $order->total, 'total_after' => $order->total,
            'total_difference' => Money::zero(Currency::BDT), 'stock_difference' => [], 'payment_consequence' => 'none', 'courier_consequence' => 'none',
            'fingerprint' => Str::random(64), 'idempotency_key' => 'test-'.Str::random(8), 'requested_at' => now(), 'applied_at' => now(),
        ]);
        expect($revision->exists)->toBeTrue();
        payableWholesalePrice('550.00');
        payableDeliver($order);
        payableHoldEnds();

        expect(PartnerPayable::query()->count())->toBe(1);
    })->with([
        'a price by staff' => [['lines' => [['id' => 'x', 'sku' => null, 'quantity' => 1, 'unit_price' => '500.00']], 'discount' => null], 'staff'],
        'a discount by staff' => [['lines' => null, 'discount' => '10.00'], 'staff'],
        'only a quantity by staff' => [['lines' => [['id' => 'x', 'sku' => null, 'quantity' => 1, 'unit_price' => null]], 'discount' => null], 'staff'],
        'a price by the business' => [['lines' => [['id' => 'x', 'sku' => null, 'quantity' => 1, 'unit_price' => '500.00']], 'discount' => null], 'partner'],
    ]);

    it('charges nothing when the sale still made a profit', function () {
        $order = payableSale();
        payableWholesalePrice('450.00');
        payableDeliver($order);
        payableHoldEnds();

        expect(PartnerPayable::query()->count())->toBe(0)
            ->and(payableWallet()->total->toDecimal())->toBe('50.00');
    });
});

describe('losses left with a person before D86', function () {
    it('charges one waiting from before on the price it was worked out on, only with --apply', function () {
        payableFund('30.00');
        $order = payableSale();
        payableWholesalePrice('550.00');
        payableDeliver($order);
        // Delivered before D72: no price was kept for the end of its hold, and a
        // person was to decide.
        DB::table('partner_storefront_profit_lines')->update(['hold_end_unit_price' => null]);
        DB::table('partner_storefront_profits')->where('order_id', $order->id)->update(['status' => 'review_required', 'status_reason' => 'negative_profit']);
        // Days pass; the sweep never looks at a profit waiting for a person.
        $this->travelTo($this->delivered->addDays(3));
        // Raised again since, with nothing worked out on it: it never counts against the sale.
        DB::table('products')->where('id', $this->product->id)->update(['wholesale_price' => '900.00']);
        $profit = fn () => PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole();

        $this->artisan('storefront-profit:charge-losses')
            ->expectsOutputToContain('1 of 1 loss(es) would be charged. Nothing was changed')
            ->assertSuccessful();

        expect(PartnerPayable::query()->count())->toBe(0)
            ->and($profit()->status)->toBe(StorefrontProfitStatus::ReviewRequired)
            ->and(payableWallet()->total->toDecimal())->toBe('30.00');

        $this->artisan('storefront-profit:charge-losses --apply')
            ->expectsOutputToContain('Charged 1 of 1 loss(es)')
            ->assertSuccessful();

        expect(payableOf($order)->original_amount->toDecimal())->toBe('50.00')
            ->and(payableOf($order)->remaining()->toDecimal())->toBe('20.00')
            ->and(payableWallet()->total->toDecimal())->toBe('0.00')
            ->and($profit()->status)->toBe(StorefrontProfitStatus::NoProfit)
            ->and($profit()->status_reason)->toBe('wholesale_shortfall');

        $this->artisan('storefront-profit:charge-losses --apply')
            ->expectsOutputToContain('No storefront loss is waiting for review.')
            ->assertSuccessful();
        expect(PartnerPayable::query()->count())->toBe(1);
    });
});

describe('recovering it', function () {
    it('takes what arrives, in part, until it is paid, and never below zero', function () {
        $order = payableShortSale(2);
        payableFund('30.00');

        expect(payableOf($order)->status)->toBe(PartnerPayableStatus::PartiallyPaid)
            ->and(payableOf($order)->remaining()->toDecimal())->toBe('70.00')
            ->and(payableWallet()->total->toDecimal())->toBe('0.00');

        payableFund('500.00');

        expect(payableOf($order)->status)->toBe(PartnerPayableStatus::Paid)
            ->and(payableEntries($order))->toBe(['recovered:30.00', 'recovered:70.00'])
            ->and(payableWallet()->total->toDecimal())->toBe('430.00');
    });

    it('takes it from the next profit too', function () {
        $short = payableShortSale();
        payableWholesalePrice('400.00');
        $this->delivered = $this->delivered->addDays(3);
        $this->travelTo($this->delivered->subHours(5));
        $good = payableSale();
        payableDeliver($good);
        payableHoldEnds();

        // ৳100 earned, ৳50 owed from before.
        expect(payableOf($short)->status)->toBe(PartnerPayableStatus::Paid)
            ->and(payableWallet()->total->toDecimal())->toBe('50.00');
    });

    it('pays the oldest first', function () {
        $first = payableShortSale();
        $this->travelTo($this->delivered->addDays(3));
        payableWholesalePrice('400.00');
        $this->delivered = $this->delivered->addDays(4);
        $second = payableShortSale();

        payableFund('60.00');

        expect(payableOf($first)->status)->toBe(PartnerPayableStatus::Paid)
            ->and(payableOf($second)->remaining()->toDecimal())->toBe('40.00');
    });

    it('takes nothing twice when the sweep and a credit meet', function () {
        $order = payableShortSale();
        payableFund('500.00');
        $again = app(RecoverOutstandingCharges::class);
        $again->handle($this->account->id);
        $again->handle();
        app(PartnerPayables::class)->recover(payableOf($order));

        expect(payableEntries($order))->toBe(['recovered:50.00'])->and(payableWallet()->total->toDecimal())->toBe('450.00');
    });

    it('leaves money that is reserved or kept as a deposit alone', function () {
        payableFund('200.00');
        payableWallet()->forceFill(['required_deposit' => Money::fromDecimal('180.00', Currency::BDT), 'deposit_usable_for_charges' => false])->save();
        $order = payableShortSale();
        $wallet = payableWallet();

        expect($wallet->total->minus($wallet->required_deposit)->isNegative())->toBeFalse()
            ->and(payableOf($order)->recovered_amount->plus($wallet->total)->toDecimal())->toBe('200.00')
            ->and(payableOf($order)->recovered_amount->toDecimal())->toBe('20.00');
    });
});

describe('undoing the sale', function () {
    it('lets go of what was never taken when the products come back', function () {
        $order = payableShortSale();
        payableReturn($order, 1);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(payableOf($order)->status)->toBe(PartnerPayableStatus::Reversed)
            ->and(payableEntries($order))->toBe(['reversed:50.00'])
            ->and(WalletTransaction::query()->where('type', LedgerTransactionType::PartnerPayableDebit->value)->exists())->toBeFalse();
    });

    it('gives back what was taken as the kind of money it was', function () {
        payableFund('20.00');
        payableFund('500.00', BalanceType::Withdrawable);
        $order = payableShortSale();
        expect(payableWallet()->platformCredit()->toDecimal())->toBe('0.00');

        payableReturn($order, 1);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(payableOf($order)->status)->toBe(PartnerPayableStatus::Reversed)
            ->and(payableWallet()->total->toDecimal())->toBe('520.00')
            ->and(payableWallet()->platformCredit()->toDecimal())->toBe('20.00')
            ->and(payableOf($order)->recovered_amount->toDecimal())->toBe('0.00');
    });

    it('keeps only what the units kept are short by', function () {
        $order = payableShortSale(3);
        payableFund('120.00');
        expect(payableOf($order)->remaining()->toDecimal())->toBe('30.00');

        // One of three comes back: ৳100 stays owed, so ৳30 is let go and ৳20 goes back.
        payableReturn($order, 1);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(payableOf($order)->status)->toBe(PartnerPayableStatus::Paid)
            ->and(payableOf($order)->recovered_amount->toDecimal())->toBe('100.00')
            ->and(payableOf($order)->reversed_amount->toDecimal())->toBe('50.00')
            ->and(payableWallet()->total->toDecimal())->toBe('20.00');

        // Working it out again moves nothing more.
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        expect(payableEntries($order))->toBe(['recovered:120.00', 'reversed:30.00', 'returned:20.00']);
    });

    it('never gives back more withdrawable money than it took, over several returns', function () {
        $order = payableSale(4);
        payableWholesalePrice('550.00');
        payableFund('120.00');
        payableFund('80.00', BalanceType::Withdrawable);
        payableDeliver($order);
        payableHoldEnds();
        expect(payableWallet()->total->toDecimal())->toBe('0.00');

        foreach ([1, 2] as $return) {
            payableReturn($order, 1);
            app(SettleStorefrontProfit::class)->sync($order->refresh());
        }

        // ৳200 taken, 120 of it credit; ৳100 back: the ৳80 that could be withdrawn, and ৳20 credit.
        expect(payableWallet()->total->toDecimal())->toBe('100.00')
            ->and(payableWallet()->platformCredit()->toDecimal())->toBe('20.00');

        payableReturn($order, 2);
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        expect(payableWallet()->total->toDecimal())->toBe('200.00')
            ->and(payableWallet()->platformCredit()->toDecimal())->toBe('120.00');
    });

    it('never charges the same loss again as a cash shortfall while a case is open', function () {
        $order = payableSale(method: 'cod');
        payableWholesalePrice('550.00');
        payableDeliver($order);
        payableHoldEnds();
        $return = payableReturn($order, 1, 'requested');
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole();
        expect($profit->status)->toBe(StorefrontProfitStatus::Blocked)
            ->and(app(CorrectCodCollection::class)->refusal($order))->toBe(__('storefront_profit.cod.refused.shortfall_charged'));

        // The case is turned down: what was charged stands, and nothing is added.
        DB::table('order_returns')->where('id', $return)->update(['status' => 'rejected', 'decided_at' => now(), 'decision_note' => 'Not covered.']);
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        payableHoldEnds(60);

        expect($profit->refresh()->status)->toBe(StorefrontProfitStatus::NoProfit)
            ->and(payableOf($order)->remaining()->toDecimal())->toBe('55.00')
            ->and(DB::table('order_delivery_charges')->where('order_id', $order->id)->count())->toBe(0);
    });

    it('moves nothing while the return is still open', function () {
        $order = payableShortSale();
        payableReturn($order, 1, 'requested');
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(payableOf($order)->status)->toBe(PartnerPayableStatus::Pending)->and(payableEntries($order))->toBe([]);
    });

    it('undoes all of it when the order is cancelled', function () {
        payableFund('500.00');
        $order = payableShortSale();
        DB::table('orders')->where('id', $order->id)->update(['cancelled_at' => now()]);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(payableOf($order)->status)->toBe(PartnerPayableStatus::Reversed)
            ->and(payableWallet()->total->toDecimal())->toBe('500.00')
            ->and(payableOf($order)->entries()->where('type', 'returned')->value('reason'))->toContain($order->reference);
    });
});

describe('the records', function () {
    it('cannot be rewritten or removed, and never take more than is owed', function (Closure $tamper) {
        $order = payableShortSale(2);
        payableFund('30.00');

        expect(fn () => DB::transaction(fn () => $tamper(payableOf($order)->id)))->toThrow(QueryException::class);
    })->with([
        'the amount' => fn (int $id) => DB::table('partner_payables')->where('id', $id)->update(['original_amount' => '1.00']),
        'the details' => fn (int $id) => DB::table('partner_payables')->where('id', $id)->update(['details' => '{}']),
        'deleting it' => fn (int $id) => DB::table('partner_payables')->where('id', $id)->delete(),
        'recovering too much' => fn (int $id) => DB::table('partner_payables')->where('id', $id)->update(['recovered_amount' => '500.00']),
        'an entry' => fn (int $id) => DB::table('partner_payable_entries')->where('partner_payable_id', $id)->update(['amount' => '1.00']),
        'deleting an entry' => fn (int $id) => DB::table('partner_payable_entries')->where('partner_payable_id', $id)->delete(),
    ]);

    it('tells the Partner when it is raised, part paid, settled and reversed', function () {
        $owner = $this->account->owner;
        $events = fn () => $owner->notifications()->get()->pluck('data.event')->filter(fn ($event) => str_starts_with($event, 'wallet.payable_'))->countBy()->all();

        $order = payableShortSale(2);
        expect($events())->toBe(['wallet.payable_raised' => 1]);

        payableFund('30.00');
        payableFund('70.00');
        payableReturn($order, 2);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect($events())->toEqualCanonicalizing(['wallet.payable_raised' => 1, 'wallet.payable_partly_recovered' => 1, 'wallet.payable_settled' => 1, 'wallet.payable_reversed' => 1]);

        $rows = collect(app(RecentNotifications::class)->forUser($owner))->filter(fn ($row) => str_contains((string) $row->href, '/wallet/payables/'));
        expect($rows)->toHaveCount(4)->and($rows->every(fn ($row) => ! str_contains($row->title, 'payable_')))->toBeTrue();
    });
});

describe('the Partner screens', function () {
    it('lists what they owe, with how it came about and how to pay it', function () {
        payableWallet();
        $order = payableShortSale();
        $payable = payableOf($order);

        $this->actingAs($this->account->owner)->get(route('wallet.payables.index'))->assertInertia(fn (Assert $page) => $page
            ->component('wallet/payables')
            ->where('totals.outstanding.amount', '50.00')
            ->where('totals.open', 1)
            ->has('payables.data', 1)
            ->where('payables.data.0.reference', $payable->reference)
            ->where('payables.data.0.order.reference', $order->reference)
            ->where('payables.data.0.partner', null)
            // One "Pay now" for all of it: the wallet first, the rest online.
            ->where('pay.pay_url', route('wallet.owed.pay')));

        $this->get(route('wallet.payables.show', $payable->public_id))->assertInertia(fn (Assert $page) => $page
            ->component('wallet/payable')
            ->where('payable.lines.0.selling_unit_price.amount', '500.00')
            ->where('payable.lines.0.wholesale_unit_price.amount', '550.00')
            ->where('payable.lines.0.shortfall.amount', '50.00')
            ->where('settle.url', route('wallet.payables.pay', $payable->public_id)));

        $this->get(route('wallet.show'))->assertInertia(fn (Assert $page) => $page->where('owed.payables.amount', '50.00'));
        // Add money opens once a billing address is on file (else Settings first).
        testBillingAddress($this->account);
        $this->get(route('wallet.top-up.create'))->assertInertia(fn (Assert $page) => $page->where('owed.top_up.amount', '50.00'));
    });

    it('pays it from the wallet when the Partner presses Pay, once', function () {
        $order = payableShortSale();
        $payable = payableOf($order);

        $this->actingAs($this->account->owner)->from(route('wallet.payables.index'))
            ->post(route('wallet.payables.pay', $payable->public_id))->assertSessionHasErrors('payable');

        // Money that reached the wallet without the recovery having run yet.
        Event::fakeFor(fn () => payableFund('80.00'), [WalletCredited::class]);

        $this->post(route('wallet.payables.pay', $payable->public_id))->assertSessionHasNoErrors();
        $this->post(route('wallet.payables.pay', $payable->public_id))->assertSessionHasErrors('payable');

        $entry = $payable->entries()->sole();
        expect($entry->method)->toBe(PartnerPayableEntry::BY_PARTNER)
            ->and($entry->actor_id)->toBe($this->account->owner->id)
            ->and(payableWallet()->total->toDecimal())->toBe('30.00');
    });

    it('finds nobody else\'s', function () {
        $payable = payableOf(payableShortSale());
        $other = websiteTestAccount();

        $this->actingAs($other->owner)->get(route('wallet.payables.show', $payable->public_id))->assertNotFound();
        $this->post(route('wallet.payables.pay', $payable->public_id))->assertNotFound();
        $this->get(route('wallet.payables.index'))->assertInertia(fn (Assert $page) => $page->has('payables.data', 0)->where('totals.outstanding.amount', '0.00'));
        $this->get(route('admin.partner-payables.index'))->assertForbidden();
    });
});

describe('the staff screens', function () {
    it('finds a record by Partner, order, reference and wallet transaction', function () {
        $order = payableShortSale();
        payableFund('20.00');
        $payable = payableOf($order);
        $transaction = $payable->entries()->sole()->walletTransaction;
        $finance = testPlatformStaff(PlatformRole::FinanceManager);

        foreach ([$this->account->name, $order->reference, $payable->reference, $transaction->reference] as $search) {
            $this->actingAs($finance)->get(route('admin.partner-payables.index', ['search' => $search]))
                ->assertInertia(fn (Assert $page) => $page->component('admin/partner-payables/index')->has('payables.data', 1)->where('payables.data.0.partner.name', $this->account->name));
        }

        $count = fn (array $query, int $expected) => $this->get(route('admin.partner-payables.index', $query))->assertInertia(fn (Assert $page) => $page->has('payables.data', $expected));
        $count(['search' => 'nothing like it'], 0);
        $count(['search' => '%'], 0);
        $count(['status' => 'partially_paid'], 1);
        $count(['status' => 'paid'], 0);
        $count(['from' => '2026-11-02', 'to' => '2026-11-02'], 1);
        $count(['to' => '2026-11-01'], 0);

        $this->get(route('admin.partner-payables.show', $payable->public_id))->assertInertia(fn (Assert $page) => $page
            ->component('admin/partner-payables/show')
            ->where('payable.recovered.amount', '20.00')
            ->where('payable.remaining.amount', '30.00')
            ->where('payable.entries.0.transaction.reference', $transaction->reference));
    });

    it('finds a record by its references however they are typed, for staff and for the Partner', function () {
        $order = payableShortSale();
        payableFund('20.00');
        $payable = payableOf($order);
        $transaction = $payable->entries()->sole()->walletTransaction;
        $finance = testPlatformStaff(PlatformRole::FinanceManager);

        foreach ([strtolower(str_replace('-', '', $payable->reference)), str_replace('-', ' ', $order->reference), strtolower(str_replace('-', '', $transaction->reference))] as $search) {
            $this->actingAs($finance)->get(route('admin.partner-payables.index', ['search' => $search]))
                ->assertInertia(fn (Assert $page) => $page->has('payables.data', 1));
            $this->actingAs($this->account->owner)->get(route('wallet.payables.index', ['search' => $search]))
                ->assertInertia(fn (Assert $page) => $page->has('payables.data', 1));
        }
    });

    it('are closed to staff who may not see wallets', function () {
        $staff = testPlatformStaff(PlatformRole::OrderManager);
        $allowed = $staff->can('wallet.view');

        $this->actingAs($staff)->get(route('admin.partner-payables.index'))->assertStatus($allowed ? 200 : 403);
    });
});
