<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\DeliveryChargeSettings;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\PartnerGatewayConfiguration;
use App\Domain\Billing\Models\PartnerGatewayConfigurationVersion;
use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Catalog\Actions\ResolveWholesalePricing;
use App\Domain\Catalog\Actions\SetPriceTiers;
use App\Domain\Catalog\Enums\WholesalePricingMethod;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Actions\ReceivePartnerPurchase;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Order\Actions\AuditStorefrontProfits;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\CodFeeRate;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitLine;
use App\Domain\Order\Models\PartnerStorefrontProfitReversal;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\CorrectLedgerEntry;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerDirection;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Notifications\Orders\StorefrontProfitUpdated;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A Partner's profit on a Storefront order (D34, owner's decisions of 2026-11-25).
 *
 * Both kinds of Partner earn it. Non-Conditional, from Banij's central stock:
 * net selling amount less the platform price frozen on the line. Conditional,
 * from their own stock: those units were paid for when bought, so no purchase
 * cost is charged again — only the service charges (formula 4, 2026-12-14);
 * what they cost, first in, first out, stays on the line and is reported as the
 * prepaid cost. Credited as withdrawable money exactly 24 hours after the
 * authoritative Delivered time, once the money is collected — and only once.
 */

beforeEach(function () {
    waiveWalletCoverCheck();
    // Every scenario lives on one clock: orders are placed and paid the
    // morning of 1 November, delivered later that day, so the 24-hour hold is
    // measured from facts in a known order.
    $this->travelTo(CarbonImmutable::parse('2026-11-01 08:00:00'));
    $this->seed(RolesAndPermissionsSeeder::class);
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    websiteTestFee(FeeType::WebsiteDelivery, 0);

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
    Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']));

    $this->product = websiteTestProduct();

    $warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->product->id, 'available' => 50]);

    $this->staff = testPlatformStaff(PlatformRole::OrderManager);
});

/**
 * A Partner of the given type with a live Storefront selling the product at `$price`.
 *
 * @return array{0: BusinessAccount, 1: Website}
 */
function storefrontProfitPartner(AccountType $type, string $price = '2600.00'): array
{
    $account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $account->forceFill(['account_type' => $type])->save();

    $website = Website::factory()->forAccount($account)->active()->create(['sms_verification_enabled' => false]);

    WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $account->id,
        'product_id' => test()->product->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal($price, Currency::BDT),
        'published_at' => now(),
    ]);

    return [$account->refresh(), $website];
}

/**
 * A paid wholesale purchase that gives the Partner units of the product at a
 * known net cost: `$unit` each, less `$discount` on the line.
 */
function storefrontProfitPurchase(BusinessAccount $account, Product $product, int $quantity, string $unit, string $discount = '0.00', ?CarbonImmutable $paidAt = null): Order
{
    $order = Order::factory()->create(['business_account_id' => $account->id, 'wholesale_destination' => WholesaleDestination::Warehouse, 'paid_at' => $paidAt ?? now()]);
    $unitPrice = Money::fromDecimal($unit, Currency::BDT);
    $subtotal = $unitPrice->multipliedBy($quantity);
    $off = Money::fromDecimal($discount, Currency::BDT);

    $order->items()->create([
        'line_number' => 1,
        'product_id' => $product->id,
        'sku' => $product->sku,
        'product_name' => $product->name,
        'quantity' => $quantity,
        'currency_code' => 'BDT',
        'unit_price' => $unitPrice,
        'line_subtotal' => $subtotal,
        'discount' => $off,
        'line_total' => $subtotal->minus($off),
    ]);

    app(ReceivePartnerPurchase::class)->handle($order->refresh());

    return $order;
}

/**
 * A Storefront order for `$quantity` units at the website's price, less an
 * order discount, cash on delivery or online.
 */
function storefrontProfitPlace(Website $website, int $quantity, string $unit, string $method = 'cod', string $discount = '0.00'): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    $subtotal = $money($unit)->multipliedBy($quantity);
    $off = $money($discount);

    [$order] = app(PlaceWebsiteOrder::class)->handle($website, new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-PR-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => test()->product->sku, 'quantity' => $quantity]],
        claimedUnitPrices: [$money($unit)],
        claimedTotals: [
            'subtotal' => $subtotal,
            'discount' => $off,
            'shipping' => $money('0.00'),
            'tax' => $money('0.00'),
            'grand_total' => $subtotal->minus($off),
        ],
        paymentMethod: $method,
        sellerDiscount: $off->isPositive() ? $off : null,
    ));

    return $order->refresh();
}

/** The gateway confirms the online payment; the order is confirmed from it. */
function storefrontProfitPay(Order $order, GatewayOwnership $ownership = GatewayOwnership::Platform): void
{
    $payment = $order->payment;

    if ($ownership === GatewayOwnership::Partner) {
        // A payment the customer made on the Partner's own gateway (D36). Its
        // ownership is frozen at placement; this storefront has no gateway of
        // its own, so the frozen value is set past the set-once guard — only a
        // test may do this. The D36 receivable path has its own tests; here
        // only the profit's reading of the frozen ownership is under test.
        $configuration = PartnerGatewayConfiguration::create([
            'business_account_id' => $order->business_account_id,
            'website_id' => $order->website_id,
            'provider' => 'sslcommerz',
            'status' => 'active',
        ]);
        $version = PartnerGatewayConfigurationVersion::create([
            'partner_gateway_configuration_id' => $configuration->id,
            'business_account_id' => $order->business_account_id,
            'website_id' => $order->website_id,
            'version' => 1,
            'provider' => 'sslcommerz',
            'mode' => 'sandbox',
            'credentials' => ['store_id' => 'partner-store', 'store_password' => 'partner-pass'],
        ]);

        DB::statement('ALTER TABLE payments DISABLE TRIGGER payments_gateway_ownership_set_once');
        DB::table('payments')->where('id', $payment->id)->update([
            'gateway_ownership' => 'partner',
            'funds_destination' => 'partner',
            'partner_gateway_configuration_version_id' => $version->id,
        ]);
        DB::statement('ALTER TABLE payments ENABLE TRIGGER payments_gateway_ownership_set_once');

        $payment->refresh()->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'pp-'.Str::random(8)])->save();
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        return;
    }

    $payment->transitionTo(PaymentStatus::Initiated)->save();
    $payment->transitionTo(PaymentStatus::Paid);
    $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'sp-'.Str::random(8)])->save();

    app(ConfirmOrderPayment::class)->handle($payment->refresh());
}

/** The courier delivers: the delivery history records Delivered at `$at`. */
function storefrontProfitDeliver(Order $order, CarbonImmutable $at): void
{
    // What happens next (cash confirmed, returns) happens at the delivery.
    test()->travelTo($at);
    $order = $order->refresh();

    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery] as $step) {
        $order->moveDeliveryTo($step, new StatusChange(reason: 'test', at: $at->subHour()), OrderStatusChangeSource::Staff);
    }

    $order->moveDeliveryTo(OrderDeliveryStatus::Delivered, new StatusChange(reason: 'test', at: $at), OrderStatusChangeSource::Staff);

    app(SettleStorefrontProfit::class)->sync($order->refresh());
}

function storefrontProfitConfirmCod(Order $order): PartnerStorefrontProfit
{
    $order = $order->refresh();

    return app(SettleStorefrontProfit::class)->confirmCodCollection(test()->staff, $order, $order->total);
}

function storefrontProfitSweep(CarbonImmutable $at): void
{
    test()->travelTo($at);
    app(ReleaseDueStorefrontProfits::class)->handle($at);
}

function storefrontProfitOf(Order $order): PartnerStorefrontProfit
{
    return PartnerStorefrontProfit::query()->where('order_id', $order->id)->firstOrFail();
}

/** Banij's wholesale price of the product, from now on. */
function storefrontProfitWholesale(string $price): void
{
    test()->product->refresh()->forceFill(['wholesale_price' => Money::fromDecimal($price, Currency::BDT)])->save();
}

/** Cancelled by staff, then taken back. */
function storefrontProfitTakenBack(Order $order): void
{
    app(CancelStoreOrder::class)->handle($order->refresh(), test()->staff, 'The customer changed their mind.');
    app(ReinstateCancelledOrder::class)->handle($order->refresh(), test()->staff, 'They want it after all.');
}

/** The same, as it was left before 2026-12-27: its profit cancelled for good. */
function storefrontProfitMissed(Order $order, string $reason = 'order_cancelled'): void
{
    storefrontProfitTakenBack($order);
    DB::table('partner_storefront_profits')->where('order_id', $order->id)->update(['status' => 'cancelled', 'status_reason' => $reason]);
}

/** Withdrawable money credited to the account for Storefront profit. */
function storefrontProfitCredited(BusinessAccount $account): string
{
    $wallet = Wallet::query()->where('business_account_id', $account->id)->first();

    if ($wallet === null) {
        return '0.00';
    }

    $sum = LedgerEntry::query()
        ->where('wallet_id', $wallet->id)
        ->whereIn('wallet_transaction_id', WalletTransaction::query()->where('idempotency_key', 'like', 'partner-storefront-profit%')->select('id'))
        ->get()
        ->reduce(fn (Money $carry, LedgerEntry $entry) => $carry->plus($entry->credit)->minus($entry->debit), Money::zero(Currency::BDT));

    return $sum->toDecimal();
}

describe('who earns, and how much', function () {
    it('credits a Non-Conditional Partner selling central stock on cash on delivery: selling price less the frozen wholesale price', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');

        // Wholesale ৳1,500 a unit — not the ৳2,500 suggested price, not the ৳0 base cost.
        expect($order->account_type)->toBe(AccountType::NonConditional)
            ->and($order->items->first()->product_cost->toDecimal())->toBe('3000.00');

        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);

        $profit = storefrontProfitOf($order);
        $line = PartnerStorefrontProfitLine::query()->where('order_item_id', $order->items->first()->id)->firstOrFail();
        expect($profit->status)->toBe(StorefrontProfitStatus::Holding)
            ->and($line->cost_basis)->toBe(PartnerStorefrontProfitLine::BASIS_WHOLESALE_PRICE)
            ->and($profit->cost_amount->toDecimal())->toBe('3000.00')
            ->and($profit->profit_amount->toDecimal())->toBe('2148.00')
            ->and($profit->release_at->equalTo($delivered->addHours(24)))->toBeTrue();

        storefrontProfitSweep($delivered->addHours(24));

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(storefrontProfitCredited($account))->toBe('2148.00');
    });

    it('lets staff find a settlement by its order\'s reference without dashes, or by the Partner\'s ID', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 1, '2600.00');
        $other = storefrontProfitPlace($website, 1, '2600.00');
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitDeliver($other, CarbonImmutable::parse('2026-11-01 10:00:00'));
        DB::table('business_accounts')->where('id', $account->id)->update(['partner_number' => 'BNJ-P-1126-004321']);

        $find = fn (string $search) => $this->actingAs($this->staff)->get(route('admin.storefront-profits.index', ['search' => $search]));

        $find(strtolower(str_replace('-', '', $order->reference)))->assertInertia(fn (Assert $page) => $page
            ->has('profits.data', 1)
            ->where('profits.data.0.order.reference', $order->reference));
        $find('004321')->assertInertia(fn (Assert $page) => $page->has('profits.data', 2));
    });

    it('credits a Non-Conditional Partner paid through Banij\'s gateway', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00', 'online');
        storefrontProfitPay($order);

        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        // Paid online: no 1% cash-on-delivery charge (D40) but the 3% gateway fee on ৳5,200,
        // which the Partner carries by default (D54); nothing credited before delivery + 24 h.
        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Holding)
            ->and(storefrontProfitOf($order)->breakdown['cod_charge'] ?? null)->toBe('0.00')
            ->and(storefrontProfitOf($order)->breakdown['gateway_fee'] ?? null)->toBe('156.00')
            ->and(storefrontProfitOf($order)->breakdown['payment_method'] ?? null)->toBe('online');

        storefrontProfitSweep($delivered->addHours(24));

        expect(storefrontProfitCredited($account))->toBe('2044.00');

        // The settlement job running again credits nothing twice.
        storefrontProfitSweep($delivered->addHours(25));
        expect(storefrontProfitCredited($account))->toBe('2044.00');
    });

    it('credits a Conditional Partner selling their own stock on cash on delivery: no purchase cost charged again, only the service charges', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '2200.00');
        storefrontProfitPurchase($account, $this->product, 3, '1500.00');
        $order = storefrontProfitPlace($website, 2, '2200.00');

        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);

        // The two units cost ৳3,000 first in, first out — paid when they were
        // bought, so recorded on the line and reported, never charged again:
        // ৳4,400 less the 1% COD charge (৳44) is ৳4,356.
        $line = PartnerStorefrontProfitLine::query()->where('order_item_id', $order->items->first()->id)->firstOrFail();
        expect($line->cost_basis)->toBe(PartnerStorefrontProfitLine::BASIS_FIFO_LOTS)
            ->and($line->cost_amount->toDecimal())->toBe('3000.00')
            ->and(storefrontProfitOf($order)->breakdown['prepaid_cost'])->toBe('3000.00')
            ->and(storefrontProfitOf($order)->breakdown['calculated_wholesale_price_total'])->toBe('0.00')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('4356.00');

        storefrontProfitSweep($delivered->addHours(24));

        expect(storefrontProfitCredited($account))->toBe('4356.00');
    });

    it('credits a Conditional Partner selling their own stock paid through Banij\'s gateway', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '2200.00');
        storefrontProfitPurchase($account, $this->product, 2, '1500.00');
        $order = storefrontProfitPlace($website, 1, '2200.00', 'online');
        storefrontProfitPay($order);

        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitSweep($delivered->addHours(24));

        // ৳2,200 less the 3% gateway fee on the ৳2,200 the customer paid (৳66, D54);
        // the unit's ৳1,500 was paid when it was bought and is not charged again.
        expect(storefrontProfitOf($order)->breakdown['prepaid_cost'])->toBe('1500.00')
            ->and(storefrontProfitCredited($account))->toBe('2134.00');
    });

    it('takes the oldest purchase lots first and keeps each lot\'s exact cost', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '2200.00');
        storefrontProfitPurchase($account, $this->product, 1, '1000.00', paidAt: CarbonImmutable::parse('2026-10-01'));
        storefrontProfitPurchase($account, $this->product, 5, '1200.00', paidAt: CarbonImmutable::parse('2026-10-05'));

        $order = storefrontProfitPlace($website, 2, '2200.00');
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);

        // One unit at ৳1,000 and one at ৳1,200 — never an average, never the
        // newest first: ৳2,200 on the line and reported as already paid, while
        // the profit is ৳4,400 less the ৳44 COD charge, with no cost charged.
        $line = PartnerStorefrontProfitLine::query()->where('order_item_id', $order->items->first()->id)->firstOrFail();
        expect($line->cost_amount->toDecimal())->toBe('2200.00')
            ->and(storefrontProfitOf($order)->breakdown['prepaid_cost'])->toBe('2200.00')
            ->and(storefrontProfitOf($order)->cost_amount->toDecimal())->toBe('0.00')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('4356.00');
    });

    it('takes the discount off the selling side and leaves tax and delivery out', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '1500.00');
        storefrontProfitPurchase($account, $this->product, 1, '1000.00');
        $order = storefrontProfitPlace($website, 1, '1500.00', discount: '100.00');

        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);

        // ৳1,500 less the ৳100 discount is ৳1,400; the ৳1,000 lot was paid when
        // bought and is not charged again; less the 1% COD charge on ৳1,400 (৳14): ৳1,386.
        expect(storefrontProfitOf($order)->selling_amount->toDecimal())->toBe('1400.00')
            ->and(storefrontProfitOf($order)->breakdown['prepaid_cost'])->toBe('1000.00')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('1386.00');
    });

    it('takes a purchase discount off the acquisition cost', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '1500.00');
        storefrontProfitPurchase($account, $this->product, 2, '1000.00', discount: '200.00');
        $order = storefrontProfitPlace($website, 1, '1500.00');

        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);

        // The lot cost ৳1,800 for 2 units: ৳900 each, on the line and reported as
        // already paid. Not charged again: ৳1,500 less the ৳15 COD charge.
        $line = PartnerStorefrontProfitLine::query()->where('order_item_id', $order->items->first()->id)->firstOrFail();
        expect($line->cost_amount->toDecimal())->toBe('900.00')
            ->and(storefrontProfitOf($order)->breakdown['prepaid_cost'])->toBe('900.00')
            ->and(storefrontProfitOf($order)->cost_amount->toDecimal())->toBe('0.00')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('1485.00');
    });

    it('credits only the Partner who owns the Storefront', function () {
        [$seller, $website] = storefrontProfitPartner(AccountType::NonConditional);
        [$other] = storefrontProfitPartner(AccountType::NonConditional);

        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);
        storefrontProfitSweep($delivered->addHours(24));

        expect(storefrontProfitCredited($seller))->toBe('2148.00')
            ->and(storefrontProfitCredited($other))->toBe('0.00')
            ->and(storefrontProfitOf($order)->business_account_id)->toBe($seller->id);
    });
});

describe('the formula and its breakdown', function () {
    it('takes the delivery charge out of the final selling price once, and gives Banij it with no purchase cost on the Partner\'s own units', function (int $quantity, int $deliveryFee, string $delivery, string $customerTotal, string $prepaid, string $platformFee, string $banij, string $partner) {
        FeeRule::query()->where('fee_type', FeeType::WebsiteDelivery->value)->delete();
        websiteTestFee(FeeType::WebsiteDelivery, $deliveryFee);
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '1500.00');
        storefrontProfitPurchase($account, $this->product, $quantity, '1000.00');

        $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
        $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
        $subtotal = $money('1500.00')->multipliedBy($quantity);
        [$order] = app(PlaceWebsiteOrder::class)->handle($website, new WebsiteOrderSubmission(
            deliveryLocation: deliveryTestLocation(), reference: 'SF-DL-'.Str::upper(Str::random(6)), idempotencyKey: (string) Str::uuid(),
            customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
            shippingAddress: $address, billingAddress: $address,
            items: [['sku' => $this->product->sku, 'quantity' => $quantity]], claimedUnitPrices: [$money('1500.00')],
            claimedTotals: ['subtotal' => $subtotal, 'discount' => $money('0.00'), 'shipping' => $money($delivery), 'tax' => $money('0.00'), 'grand_total' => $money($customerTotal)],
            paymentMethod: 'cod',
        ));

        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);

        $profit = storefrontProfitOf($order);
        $breakdown = $profit->breakdown;
        $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);

        // The delivery charge is in the final selling price exactly once (it is
        // the customer's total, which counts it once) and comes out once.
        expect($breakdown['customer_total'])->toBe($customerTotal)
            ->and($breakdown['formula'])->toBe('final_selling_price - calculated_wholesale_price - delivery_charge - tax - banij_fees - platform_fee')
            ->and($breakdown['final_selling_price'])->toBe($customerTotal)
            ->and($profit->selling_amount->toDecimal())->toBe($customerTotal)
            ->and($breakdown['delivery_charge'])->toBe($delivery)
            ->and($breakdown['tax_not_owned'])->toBe('0.00')
            // The Partner's own units were paid for when bought: reported, never charged again.
            ->and($breakdown['calculated_wholesale_price_total'])->toBe('0.00')
            ->and($breakdown['prepaid_cost'])->toBe($prepaid)
            ->and($breakdown['banij_receivable'])->toBe($banij)
            ->and($breakdown['partner_profit'])->toBe($partner)
            ->and($profit->profit_amount->toDecimal())->toBe($partner)
            // The Platform fee: 1% of the products, never of the delivery charge (D140).
            ->and($breakdown['payment_method'])->toBe('cod')
            ->and($breakdown['customer_collection'])->toBe($customerTotal)
            ->and($breakdown['platform_fee'])->toBe($platformFee)
            ->and($breakdown['cod_charge'])->toBe('0.00')
            ->and($money($partner)->plus($money($banij))->plus($money($breakdown['tax_not_owned']))->toDecimal())->toBe($customerTotal);
    })->with([
        // Partner: final less delivery less the 1% Platform fee; Banij: delivery plus
        // the fee. The ৳1,000 lot cost is reported as already paid.
        '৳1,600 final with ৳100 delivery, ৳1,000 own stock' => [1, 10000, '100.00', '1600.00', '1000.00', '15.00', '115.00', '1485.00'],
        'free delivery: ৳1,500 final, ৳1,000 own stock' => [1, 0, '0.00', '1500.00', '1000.00', '15.00', '15.00', '1485.00'],
        'two units, ৳3,100 final with ৳100 delivery' => [2, 10000, '100.00', '3100.00', '2000.00', '30.00', '130.00', '2970.00'],
    ]);

    it('keeps final selling = Partner profit + Banij receivable + tax, with delivery in it once', function (array $lineFigures, string $delivery, ?string $deliveryTax, string $deliveryTaxMode, string $final, string $tax, string $profit, string $banij, string $codFee = '0.00') {
        $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
        $order = (new Order)->forceFill([
            'currency_code' => 'BDT', 'delivery' => $money($delivery), 'cod_fee' => $money($codFee), 'payment_fee' => $money('0.00'),
            'delivery_tax' => $deliveryTax === null ? null : $money($deliveryTax), 'delivery_tax_mode' => $deliveryTaxMode,
        ]);
        $lines = array_map(fn (array $figures) => [
            'item' => (new OrderItem)->forceFill(['currency_code' => 'BDT', 'tax' => $money($figures['tax']), 'tax_included' => $money($figures['included'])]),
            'basis' => PartnerStorefrontProfitLine::BASIS_WHOLESALE_PRICE, 'quantity' => 1, 'returned' => 0,
            'selling' => $money($figures['goods']), 'cost' => $money($figures['cost']), 'profit' => null, 'unproven' => null,
        ], $lineFigures);

        $totals = app(StorefrontProfitCalculator::class)->totals($order, $lines);

        expect($totals['selling']->toDecimal())->toBe($final)
            ->and($totals['delivery']->toDecimal())->toBe($delivery)
            ->and($totals['tax']->toDecimal())->toBe($tax)
            ->and($totals['profit']?->toDecimal())->toBe($profit)
            ->and($totals['banij_receivable']?->toDecimal())->toBe($banij)
            // The invariant.
            ->and($totals['profit']?->plus($totals['banij_receivable'] ?? Money::zero(Currency::BDT))->plus($totals['tax'])->toDecimal())->toBe($final)
            // Delivery once in, once out.
            ->and($totals['selling']->minus($totals['goods'])->minus($totals['tax'])->minus($totals['fees'])->toDecimal())->toBe($delivery)
            ->and($totals['selling']->minus($totals['delivery'])->minus($totals['cost'] ?? Money::zero(Currency::BDT))->minus($totals['tax'])->minus($totals['fees'])->toDecimal())->toBe($profit)
            ->and($totals['fees']->toDecimal())->toBe($codFee);
    })->with([
        // ৳10 final, ৳1 delivery inside it, ৳5 base: Partner ৳4, Banij ৳6.
        'the owner\'s example' => [[['goods' => '9.00', 'tax' => '0.00', 'included' => '0.00', 'cost' => '5.00']], '1.00', null, 'exclusive', '10.00', '0.00', '4.00', '6.00'],
        // ৳10 final, ৳6 calculated wholesale, ৳1 delivery: Partner ৳3, Banij ৳7.
        'calculated wholesale ৳6' => [[['goods' => '9.00', 'tax' => '0.00', 'included' => '0.00', 'cost' => '6.00']], '1.00', null, 'exclusive', '10.00', '0.00', '3.00', '7.00'],
        'the owner\'s example, free delivery' => [[['goods' => '10.00', 'tax' => '0.00', 'included' => '0.00', 'cost' => '5.00']], '0.00', null, 'exclusive', '10.00', '0.00', '5.00', '5.00'],
        // Tax inside one line's price, tax added on another and on the delivery:
        // ৳1,150 + ৳400 + ৳100 + ৳60 + ৳15 = ৳1,725, the customer's total.
        'product and delivery tax' => [[
            ['goods' => '1000.00', 'tax' => '0.00', 'included' => '150.00', 'cost' => '600.00'],
            ['goods' => '400.00', 'tax' => '60.00', 'included' => '0.00', 'cost' => '300.00'],
        ], '100.00', '15.00', 'exclusive', '1725.00', '225.00', '500.00', '1000.00'],
        // Tax already inside the delivery charge is not counted a second time.
        'tax inside the delivery charge' => [[['goods' => '1000.00', 'tax' => '0.00', 'included' => '0.00', 'cost' => '600.00']], '100.00', '13.04', 'inclusive', '1100.00', '0.00', '400.00', '700.00'],
        // A cash-on-delivery fee is Banij's: in the final price, out of the profit.
        'a cash-on-delivery fee' => [[['goods' => '1000.00', 'tax' => '0.00', 'included' => '0.00', 'cost' => '600.00']], '100.00', null, 'exclusive', '1120.00', '0.00', '400.00', '720.00', '20.00'],
    ]);

    it('freezes the calculated wholesale price at placement, and settles on the price of the day it is paid', function (string $method, ?string $markup, string $fixed, int $quantity, string $frozen, string $settled, string $profit) {
        $resolved = app(ResolveWholesalePricing::class)->handle(
            WholesalePricingMethod::from($method),
            Money::fromDecimal('1000.00', Currency::BDT),
            $markup,
            Money::fromDecimal($fixed, Currency::BDT),
        );
        $this->product->forceFill([
            'base_cost' => Money::fromDecimal('1000.00', Currency::BDT),
            'wholesale_pricing_method' => $resolved['method'],
            'wholesale_markup_percentage' => $resolved['markup'],
            'wholesale_price' => $resolved['price'],
        ])->save();
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, $quantity, '2600.00');

        // The saved wholesale price changes after the order. The order keeps what
        // it was placed on; the profit, not yet paid, follows the calculated price
        // — which for a percentage price is still base cost + markup.
        $this->product->forceFill(['wholesale_price' => Money::fromDecimal('2500.00', Currency::BDT)])->save();
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);

        expect($order->items()->sole()->product_cost?->toDecimal())->toBe($frozen)
            ->and($order->items()->sole()->calculated_wholesale_unit_price?->multipliedBy($quantity)->toDecimal())->toBe($frozen)
            ->and(storefrontProfitOf($order)->cost_amount?->toDecimal())->toBe($settled)
            ->and(storefrontProfitOf($order)->profit_amount?->toDecimal())->toBe($profit);
    })->with([
        // Each profit less the 1% COD charge on what the customer paid (৳26 a unit).
        'fixed ৳1,500, raised to ৳2,500' => ['fixed', null, '1500.00', 1, '1500.00', '2500.00', '74.00'],
        'base ৳1,000 + 20%' => ['percentage', '20', '1500.00', 1, '1200.00', '1200.00', '1374.00'],
        'base ৳1,000 + 20%, two units' => ['percentage', '20', '1500.00', 2, '2400.00', '2400.00', '2748.00'],
    ]);

    it('follows a wholesale price raised or cut after the order until the profit is paid, then keeps the price it was paid on', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        $price = fn (string $unit) => $this->product->refresh()->forceFill(['wholesale_price' => Money::fromDecimal($unit, Currency::BDT)])->save();

        // ৳5,200 sold, less 2 × wholesale, less the ৳52 COD charge.
        expect(storefrontProfitOf($order)->profit_amount?->toDecimal())->toBe('2148.00');

        // Editing the product works the unpaid profit out again at once.
        $price('1600.00');
        expect(storefrontProfitOf($order)->profit_amount?->toDecimal())->toBe('1948.00')
            ->and(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Holding);

        $price('1400.00');
        expect(storefrontProfitOf($order)->profit_amount?->toDecimal())->toBe('2348.00');

        storefrontProfitSweep($delivered->addHours(24));
        $line = PartnerStorefrontProfitLine::query()->where('order_item_id', $order->items()->sole()->id)->firstOrFail();

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(storefrontProfitCredited($account))->toBe('2348.00')
            ->and($line->wholesale_unit_price?->toDecimal())->toBe('1400.00')
            // The order itself still shows what it was placed on.
            ->and($order->items()->sole()->calculated_wholesale_unit_price?->toDecimal())->toBe('1500.00');

        // Paid: a later change reaches nothing, however often it is looked at.
        $price('2000.00');
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        storefrontProfitSweep($delivered->addHours(30));

        expect(storefrontProfitOf($order)->profit_amount?->toDecimal())->toBe('2348.00')
            ->and(storefrontProfitCredited($account))->toBe('2348.00')
            ->and(PartnerStorefrontProfitReversal::query()->count())->toBe(0);
    });

    it('works the unpaid profit out again when the product\'s quantity tiers change', function () {
        [, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));

        app(SetPriceTiers::class)->handle(testPlatformStaff(PlatformRole::ProductManager), $this->product->refresh(), null, [['min_quantity' => 2, 'unit_price' => '1300.00']]);

        expect(storefrontProfitOf($order)->profit_amount?->toDecimal())->toBe('2548.00');
    });

    it('takes no delivery charge off an order whose every unit came back', function () {
        FeeRule::query()->where('fee_type', FeeType::WebsiteDelivery->value)->delete();
        websiteTestFee(FeeType::WebsiteDelivery, 10000);
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);

        $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
        $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
        [$order] = app(PlaceWebsiteOrder::class)->handle($website, new WebsiteOrderSubmission(
            deliveryLocation: deliveryTestLocation(), reference: 'SF-RT-'.Str::upper(Str::random(6)), idempotencyKey: (string) Str::uuid(),
            customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
            shippingAddress: $address, billingAddress: $address,
            items: [['sku' => $this->product->sku, 'quantity' => 1]], claimedUnitPrices: [$money('2600.00')],
            claimedTotals: ['subtotal' => $money('2600.00'), 'discount' => $money('0.00'), 'shipping' => $money('100.00'), 'tax' => $money('0.00'), 'grand_total' => $money('2700.00')],
            paymentMethod: 'cod',
        ));
        storefrontProfitReturn($order, 1, 'completed', received: 1);

        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(storefrontProfitOf($order)->breakdown['delivery_charge'])->toBe('0.00')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('0.00');
    });
});

describe('the 24-hour hold', function () {
    it('counts the 24 hours from delivery, which is when cash on delivery is collected', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        // Staff confirming the same cash later does not move the release.
        $this->travelTo($delivered->addHours(10));
        storefrontProfitConfirmCod($order);

        expect(storefrontProfitOf($order)->release_at->equalTo($delivered->addHours(24)))->toBeTrue();

        storefrontProfitSweep($delivered->addHours(24)->subSecond());
        expect(storefrontProfitCredited($account))->toBe('0.00');

        storefrontProfitSweep($delivered->addHours(24));
        expect(storefrontProfitCredited($account))->toBe('2148.00');
    });

    it('shows the profit as pending once the order is dispatched, before anything is credited', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        $profit = storefrontProfitOf($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::AwaitingFacts)
            ->and($profit->status_reason)->toBe('awaiting_delivery')
            ->and($profit->profit_amount->toDecimal())->toBe('2148.00')
            ->and(storefrontProfitCredited($account))->toBe('0.00');
    });

    it('takes a delivered cash-on-delivery order as collected in full at its delivery', function () {
        Notification::fake();
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '2200.00');
        storefrontProfitPurchase($account, $this->product, 1, '1500.00');
        $order = storefrontProfitPlace($website, 1, '2200.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        $profit = storefrontProfitOf($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::Holding)
            ->and($profit->collected_at->equalTo($delivered))->toBeTrue()
            ->and($profit->collected_amount->toDecimal())->toBe($order->total->toDecimal())
            ->and($profit->cod_confirmed_by)->toBeNull()
            ->and($profit->release_at->equalTo($delivered->addHours(24)))->toBeTrue();

        // The Partner hears at delivery: the amount and when it is credited —
        // ৳2,200 less the ৳22 COD charge; their own unit is not charged again.
        Notification::assertSentTo($account->owner, StorefrontProfitUpdated::class, fn (StorefrontProfitUpdated $notification) => $notification->event === StorefrontProfitUpdated::PENDING
            && $notification->amount['amount'] === '2178.00'
            && $notification->releaseAt === $delivered->addHours(24)->toIso8601String());
    });

    it('tells the Partner in the bell that the order was delivered and what profit is under review', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        // Delivery itself sends it, with the profit actually under review.
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));

        $rows = collect(app(RecentNotifications::class)->forUser($account->owner->refresh()))
            ->where('title', __('notification.events')['orders.storefront_profit_pending']['title']);
        $row = $rows->first();

        expect($rows)->toHaveCount(1)
            ->and($row)->not->toBeNull()
            ->and($row->description)->toContain('delivered')
            ->and($row->description)->toContain('৳2,148.00')
            ->and($row->description)->toContain('24 hours')
            ->and($row->description)->toContain($order->reference)
            ->and($row->href)->toBe(route('store-orders.show', $order->public_id));
    });

    it('lets staff record a short collection on a delivered cash-on-delivery order until it is credited', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        app(SettleStorefrontProfit::class)->confirmCodCollection($this->staff, $order->refresh(), Money::fromDecimal('5000.00', Currency::BDT));
        storefrontProfitSweep($delivered->addDays(2));

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::ReviewRequired)
            ->and(storefrontProfitOf($order)->status_reason)->toBe('collection_mismatch')
            ->and(storefrontProfitCredited($account))->toBe('0.00');
    });

    it('refuses to change the collection once the profit is credited', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitSweep($delivered->addHours(24));

        expect(fn () => app(SettleStorefrontProfit::class)->confirmCodCollection($this->staff, $order->refresh(), Money::fromDecimal('5000.00', Currency::BDT)))
            ->toThrow(InvalidArgumentException::class, __('storefront_profit.refused.already_collected'));

        expect(storefrontProfitCredited($account))->toBe('2148.00');
    });

    it('credits nothing before 24 hours have passed since Delivered', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);

        storefrontProfitSweep($delivered->addHours(24)->subSecond());

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Holding)
            ->and(storefrontProfitCredited($account))->toBe('0.00');
    });

    it('credits nothing on an order paid online that is never delivered, however long ago it was paid', function (array $path) {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00', 'online');
        $paid = CarbonImmutable::parse('2026-11-01 10:00:00');
        $this->travelTo($paid);
        storefrontProfitPay($order);

        foreach ($path as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        // A week on, the payment is long verified, but the Partner has earned nothing.
        storefrontProfitSweep($paid->addDays(7));

        $profit = storefrontProfitOf($order);
        expect($profit->collected_at)->not->toBeNull()
            ->and($profit->delivered_at)->toBeNull()
            ->and($profit->release_at)->toBeNull()
            ->and($profit->status)->not->toBe(StorefrontProfitStatus::Released)
            ->and(storefrontProfitCredited($account))->toBe('0.00');
    })->with([
        'still in transit' => [[OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit]],
        'delivery failed' => [[OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::FailedDelivery]],
        'returned to sender' => [[OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::FailedDelivery, OrderDeliveryStatus::ReturnRequested, OrderDeliveryStatus::Returned]],
        'cancelled before shipping' => [[OrderDeliveryStatus::Cancelled]],
    ]);

    it('credits a delivered cash-on-delivery order without waiting for staff to confirm the cash', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        storefrontProfitSweep($delivered->addHours(24));

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(storefrontProfitCredited($account))->toBe('2148.00');
    });

    it('catches up a profit still waiting for a delivery whose update was lost, and credits it 24 hours after delivery', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00', 'online');
        storefrontProfitPay($order);
        expect(storefrontProfitOf($order)->status_reason)->toBe('awaiting_delivery');

        // Delivered, but the profit's own update after it never ran.
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        $this->travelTo($delivered);
        $order = $order->refresh();
        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
            $order->moveDeliveryTo($step, new StatusChange(reason: 'test', at: $delivered), OrderStatusChangeSource::Staff);
        }
        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::AwaitingFacts);

        storefrontProfitSweep($delivered->addMinute());
        $profit = storefrontProfitOf($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::Holding)
            ->and($profit->release_at->equalTo($delivered->addHours(24)))->toBeTrue();

        storefrontProfitSweep($delivered->addHours(24));
        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(storefrontProfitCredited($account))->not->toBe('0.00');
    });

    it('credits once, under the order\'s own key, however often the sweep runs', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);

        storefrontProfitSweep($delivered->addHours(24));
        storefrontProfitSweep($delivered->addHours(25));
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        app(SettleStorefrontProfit::class)->release(storefrontProfitOf($order)->id, $delivered->addHours(26));

        expect(WalletTransaction::query()->where('idempotency_key', 'partner-storefront-profit:'.$order->public_id)->count())->toBe(1)
            ->and(storefrontProfitCredited($account))->toBe('2148.00');

        $entry = LedgerEntry::query()->where('wallet_transaction_id', storefrontProfitOf($order)->wallet_transaction_id)->firstOrFail();
        expect($entry->balance_type)->toBe(BalanceType::Withdrawable)
            ->and($entry->type)->toBe(LedgerTransactionType::SalesCredit);
    });
});

/** The payment state the order lists read, worked out by the database. */
function storefrontProfitListedPayment(Order $order): ?string
{
    return DB::table('orders as o')
        ->leftJoin('payments as p', 'p.id', '=', 'o.payment_id')
        ->where('o.id', $order->id)
        ->selectRaw(OrderPaymentState::sqlWithProfit('o', 'p').' as state')
        ->value('state');
}

describe('what the order\'s payment shows', function () {
    it('reads awaiting payment from delivery until the profit is credited 24 hours later, then paid', function () {
        [, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        $order = $order->refresh();
        expect(OrderPaymentState::withProfit($order))->toBe(OrderPaymentState::Awaiting)
            ->and(storefrontProfitListedPayment($order))->toBe('awaiting')
            // The customer paid the courier: their invoice and storefront page say so.
            ->and(OrderPaymentState::forOrder($order))->toBe(OrderPaymentState::Paid);

        $this->actingAs($this->staff)
            ->get(route('admin.orders.index', ['payment' => 'awaiting']))
            ->assertInertia(fn (Assert $page) => $page->where('orders.data', fn ($rows) => collect($rows)->contains(fn ($row) => $row['reference'] === $order->reference && $row['payment'] === 'awaiting')));
        $this->actingAs($this->staff)
            ->get(route('admin.orders.index', ['payment' => 'paid']))
            ->assertInertia(fn (Assert $page) => $page->where('orders.data', fn ($rows) => ! collect($rows)->contains('reference', $order->reference)));

        storefrontProfitSweep($delivered->addHours(24)->subSecond());
        expect(OrderPaymentState::withProfit($order->refresh()))->toBe(OrderPaymentState::Awaiting);

        storefrontProfitSweep($delivered->addHours(24));

        $order = $order->refresh();
        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(OrderPaymentState::withProfit($order))->toBe(OrderPaymentState::Paid)
            ->and(storefrontProfitListedPayment($order))->toBe('paid');

        $this->actingAs($this->staff)
            ->get(route('admin.orders.index', ['payment' => 'paid']))
            ->assertInertia(fn (Assert $page) => $page->where('orders.data', fn ($rows) => collect($rows)->contains(fn ($row) => $row['reference'] === $order->reference && $row['payment'] === 'paid')));
    });

    it('reads an order paid online as paid the moment its payment is verified, while its profit still waits for delivery and the hold', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00', 'online');

        // Not yet paid: it waits for the customer's payment.
        expect(OrderPaymentState::withProfit($order->refresh()))->toBe(OrderPaymentState::Awaiting);

        storefrontProfitPay($order);

        // Verified: paid, on every screen, from now on.
        $order = $order->refresh();
        expect(OrderPaymentState::withProfit($order))->toBe(OrderPaymentState::Paid)
            ->and(storefrontProfitListedPayment($order))->toBe('paid')
            ->and(OrderPaymentState::forOrder($order))->toBe(OrderPaymentState::Paid);

        // The Partner's profit is not paid with it: it is credited 24 hours after delivery.
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitSweep($delivered->addHours(24)->subSecond());

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Holding)
            ->and(storefrontProfitCredited($account))->toBe('0.00')
            ->and(OrderPaymentState::withProfit($order->refresh()))->toBe(OrderPaymentState::Paid);

        storefrontProfitSweep($delivered->addHours(24));

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(OrderPaymentState::withProfit($order->refresh()))->toBe(OrderPaymentState::Paid);
    });

    it('reads paid on the Partner\'s own gateway, where Banij pays out nothing', function () {
        [, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00', 'online');
        storefrontProfitPay($order, GatewayOwnership::Partner);
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));

        expect(OrderPaymentState::withProfit($order->refresh()))->toBe(OrderPaymentState::Paid)
            ->and(storefrontProfitListedPayment($order))->toBe('paid');
    });

    it('reads the same in the database as on the page, for every state of the profit', function () {
        [, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        $profit = storefrontProfitOf($order);

        foreach (StorefrontProfitStatus::cases() as $status) {
            DB::table('partner_storefront_profits')->where('id', $profit->id)->update(['status' => $status->value]);
            $fresh = $order->refresh();

            expect(storefrontProfitListedPayment($fresh))->toBe(OrderPaymentState::withProfit($fresh)?->value, $status->value)
                ->and(OrderPaymentState::withProfit($fresh))->toBe($status->owesPartner() ? OrderPaymentState::Awaiting : OrderPaymentState::Paid);
        }
    });
});

describe('the Partner\'s own gateway', function () {
    it('reports the profit and never credits it', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00', 'online');
        storefrontProfitPay($order, GatewayOwnership::Partner);

        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitSweep($delivered->addDays(3));

        $profit = storefrontProfitOf($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::ReportedOnly)
            ->and($profit->profit_amount->toDecimal())->toBe('2200.00')
            ->and($profit->wallet_transaction_id)->toBeNull()
            ->and(storefrontProfitCredited($account))->toBe('0.00');
    });
});

describe('what blocks it, and what takes it back', function () {
    it('holds a profit while a return is open, and recalculates on a partial return before release', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '2200.00');
        storefrontProfitPurchase($account, $this->product, 2, '1500.00');
        $order = storefrontProfitPlace($website, 2, '2200.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);

        $return = storefrontProfitReturn($order, 1, 'requested');
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Blocked)
            ->and(storefrontProfitOf($order)->status_reason)->toBe('return_open');

        storefrontProfitSweep($delivered->addHours(30));
        expect(storefrontProfitCredited($account))->toBe('0.00');

        DB::table('order_returns')->where('id', $return)->update(['status' => 'completed', 'received_at' => now()]);
        DB::table('order_return_items')->where('order_return_id', $return)->update(['received_quantity' => 1]);
        storefrontProfitSweep($delivered->addHours(31));

        // One unit kept: ৳2,200 less the 1% COD charge on ৳2,200 (৳22); its ৳1,500
        // was paid when it was bought, so it is reported, not charged again.
        expect(storefrontProfitOf($order)->breakdown['prepaid_cost'])->toBe('1500.00')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('2178.00')
            ->and(storefrontProfitCredited($account))->toBe('2178.00');
    });

    it('takes back the returned units\' profit after release by a compensating debit', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);
        storefrontProfitSweep($delivered->addHours(24));
        expect(storefrontProfitCredited($account))->toBe('2148.00');

        storefrontProfitReturn($order, 1, 'completed', received: 1);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        // One unit kept: ৳2,600 less ৳1,500 less its ৳26 COD charge is ৳1,074; the
        // rest of the ৳2,148 credited comes back.
        $reversal = PartnerStorefrontProfitReversal::query()->sole();
        expect($reversal->status)->toBe(PartnerStorefrontProfitReversal::STATUS_POSTED)
            ->and($reversal->amount->toDecimal())->toBe('1074.00')
            ->and(storefrontProfitCredited($account))->toBe('1074.00')
            ->and(storefrontProfitOf($order)->reversed_amount->toDecimal())->toBe('1074.00');
    });

    it('never takes the Wallet negative: an uncovered reversal is owed and taken when it can be', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);
        storefrontProfitSweep($delivered->addHours(24));

        // The Partner spends the profit (৳2,200 less the ৳52 COD charge).
        $wallet = app(OpenWallet::class)->handle($account, Currency::BDT);
        app(WalletService::class)->debit($wallet, LedgerTransactionType::ReturnAdjustment, Money::fromDecimal('2148.00', Currency::BDT), new PostingContext(source: 'test', description: 'spent', idempotencyKey: 'spent-'.Str::random(6), reason: 'Spent elsewhere.'), BalanceType::Withdrawable);

        storefrontProfitReturn($order, 2, 'completed', received: 2);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        $reversal = PartnerStorefrontProfitReversal::query()->sole();
        expect($reversal->status)->toBe(PartnerStorefrontProfitReversal::STATUS_OWED)
            ->and($wallet->refresh()->total->isNegative())->toBeFalse();

        app(WalletService::class)->credit($wallet, LedgerTransactionType::SalesCredit, Money::fromDecimal('5000.00', Currency::BDT), new PostingContext(source: 'test', description: 'later sale', idempotencyKey: 'later-'.Str::random(6)), BalanceType::Withdrawable);
        storefrontProfitSweep($delivered->addDays(3));

        expect($reversal->refresh()->status)->toBe(PartnerStorefrontProfitReversal::STATUS_POSTED)
            ->and(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Reversed);
    });

    it('earns nothing on a cancelled order', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);

        DB::table('orders')->where('id', $order->id)->update(['cancelled_at' => now()]);
        storefrontProfitSweep(CarbonImmutable::parse('2026-11-03 10:00:00'));
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Cancelled)
            ->and(storefrontProfitCredited($account))->toBe('0.00');
    });

    it('charges a profit below zero to the Partner as owed, with no person deciding (D86)', function () {
        // Banij's central stock, whose wholesale price is still charged (only a
        // Partner's own units are not): sold at ৳2,600, then the wholesale price
        // is raised to ৳2,700 before the profit is paid, and the profit follows
        // it — ৳2,600 − ৳2,700 − the ৳26 COD charge.
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 1, '2600.00');
        $this->product->refresh()->forceFill(['wholesale_price' => Money::fromDecimal('2700.00', Currency::BDT)])->save();
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);
        storefrontProfitSweep($delivered->addDays(2));

        expect(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('-126.00')
            ->and(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::NoProfit)
            ->and(storefrontProfitOf($order)->status_reason)->toBe('wholesale_shortfall')
            ->and(PartnerPayable::query()->where('order_id', $order->id)->sole()->original_amount->toDecimal())->toBe('126.00')
            ->and(WalletTransaction::query()->where('idempotency_key', 'like', 'partner-storefront-profit%')->count())->toBe(0);
    });

    it('writes no Wallet entry for a profit of exactly zero', function () {
        // Sold at ৳2,600 on cash on delivery from Banij's central stock, whose
        // wholesale price is charged and is raised to ৳2,574 before the profit is
        // paid: with the ৳26 COD charge, exactly nothing is left.
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 1, '2600.00');
        $this->product->refresh()->forceFill(['wholesale_price' => Money::fromDecimal('2574.00', Currency::BDT)])->save();
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);
        storefrontProfitSweep($delivered->addDays(2));

        expect(storefrontProfitOf($order)->cost_amount->toDecimal())->toBe('2574.00')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('0.00')
            ->and(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::NoProfit)
            ->and(WalletTransaction::query()->where('idempotency_key', 'like', 'partner-storefront-profit%')->count())->toBe(0);
    });

});

/*
 * Found 2026-12-27: staff took a cancellation back, the order was delivered and paid for,
 * and its Partner was never paid, because the profit stayed cancelled for good.
 */
describe('an order whose cancellation is taken back', function () {
    it('earns again: its profit is open, and is credited 24 hours after delivery like any other', function (AccountType $type, string $profit) {
        [$account, $website] = storefrontProfitPartner($type);
        $type === AccountType::Conditional && storefrontProfitPurchase($account, $this->product, 2, '1500.00');
        $order = storefrontProfitPlace($website, 2, '2600.00');
        app(CancelStoreOrder::class)->handle($order, $this->staff, 'The customer changed their mind.');
        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Cancelled);

        $this->actingAs($this->staff)
            ->post(route('admin.orders.reinstate', $order->public_id), ['reason' => 'They want it after all.'])
            ->assertSessionHasNoErrors();

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::AwaitingFacts)
            ->and(storefrontProfitOf($order)->status_reason)->toBe('awaiting_delivery')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe($profit);

        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitSweep($delivered->addHours(24)->subMinute());
        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Holding)
            ->and(storefrontProfitCredited($account))->toBe('0.00');

        storefrontProfitSweep($delivered->addHours(24));
        storefrontProfitSweep($delivered->addDays(2));

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(storefrontProfitCredited($account))->toBe($profit);
    })->with([
        // Two at ৳2,600 less two at ৳1,500 wholesale and the ৳52 COD charge.
        'Banij\'s stock' => [AccountType::NonConditional, '2148.00'],
        // The Partner's own were paid for when they were bought.
        'the Partner\'s own stock' => [AccountType::Conditional, '5148.00'],
    ]);

    it('still knows what the Partner\'s own units cost them', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional);
        storefrontProfitPurchase($account, $this->product, 1, '1500.00', paidAt: CarbonImmutable::parse('2026-10-01'));
        storefrontProfitPurchase($account, $this->product, 2, '1600.00', paidAt: CarbonImmutable::parse('2026-10-02'));
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitTakenBack($order);
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));

        // First in, first out: one bought at ৳1,500 and one at ৳1,600.
        expect(storefrontProfitOf($order)->breakdown['prepaid_cost'])->toBe('3100.00');
    });

    it('earns again when the customer then pays online, and is only reported on the Partner\'s own gateway', function (GatewayOwnership $gateway, StorefrontProfitStatus $status, string $credited) {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 1, '2600.00', method: 'online');
        storefrontProfitTakenBack($order);

        storefrontProfitPay($order->refresh(), $gateway);
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitSweep($delivered->addHours(24));

        expect(storefrontProfitOf($order)->status)->toBe($status)
            ->and(storefrontProfitCredited($account))->toBe($credited);
    })->with([
        // ৳2,600 less ৳1,500 wholesale and the 3% gateway fee (৳78, D54).
        'Banij\'s gateway' => [GatewayOwnership::Platform, StorefrontProfitStatus::Released, '1022.00'],
        'the Partner\'s own' => [GatewayOwnership::Partner, StorefrontProfitStatus::ReportedOnly, '0.00'],
    ]);

    it('earns nothing when it is cancelled again, until that is taken back too', function () {
        [, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 1, '2600.00');
        storefrontProfitTakenBack($order);

        app(CancelStoreOrder::class)->handle($order->refresh(), $this->staff, 'No, they do not.');
        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Cancelled);

        app(ReinstateCancelledOrder::class)->handle($order->refresh(), $this->staff, 'Yes, they do.');
        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::AwaitingFacts);
    });

    it('opens only a profit cancelled with an order that no longer is', function () {
        [, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $cancelled = storefrontProfitPlace($website, 1, '2600.00');
        app(CancelStoreOrder::class)->handle($cancelled, $this->staff, 'The customer changed their mind.');
        $refunded = storefrontProfitPlace($website, 1, '2600.00');
        storefrontProfitMissed($refunded, reason: 'refunded_undelivered');

        app(SettleStorefrontProfit::class)->reopen($cancelled);
        app(SettleStorefrontProfit::class)->reopen($refunded);

        expect(storefrontProfitOf($cancelled)->status)->toBe(StorefrontProfitStatus::Cancelled)
            ->and(storefrontProfitOf($refunded)->status)->toBe(StorefrontProfitStatus::Cancelled);
    });

    it('still refuses another collected amount while the order is cancelled', function () {
        [, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 1, '2600.00');
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        DB::table('orders')->where('id', $order->id)->update(['cancelled_at' => now()]);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(fn () => app(SettleStorefrontProfit::class)->confirmCodCollection($this->staff, $order, Money::fromDecimal('100.00', Currency::BDT)))
            ->toThrow(InvalidArgumentException::class, __('storefront_profit.refused.already_collected'));
    });
});

describe('php artisan storefront-profit:taken-back', function () {
    it('lists the orders missed before that was put right, and pays each once when told to', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        $due = storefrontProfitPlace($website, 2, '2600.00');
        $onItsWay = storefrontProfitPlace($website, 1, '2600.00');
        $refunded = storefrontProfitPlace($website, 1, '2600.00');
        $cancelled = storefrontProfitPlace($website, 1, '2600.00');
        storefrontProfitMissed($due);
        storefrontProfitMissed($onItsWay);
        storefrontProfitMissed($refunded, reason: 'refunded_undelivered');
        app(CancelStoreOrder::class)->handle($cancelled, $this->staff, 'The customer changed their mind.');
        storefrontProfitDeliver($due, $delivered);
        storefrontProfitSweep($delivered->addDays(3));
        Notification::fake();
        $audited = AuditLog::query()->count();
        $statuses = fn () => array_map(fn (Order $order) => storefrontProfitOf($order)->status->value, [$due, $onItsWay, $refunded, $cancelled]);

        expect(Artisan::call('storefront-profit:taken-back'))->toBe(0);
        $output = Artisan::output();
        $row = fn (Order $order) => collect(explode("\n", $output))->first(fn (string $line) => str_contains($line, $order->reference));

        expect($row($due))->toContain('2026-11-01')->toContain('paid 2148.00')
            ->and($row($onItsWay))->toContain('not yet')->toContain('is paid once it is delivered')
            ->and($row($refunded))->toBeNull()
            ->and($row($cancelled))->toBeNull()
            ->and($output)->toContain('1 of 2 would be paid, 2148.00 in all. Nothing was changed')
            ->and($statuses())->toBe(['cancelled', 'cancelled', 'cancelled', 'cancelled'])
            ->and(storefrontProfitCredited($account))->toBe('0.00')
            ->and(AuditLog::query()->count())->toBe($audited);
        Notification::assertNothingSent();

        $this->artisan('storefront-profit:taken-back --apply')->expectsOutputToContain('Paid 1 of 2, 2148.00 in all.')->assertSuccessful();

        expect($statuses())->toBe(['released', 'awaiting_facts', 'cancelled', 'cancelled'])
            ->and(storefrontProfitCredited($account))->toBe('2148.00');

        $this->artisan('storefront-profit:taken-back --apply')->expectsOutputToContain('No storefront order was taken back')->assertSuccessful();
        storefrontProfitDeliver($onItsWay, $delivered->addDays(4));
        storefrontProfitSweep($delivered->addDays(5));

        // And the other as any order: ৳2,600 less ৳1,500 and the ৳26 COD charge.
        expect(storefrontProfitCredited($account))->toBe('3222.00');
    });

    it('leaves one staff may have settled by hand to them', function (string $wholesale, Closure $byHand, string $amount, string $sort) {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        storefrontProfitWholesale($wholesale);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitMissed($order);
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        $this->travelTo($delivered->addDays(3));
        $wallet = app(OpenWallet::class)->handle($account, Currency::BDT);
        $entry = $byHand($wallet, $this->staff);

        $this->artisan('storefront-profit:taken-back --apply')
            ->expectsOutputToContain("waits for staff: {$entry->reference} of {$amount}, made by hand, may already settle it")
            ->expectsOutputToContain('Paid 0 of 1, 0.00 in all.')
            ->assertSuccessful();
        storefrontProfitSweep($delivered->addDays(4));

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::ReviewRequired)
            ->and(storefrontProfitOf($order)->status_reason)->toBe('possible_duplicate')
            ->and(storefrontProfitCredited($account))->toBe('0.00')
            ->and(PartnerPayable::query()->where('kind', PartnerPayable::WHOLESALE_SHORTFALL)->count())->toBe(0);

        // Theirs to say: it was for something else.
        app(SettleStorefrontProfit::class)->clearReviewHold($this->staff, storefrontProfitOf($order), 'That was for the damaged sample.');
        storefrontProfitSweep($delivered->addDays(5));

        expect(storefrontProfitCredited($account))->toBe($sort === 'profit' ? '2148.00' : '0.00')
            ->and(PartnerPayable::query()->where('kind', PartnerPayable::WHOLESALE_SHORTFALL)->count())->toBe($sort === 'profit' ? 0 : 1);
    })->with([
        // Whatever they wrote and however much it was: one payment for several orders, at another day's price.
        'a profit they paid' => ['1500.00', fn (Wallet $wallet, User $staff) => app(CorrectLedgerEntry::class)->adjust($wallet, $staff, Money::fromDecimal('5000.00', Currency::BDT), LedgerDirection::Credit, 'Two sales the system missed.', balanceType: BalanceType::Withdrawable), '5000.00', 'profit'],
        'a loss they took' => ['2700.00', function (Wallet $wallet, User $staff) {
            app(WalletService::class)->credit($wallet, LedgerTransactionType::TopUpCredit, Money::fromDecimal('1000.00', Currency::BDT), new PostingContext(source: 'test', description: 'Funding', idempotencyKey: 'taken-back-funding'));

            return app(CorrectLedgerEntry::class)->adjust($wallet->refresh(), $staff, Money::fromDecimal('200.00', Currency::BDT), LedgerDirection::Debit, 'Sold below cost.');
        }, '200.00', 'loss'],
        'a loss they added as a due' => ['2700.00', fn (Wallet $wallet, User $staff) => app(PartnerPayables::class)->raiseManual($wallet->businessAccount, Money::fromDecimal('252.00', Currency::BDT), 'Sold below cost.', null, $staff, 'taken-back-due'), '252.00', 'loss'],
    ]);

    it('pays one beside money that cannot have been for it', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $wallet = app(OpenWallet::class)->handle($account, Currency::BDT);
        $byHand = fn (LedgerDirection $direction, string $amount) => app(CorrectLedgerEntry::class)->adjust($wallet->refresh(), $this->staff, Money::fromDecimal($amount, Currency::BDT), $direction, 'Something else.', balanceType: BalanceType::Withdrawable);
        // Given before it was placed.
        $before = $byHand(LedgerDirection::Credit, '500.00');
        $this->travel(1)->minutes();
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitMissed($order);
        $delivered = CarbonImmutable::now()->addDay();
        storefrontProfitDeliver($order, $delivered);
        $this->travelTo($delivered->addDays(3));
        // Taken from them, and one that only undoes another.
        $byHand(LedgerDirection::Debit, '100.00');
        app(CorrectLedgerEntry::class)->reverseTransaction(WalletTransaction::query()->where('direction', LedgerDirection::Debit->value)->sole(), $this->staff, 'Taken by mistake.');

        $this->artisan('storefront-profit:taken-back --apply')->expectsOutputToContain('Paid 1 of 1, 2148.00 in all.')->assertSuccessful();

        expect($before->amount->toDecimal())->toBe('500.00')
            ->and(storefrontProfitCredited($account))->toBe('2148.00');
    });

    it('pays at the prices in force, as any profit not paid yet, and shows what it was when it was cancelled', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitMissed($order);
        storefrontProfitWholesale('1400.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        $this->travelTo($delivered->addDays(3));

        Artisan::call('storefront-profit:taken-back', ['--apply' => true]);
        $row = collect(explode("\n", Artisan::output()))->first(fn (string $line) => str_contains($line, $order->reference));

        // ৳5,200 less the ৳52 COD charge and two at ৳1,500, now two at ৳1,400.
        expect(array_values(array_filter(array_map(trim(...), explode('|', $row)))))->toBe([
            $order->reference, $account->name, '2026-11-01', '2148.00', '2348.00', 'paid 2348.00',
        ])->and(storefrontProfitCredited($account))->toBe('2348.00');
    });

    it('goes on past one that fails, which it leaves as it was and pays another time', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        [$fails, $goes] = [storefrontProfitPlace($website, 2, '2600.00'), storefrontProfitPlace($website, 1, '2600.00')];
        storefrontProfitMissed($fails);
        storefrontProfitMissed($goes);
        storefrontProfitDeliver($fails, $delivered);
        storefrontProfitDeliver($goes, $delivered);
        $this->travelTo($delivered->addDays(3));
        $broken = true;
        PartnerStorefrontProfit::updating(function (PartnerStorefrontProfit $profit) use ($fails, &$broken) {
            if ($broken && $profit->order_id === $fails->id) {
                throw new RuntimeException('its row could not be written');
            }
        });

        $this->artisan('storefront-profit:taken-back --apply')
            ->expectsOutputToContain('failed, and left as it was: its row could not be written')
            // ৳2,600 less ৳1,500 and the ৳26 COD charge.
            ->expectsOutputToContain('Paid 1 of 2, 1074.00 in all.')
            ->expectsOutputToContain('1 failed and stayed as before.')
            ->assertFailed();

        expect(storefrontProfitOf($fails)->status)->toBe(StorefrontProfitStatus::Cancelled)
            ->and(storefrontProfitOf($goes)->status)->toBe(StorefrontProfitStatus::Released);

        $broken = false;
        $this->artisan('storefront-profit:taken-back --apply')->expectsOutputToContain('Paid 1 of 1, 2148.00 in all.')->assertSuccessful();

        expect(storefrontProfitCredited($account))->toBe('3222.00');
    });

    it('leaves out one another run has opened since they were listed', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitMissed($order);
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        $this->travelTo($delivered->addDays(3));
        // The other run, between this one's list and its work.
        $first = true;
        PartnerStorefrontProfit::retrieved(function (PartnerStorefrontProfit $profit) use (&$first) {
            if ($first) {
                $first = false;
                Artisan::call('storefront-profit:taken-back', ['--apply' => true]);
            }
        });

        $this->artisan('storefront-profit:taken-back --apply')->expectsOutputToContain('No storefront order was taken back')->assertSuccessful();

        expect($first)->toBeFalse()
            ->and(storefrontProfitCredited($account))->toBe('2148.00');
    });

    it('charges one sold at a loss, but not a loss that a later price made', function (bool $raisedBefore, string $outcome, array $owed) {
        [, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 1, '2600.00');
        $raise = fn () => storefrontProfitWholesale('2700.00');
        $raisedBefore && $raise();
        storefrontProfitMissed($order);
        $raisedBefore || $raise();
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        $this->travelTo($delivered->addDays(3));

        $this->artisan('storefront-profit:taken-back')->expectsOutputToContain($outcome)->assertSuccessful();
        expect(PartnerPayable::query()->count())->toBe(0);

        $this->artisan('storefront-profit:taken-back --apply')->expectsOutputToContain($outcome)->assertSuccessful();
        // ৳2,600 less ৳2,700 wholesale and the ৳26 COD charge.
        expect(PartnerPayable::query()->get()->map(fn (PartnerPayable $payable) => $payable->original_amount->toDecimal())->all())->toBe($owed);
    })->with([
        'sold at a loss' => [true, 'the Partner owes 126.00', ['126.00']],
        'its price raised since' => [false, 'waits: The profit is below zero.', []],
    ]);
});

describe('failures and staff', function () {
    it('marks a technical failure failed, and only a failed credit can be retried', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);

        $settle = app(SettleStorefrontProfit::class);
        expect(fn () => $settle->retry($this->staff, storefrontProfitOf($order)))->toThrow(InvalidArgumentException::class);

        // The Wallet cannot be opened: a frozen account wallet refuses the credit.
        $this->mock(OpenWallet::class)->shouldReceive('handle')->andThrow(new RuntimeException('wallet store unavailable'));
        app()->forgetInstance(SettleStorefrontProfit::class);
        app(SettleStorefrontProfit::class)->release(storefrontProfitOf($order)->id, $delivered->addHours(24));

        $profit = storefrontProfitOf($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::Failed)
            ->and($profit->attempts)->toBe(1)
            ->and($profit->failure_message)->toContain('wallet store unavailable');

        app()->forgetInstance(OpenWallet::class);
        app()->forgetInstance(SettleStorefrontProfit::class);
        $this->travelTo($delivered->addHours(25));
        app(SettleStorefrontProfit::class)->retry($this->staff, $profit);

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(storefrontProfitCredited($account))->toBe('2148.00');
    });

    it('tells the Partner the pending amount and release time without any customer details', function () {
        Notification::fake();
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);

        Notification::assertSentTo($account->owner, StorefrontProfitUpdated::class, function (StorefrontProfitUpdated $notification) use ($account) {
            $payload = json_encode($notification->toArray($account->owner));

            return $notification->event === StorefrontProfitUpdated::PENDING
                && $notification->releaseAt !== null
                && ! str_contains((string) $payload, 'Ayesha')
                && ! str_contains((string) $payload, '+88017');
        });
    });
});

describe('the account type and the historical audit', function () {
    it('freezes the account type on a Storefront order when it is placed', function () {
        [, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 1, '2600.00');

        expect($order->account_type)->toBe(AccountType::NonConditional);
    });

    it('audits read-only: nothing is written and nothing credited', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);
        $before = storefrontProfitOf($order)->updated_at;

        DB::table('partner_storefront_profits')->where('order_id', $order->id)->update(['status' => 'awaiting_facts']);
        $rows = app(AuditStorefrontProfits::class)->handle(apply: false);

        expect($rows->firstWhere('order', $order->reference)['status'])->toBe('holding')
            ->and(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::AwaitingFacts)
            ->and(storefrontProfitCredited($account))->toBe('0.00');
    });

    it('never prices a historical sale with no order-time wholesale value at today\'s catalogue price, and charges the Partner\'s own unit nothing for it', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '2200.00');
        storefrontProfitPurchase($account, $this->product, 1, '1000.00', paidAt: CarbonImmutable::parse('2026-10-01'));
        storefrontProfitPurchase($account, $this->product, 1, '1200.00', paidAt: CarbonImmutable::parse('2026-10-02'));
        $order = storefrontProfitPlace($website, 1, '2200.00');

        // A sale from before cost lots existed: its hold took no lot.
        storefrontProfitForgetLots($order);

        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitConfirmCod($order);
        app(AuditStorefrontProfits::class)->handle(apply: true);
        storefrontProfitSweep($delivered->addDays(3));

        // Bought at ৳1,000 and at ৳1,200: no one order-time price, and today's
        // catalogue price is never used — the line's cost stays unproven and
        // nothing is reported as paid for it. The unit is the Partner's own, paid
        // for when bought, so no cost is charged (formula 4) and the unknown one
        // holds nothing up: ৳2,200 less the ৳22 COD charge.
        $line = PartnerStorefrontProfitLine::query()->where('order_item_id', $order->items->first()->id)->firstOrFail();

        expect($line->cost_amount)->toBeNull()
            ->and($line->unproven_reason)->toBe('missing_wholesale_snapshot')
            ->and(storefrontProfitOf($order)->breakdown['prepaid_cost'])->toBe('0.00')
            ->and(storefrontProfitOf($order)->cost_amount?->toDecimal())->toBe('0.00')
            ->and(storefrontProfitOf($order)->profit_amount?->toDecimal())->toBe('2178.00')
            ->and(storefrontProfitCredited($account))->toBe('2178.00');
    });
});

/**
 * A return of `$quantity` units of the order's first line, at `$status`.
 */
function storefrontProfitReturn(Order $order, int $quantity, string $status, int $received = 0): int
{
    $item = $order->items->first();

    $returnId = DB::table('order_returns')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'reference' => 'RT-'.Str::upper(Str::random(8)),
        'order_id' => $order->id,
        'business_account_id' => $order->business_account_id,
        'website_id' => $order->website_id,
        'source' => 'staff',
        'status' => $status,
        'reason' => 'Customer changed their mind',
        'requested_at' => now(),
        'received_at' => $status === 'requested' ? null : now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('order_return_items')->insert([
        'public_id' => (string) Str::ulid(),
        'order_return_id' => $returnId,
        'order_item_id' => $item->id,
        'quantity' => $quantity,
        'approved_quantity' => $quantity,
        'received_quantity' => $received,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $returnId;
}

/**
 * Make a sale look as if it was placed before cost lots existed: its hold took
 * nothing from a lot. Written past the append-only guard on purpose — only a
 * test may do this.
 */
function storefrontProfitForgetLots(Order $order): void
{
    $reservation = $order->items->first()->stock_reservation_id;
    $pdo = DB::connection()->getPdo();
    $pdo->exec('ALTER TABLE partner_stock_lot_movements DISABLE TRIGGER partner_stock_lot_movements_no_delete');
    DB::table('partner_stock_lot_movements')->where('stock_reservation_id', $reservation)->delete();
    $pdo->exec('ALTER TABLE partner_stock_lot_movements ENABLE TRIGGER partner_stock_lot_movements_no_delete');
}

/*
 * The 1% cash-on-delivery charge (owner's rule of 2026-12-03, formula 2), which
 * an order paid before the Platform fee (D140) keeps for good:
 * on a cash-on-delivery order the Partner bears 1% of the customer collection —
 * the product selling price plus the delivery charge; never on an online order.
 *
 *   ৳1,000 selling + ৳80 delivery = ৳1,080 paid by the customer
 *   − ৳80 delivery − ৳10.80 COD charge = ৳989.20 profit.
 *
 * The unit is the Partner's own, bought at ৳600: paid then, so it is reported
 * as the prepaid cost and never charged again (formula 4).
 */
describe('the 1% cash-on-delivery charge, on an order paid before the Platform fee', function () {
    beforeEach(fn () => platformFeeNotYet());

    /** ৳1,000 product, ৳80 delivery, the Partner's own unit bought at ৳600. */
    function codChargeOrder(string $method): array
    {
        FeeRule::query()->where('fee_type', FeeType::WebsiteDelivery->value)->delete();
        websiteTestFee(FeeType::WebsiteDelivery, 8000);
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '1000.00');
        storefrontProfitPurchase($account, test()->product, 1, '600.00');

        $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
        $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
        [$order] = app(PlaceWebsiteOrder::class)->handle($website, new WebsiteOrderSubmission(
            deliveryLocation: deliveryTestLocation(), reference: 'SF-CC-'.Str::upper(Str::random(6)), idempotencyKey: (string) Str::uuid(),
            customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
            shippingAddress: $address, billingAddress: $address,
            items: [['sku' => test()->product->sku, 'quantity' => 1]], claimedUnitPrices: [$money('1000.00')],
            claimedTotals: ['subtotal' => $money('1000.00'), 'discount' => $money('0.00'), 'shipping' => $money('80.00'), 'tax' => $money('0.00'), 'grand_total' => $money('1080.00')],
            paymentMethod: $method,
        ));

        return [$account, $order];
    }

    it('takes 1% of the selling price plus delivery off a cash-on-delivery profit, and credits it 24 hours after delivery', function () {
        [$account, $order] = codChargeOrder('cod');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        $profit = storefrontProfitOf($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::Holding)
            ->and($profit->formula_version)->toBe(StorefrontProfitCalculator::COD_FEE_FORMULA)
            ->and($profit->breakdown['formula_version'])->toBe(StorefrontProfitCalculator::COD_FEE_FORMULA)
            ->and($profit->breakdown['payment_method'])->toBe('cod')
            ->and($profit->breakdown['customer_collection'])->toBe('1080.00')
            ->and($profit->breakdown['cod_charge'])->toBe('10.80')
            ->and($profit->breakdown['delivery_charge'])->toBe('80.00')
            ->and($profit->breakdown['calculated_wholesale_price_total'])->toBe('0.00')
            ->and($profit->breakdown['prepaid_cost'])->toBe('600.00')
            // ৳80 delivery + ৳10.80 COD charge.
            ->and($profit->breakdown['banij_receivable'])->toBe('90.80')
            ->and($profit->profit_amount->toDecimal())->toBe('989.20')
            ->and($profit->release_at->equalTo($delivered->addHours(24)))->toBeTrue();

        // Not a minute early, and not into the withdrawable balance before then.
        storefrontProfitSweep($delivered->addHours(24)->subMinute());
        expect(storefrontProfitCredited($account))->toBe('0.00')
            ->and(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Holding);

        storefrontProfitSweep($delivered->addHours(24));
        storefrontProfitSweep($delivered->addHours(25));

        $profit = storefrontProfitOf($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and($profit->released_at)->not->toBeNull()
            ->and($profit->wallet_transaction_id)->not->toBeNull()
            ->and(storefrontProfitCredited($account))->toBe('989.20')
            ->and(WalletTransaction::query()->where('idempotency_key', 'partner-storefront-profit:'.$order->public_id)->count())->toBe(1);
    });

    it('takes no COD charge off an order paid online: the payment gateway fee instead (D54)', function () {
        [$account, $order] = codChargeOrder('online');
        storefrontProfitPay($order);
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        // The Partner covers it by default: 3% of the ৳1,080 the customer paid.
        // Banij: ৳80 delivery + ৳32.40; the Partner: ৳1,080 − ৳80 − ৳32.40.
        $profit = storefrontProfitOf($order);
        expect($profit->breakdown['payment_method'])->toBe('online')
            ->and($profit->breakdown['cod_charge'])->toBe('0.00')
            ->and($profit->breakdown['gateway_fee'])->toBe('32.40')
            ->and($profit->breakdown['gateway_fee_payer'])->toBe('partner')
            ->and($profit->breakdown['prepaid_cost'])->toBe('600.00')
            ->and($profit->breakdown['banij_receivable'])->toBe('112.40')
            ->and($profit->profit_amount->toDecimal())->toBe('967.60');

        storefrontProfitSweep($delivered->addHours(24));
        expect(storefrontProfitCredited($account))->toBe('967.60');
    });

    it('works out the charge on the calculator alone: 1% of selling plus delivery, nothing online', function () {
        [, $cod] = codChargeOrder('cod');
        $calculator = app(StorefrontProfitCalculator::class);
        $totals = $calculator->totals($cod, $calculator->lines($cod), 2);

        expect($totals['collection']->toDecimal())->toBe('1080.00')
            ->and($totals['cod_charge']->toDecimal())->toBe('10.80')
            ->and($totals['profit']->toDecimal())->toBe('389.20')
            // Under formula 1 (what credited profits were worked out under): no charge.
            ->and($calculator->totals($cod, $calculator->lines($cod), 1)['profit']->toDecimal())->toBe('400.00');
    });

    it('never takes the charge back from a profit credited before it, when it is worked out again', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitSweep($delivered->addHours(24));

        // As if credited under the earlier formula: ৳2,200, no charge.
        $profit = storefrontProfitOf($order);
        DB::table('partner_storefront_profits')->where('id', $profit->id)->update(['formula_version' => 1]);

        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(storefrontProfitOf($order)->formula_version)->toBe(1)
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('2200.00')
            ->and(PartnerStorefrontProfitReversal::query()->count())->toBe(0);
    });

    it('shows the Partner each settlement with its breakdown, Awaiting Payment then Paid, and nobody else\'s', function () {
        [$account, $order] = codChargeOrder('cod');
        [$other] = storefrontProfitPartner(AccountType::NonConditional);
        app(OpenWallet::class)->handle($account, Currency::BDT);
        app(OpenWallet::class)->handle($other, Currency::BDT);
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        $this->actingAs($account->owner)->get(route('wallet.show'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('wallet/show')
                ->where('storefront_profits.data.0.order.reference', $order->reference)
                ->where('storefront_profits.data.0.settlement', 'awaiting_payment')
                ->where('storefront_profits.data.0.status_label', 'Awaiting Payment')
                ->where('storefront_profits.data.0.payment_method', 'cod')
                ->where('storefront_profits.data.0.breakdown.selling.amount', '1000.00')
                // Their own unit: paid when bought, shown, never deducted again.
                ->where('storefront_profits.data.0.breakdown.cost.amount', '0.00')
                ->where('storefront_profits.data.0.breakdown.prepaid_cost.amount', '600.00')
                ->where('storefront_profits.data.0.breakdown.delivery.amount', '80.00')
                ->where('storefront_profits.data.0.breakdown.customer_collection.amount', '1080.00')
                ->where('storefront_profits.data.0.breakdown.cod_charge.amount', '10.80')
                ->where('storefront_profits.data.0.profit.amount', '989.20')
                ->where('storefront_profits.data.0.release_at', $delivered->addHours(24)->toIso8601String())
                ->where('storefront_profits.data.0.released_at', null));

        storefrontProfitSweep($delivered->addHours(24));

        $this->actingAs($account->owner)->get(route('wallet.show'))
            ->assertInertia(fn ($page) => $page
                ->where('storefront_profits.data.0.settlement', 'paid')
                ->where('storefront_profits.data.0.status_label', 'Paid')
                ->where('storefront_profits.data.0.description', __('storefront_profit.partner.settlement.paid_help'))
                ->whereNot('storefront_profits.data.0.released_at', null));

        $this->actingAs($other->owner)->get(route('wallet.show'))
            ->assertInertia(fn ($page) => $page->where('storefront_profits.data', []));
    });
});

/*
 * The COD fee rate (owner's decision of 2026-12-14), as it was before the Platform
 * fee: the charge above is the COD fee set in Admin → Delivery settings (stored as
 * the delivery success fee), 1% unless changed. A profit not yet credited takes the
 * current rate; a profit credited keeps the rate it was credited at.
 *
 *   ৳1,080 collected × 2.5% = ৳27.00, so ৳1,000 − ৳27 = ৳973.00 profit (the
 *   Partner's own unit is not charged again, formula 4).
 */
describe('the COD fee rate', function () {
    beforeEach(fn () => platformFeeNotYet());

    /** Set the COD fee as Admin → Delivery settings saves it. */
    function storefrontProfitCodFee(string $percent): void
    {
        $settings = app(SettingsRepository::class);
        $settings->define(DeliveryChargeSettings::SUCCESS_FEE_PERCENT, 'delivery', SettingType::Decimal, label: 'COD fee (%)');
        $settings->set(DeliveryChargeSettings::SUCCESS_FEE_PERCENT, $percent);
    }

    it('takes the rate set in Delivery settings off a profit not yet credited, and credits it at the rate of the day it is paid', function () {
        storefrontProfitCodFee('2.5');
        [$account, $order] = codChargeOrder('cod');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        $profit = storefrontProfitOf($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::Holding)
            ->and($profit->cod_charge_percent)->toBe('2.50')
            ->and($profit->breakdown['cod_charge_percent'])->toBe('2.50')
            ->and($profit->breakdown['cod_charge'])->toBe('27.00')
            // ৳80 delivery + ৳27 COD charge.
            ->and($profit->breakdown['banij_receivable'])->toBe('107.00')
            ->and($profit->profit_amount->toDecimal())->toBe('973.00');

        // Changed again before it is paid: the profit follows the setting.
        storefrontProfitCodFee('3');
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(storefrontProfitOf($order)->breakdown['cod_charge'])->toBe('32.40')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('967.60');

        storefrontProfitSweep($delivered->addHours(24));

        $profit = storefrontProfitOf($order);
        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and($profit->cod_charge_percent)->toBe('3.00')
            ->and(storefrontProfitCredited($account))->toBe('967.60');

        // The calculator alone: the rate it was credited at, not today's.
        storefrontProfitCodFee('0.5');
        $calculator = app(StorefrontProfitCalculator::class);
        expect($calculator->codChargePercentFor($order))->toBe('3.00')
            ->and($calculator->totals($order, $calculator->lines($order))['cod_charge']->toDecimal())->toBe('32.40');
    });

    it('keeps the rate a profit was credited at when the COD fee changes later', function () {
        [$account, $order] = codChargeOrder('cod');
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);
        storefrontProfitSweep($delivered->addHours(24));

        expect(storefrontProfitOf($order)->status)->toBe(StorefrontProfitStatus::Released)
            ->and(storefrontProfitOf($order)->cod_charge_percent)->toBe('1.00')
            ->and(storefrontProfitCredited($account))->toBe('989.20');

        storefrontProfitCodFee('5');
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        $profit = storefrontProfitOf($order);
        $calculator = app(StorefrontProfitCalculator::class);
        expect($profit->cod_charge_percent)->toBe('1.00')
            ->and($profit->breakdown['cod_charge_percent'])->toBe('1.00')
            ->and($profit->breakdown['cod_charge'])->toBe('10.80')
            ->and($profit->profit_amount->toDecimal())->toBe('989.20')
            ->and(PartnerStorefrontProfitReversal::query()->count())->toBe(0)
            ->and(storefrontProfitCredited($account))->toBe('989.20')
            ->and($calculator->codChargePercentFor($order))->toBe('1.00')
            ->and($calculator->totals($order, $calculator->lines($order))['cod_charge']->toDecimal())->toBe('10.80')
            // A new sale takes the new rate.
            ->and(app(CodFeeRate::class)->percent())->toBe('5.00');

        // A profit credited before the rate was stored with it was credited at
        // 1%; one not yet credited takes today's rate whatever it last had.
        expect(app(CodFeeRate::class)->forProfit((new PartnerStorefrontProfit)->forceFill(['status' => StorefrontProfitStatus::Released, 'cod_charge_percent' => null])))->toBe('1.00')
            ->and(app(CodFeeRate::class)->forProfit((new PartnerStorefrontProfit)->forceFill(['status' => StorefrontProfitStatus::Holding, 'cod_charge_percent' => '1.00'])))->toBe('5.00');

        // Once credited, the rate cannot be changed in the database either.
        expect(fn () => DB::table('partner_storefront_profits')->where('id', $profit->id)->update(['cod_charge_percent' => '5.00']))
            ->toThrow(QueryException::class);
    });

    it('takes no COD fee off an order paid online, whatever the rate', function () {
        storefrontProfitCodFee('5');
        [$account, $order] = codChargeOrder('online');
        storefrontProfitPay($order);
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        // The 3% payment gateway fee on ৳1,080, and no COD fee: ৳1,080 − ৳80 − ৳32.40.
        $profit = storefrontProfitOf($order);
        expect($profit->breakdown['payment_method'])->toBe('online')
            ->and($profit->breakdown['cod_charge'])->toBe('0.00')
            ->and($profit->breakdown['cod_charge_percent'])->toBe('0')
            ->and($profit->breakdown['gateway_fee'])->toBe('32.40')
            ->and($profit->profit_amount->toDecimal())->toBe('967.60');

        storefrontProfitSweep($delivered->addHours(24));
        expect(storefrontProfitCredited($account))->toBe('967.60');
    });

    it('shows the Partner the real rate on the breakdown and the settlement statement', function () {
        storefrontProfitCodFee('1.5');
        [$account, $order] = codChargeOrder('cod');
        app(OpenWallet::class)->handle($account, Currency::BDT);
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);

        // 1.5% of the ৳1,080 collected: ৳1,080 − ৳80 − ৳16.20.
        $this->actingAs($account->owner)->get(route('wallet.show'))
            ->assertInertia(fn ($page) => $page
                ->where('storefront_profits.data.0.breakdown.cod_charge_percent', '1.50')
                ->where('storefront_profits.data.0.breakdown.cod_charge.amount', '16.20')
                ->where('storefront_profits.data.0.profit.amount', '983.80'));

        // The ৳600 their own unit cost is shown as already paid, not deducted.
        $this->actingAs($account->owner)->get(route('store-orders.settlement', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('document.grand_total', '983.80')
                ->where('document.totals', fn ($rows) => collect($rows)->contains(fn ($row) => $row['label'] === 'Less: cash on delivery charge (1.50%)' && $row['value'] === '−16.20'))
                ->where('document.meta', fn ($rows) => collect($rows)->contains(fn ($row) => $row['label'] === __('storefront_profit.statement.prepaid_cost') && $row['value'] === '600.00')));
    });
});

describe('the payment gateway fee (D54)', function () {
    /**
     * A ৳1,000 product with ৳80 delivery, the Partner's own unit bought at ৳600
     * (paid then, so never charged again: formula 4), on a storefront whose
     * customers do (or do not) cover the gateway fee.
     */
    function gatewayFeeOrder(string $method, bool $customerPays, string $grandTotal): array
    {
        FeeRule::query()->where('fee_type', FeeType::WebsiteDelivery->value)->delete();
        websiteTestFee(FeeType::WebsiteDelivery, 8000);
        [$account, $website] = storefrontProfitPartner(AccountType::Conditional, '1000.00');
        storefrontProfitPurchase($account, test()->product, 1, '600.00');
        $website->forceFill(['payment_config' => [...(array) $website->payment_config, 'gateway_fee' => ['customer_pays' => $customerPays]]])->save();

        $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
        $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
        [$order] = app(PlaceWebsiteOrder::class)->handle($website->refresh(), new WebsiteOrderSubmission(
            deliveryLocation: deliveryTestLocation(), reference: 'SF-GF-'.Str::upper(Str::random(6)), idempotencyKey: (string) Str::uuid(),
            customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
            shippingAddress: $address, billingAddress: $address,
            items: [['sku' => test()->product->sku, 'quantity' => 1]], claimedUnitPrices: [$money('1000.00')],
            claimedTotals: ['subtotal' => $money('1000.00'), 'discount' => $money('0.00'), 'shipping' => $money('80.00'), 'tax' => $money('0.00'), 'grand_total' => $money($grandTotal)],
            paymentMethod: $method,
        ));

        return [$account, $order->refresh()];
    }

    it('adds the fee to what the customer pays when the storefront has them cover it, and leaves the Partner\'s profit whole', function () {
        [$account, $order] = gatewayFeeOrder('online', true, '1112.40');

        // In the total, never as a line the customer sees; on the payment as the gateway charge.
        expect($order->total->toDecimal())->toBe('1112.40')
            ->and($order->payment_fee->toDecimal())->toBe('32.40')
            ->and($order->payment_fee_payer)->toBe('customer')
            ->and($order->payment_fee_percent)->toBe('3.00')
            ->and($order->payment->amount->toDecimal())->toBe('1112.40')
            ->and($order->payment->allocations()->where('type', AllocationType::GatewayCharge->value)->sole()->amount->toDecimal())->toBe('32.40');

        storefrontProfitPay($order);
        $delivered = CarbonImmutable::parse('2026-11-01 10:00:00');
        storefrontProfitDeliver($order, $delivered);

        // Banij: ৳80 delivery + the ৳32.40 fee the customer paid it; the Partner:
        // the ৳1,000 goods whole.
        $profit = storefrontProfitOf($order);
        expect($profit->breakdown['gateway_fee'])->toBe('0.00')
            ->and($profit->breakdown['customer_gateway_fee'])->toBe('32.40')
            ->and($profit->breakdown['gateway_fee_payer'])->toBe('customer')
            ->and($profit->breakdown['banij_receivable'])->toBe('112.40')
            ->and($profit->profit_amount->toDecimal())->toBe('1000.00');

        storefrontProfitSweep($delivered->addHours(24));
        expect(storefrontProfitCredited($account))->toBe('1000.00');
    });

    it('refuses an online order whose claimed total leaves out the fee the customer covers', function () {
        expect(fn () => gatewayFeeOrder('online', true, '1080.00'))->toThrow(WebsiteOrderRefused::class);
    });

    it('takes nothing on the Partner\'s own gateway: their gateway, their cost (D36)', function () {
        [, $order] = gatewayFeeOrder('online', false, '1080.00');
        storefrontProfitPay($order, GatewayOwnership::Partner);
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));

        $profit = storefrontProfitOf($order);
        expect($profit->breakdown['gateway_fee'])->toBe('0.00')
            ->and($profit->profit_amount->toDecimal())->toBe('1000.00');
    });

    it('keeps the rate agreed when the order was placed, whatever it is changed to later', function () {
        [, $order] = gatewayFeeOrder('online', false, '1080.00');
        app(PaymentGatewayFee::class)->configure(testPlatformStaff(PlatformRole::SuperAdmin), '5', true);

        storefrontProfitPay($order);
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));

        expect(storefrontProfitOf($order)->breakdown['gateway_fee'])->toBe('32.40')
            ->and(storefrontProfitOf($order)->breakdown['gateway_fee_percent'])->toBe('3.00');
    });

    it('charges nothing on an online order placed before the fee existed', function () {
        [, $order] = gatewayFeeOrder('online', false, '1080.00');

        // An order placed before D54 carries no terms: set past the fixed-fee guard, as only a test may.
        DB::statement('ALTER TABLE orders DISABLE TRIGGER orders_payment_fee_is_fixed');
        DB::table('orders')->where('id', $order->id)->update(['payment_fee_percent' => null, 'payment_fee_payer' => null]);
        DB::statement('ALTER TABLE orders ENABLE TRIGGER orders_payment_fee_is_fixed');

        storefrontProfitPay($order->refresh());
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));

        expect(storefrontProfitOf($order)->breakdown['gateway_fee'])->toBe('0.00')
            ->and(storefrontProfitOf($order)->profit_amount->toDecimal())->toBe('1000.00');
    });

    it('leaves cash on delivery to the 1% COD charge, even where customers cover the gateway fee', function () {
        [, $order] = gatewayFeeOrder('cod', true, '1080.00');

        expect($order->total->toDecimal())->toBe('1080.00')
            ->and($order->payment_fee_payer)->toBeNull()
            ->and($order->payment_fee->toDecimal())->toBe('0.00');
    });

    it('never lets the agreed fee change once the order is placed', function () {
        [, $order] = gatewayFeeOrder('online', true, '1112.40');

        expect(fn () => DB::table('orders')->where('id', $order->id)->update(['payment_fee_percent' => '1.00']))
            ->toThrow(QueryException::class);
    });
});

/*
 * The Partner's settlement statement for a delivered storefront order: what the
 * customer paid, what Banij kept and the profit, as the server froze them — on
 * screen, as a PDF and to print, like an invoice. Only their own, only delivered.
 */
describe('the settlement statement', function () {
    it('states what the customer paid, what Banij kept and the Partner\'s profit', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 2, '2600.00');
        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);

        $this->actingAs($account->owner)
            ->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('urls.settlement', route('store-orders.settlement', $order->public_id)));

        $this->actingAs($account->owner)
            ->get(route('store-orders.settlement', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('store-orders/settlement')
                ->where('document.kind', 'settlement')
                ->where('document.number', $order->reference)
                ->where('document.grand_total', '2,148.00')
                ->where('document.totals', fn ($rows) => collect($rows)->firstWhere('grand', true)['label'] === __('storefront_profit.statement.your_profit')
                    && collect($rows)->contains(fn ($row) => $row['label'] === __('storefront_profit.statement.product_cost') && $row['value'] === '−3,000.00')));

        $this->actingAs($account->owner)
            ->get(route('store-orders.settlement.pdf', $order->public_id))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    });

    it('has no statement before delivery, and none for another Partner', function () {
        [$account, $website] = storefrontProfitPartner(AccountType::NonConditional);
        $order = storefrontProfitPlace($website, 1, '2600.00');

        $this->actingAs($account->owner)
            ->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('urls.settlement', null));
        $this->actingAs($account->owner)
            ->get(route('store-orders.settlement', $order->public_id))
            ->assertNotFound();

        storefrontProfitDeliver($order, CarbonImmutable::parse('2026-11-01 10:00:00'));
        storefrontProfitConfirmCod($order);
        [$other] = storefrontProfitPartner(AccountType::NonConditional);

        $this->actingAs($other->owner)
            ->get(route('store-orders.settlement', $order->public_id))
            ->assertNotFound();
    });
});
