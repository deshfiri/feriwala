<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\PlatformFee\Models\PlatformFeeRate;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Wallet\Models\Wallet;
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
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * Fixtures for the Platform fee (D140).
 *
 * Here rather than in one test file because Pest loads every test into one
 * global namespace: a helper defined in one file and called from another works
 * only while both happen to be loaded.
 *
 * The vehicle is one Partner's website selling a product at ৳1,000 from Banij's
 * stock, whose wholesale price is ৳600, with a ৳100 delivery. One unit, cash on
 * delivery, at the 1% a new installation starts at: the customer pays ৳1,100,
 * the fee is ৳10 and the Partner's profit is ৳390.
 */

/**
 * Roles, a Partner with a live website, its product and stock, Banij's payment
 * gateway, and staff. The clock starts at 08:00 on 1 November 2026, a month after
 * the Platform fee began.
 */
function platformFeeWorld(): void
{
    test()->travelTo(CarbonImmutable::parse('2026-11-01 08:00:00'));
    test()->seed(RolesAndPermissionsSeeder::class);
    platformFeeBegan('2026-10-01 00:00:00');

    $settings = app(SettingsRepository::class);
    $settings->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
    Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']));
    websiteTestFee(FeeType::WebsiteDelivery, 10000);

    test()->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    test()->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    test()->website = Website::factory()->forAccount(test()->account)->active()->create(['sms_verification_enabled' => false]);
    test()->warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    test()->product = platformFeeProduct('1000.00', '600.00');

    test()->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    test()->staff = testPlatformStaff(PlatformRole::OrderManager);
}

/** A product the website sells at `$price`, fifty of it in Banij's stock at `$wholesale`. */
function platformFeeProduct(string $price, string $wholesale): Product
{
    $product = websiteTestProduct([
        'wholesale_price' => platformFeeTaka($wholesale),
        'minimum_selling_price' => platformFeeTaka('100.00'),
        'suggested_selling_price' => platformFeeTaka($price),
    ]);

    StockItem::create(['warehouse_id' => test()->warehouse->id, 'product_id' => $product->id, 'available' => 50]);
    WebsiteProduct::create([
        'website_id' => test()->website->id,
        'business_account_id' => test()->account->id,
        'product_id' => $product->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => platformFeeTaka($price),
        'published_at' => now(),
    ]);

    return $product;
}

function platformFeeTaka(string $amount): Money
{
    return Money::fromDecimal($amount, Currency::BDT);
}

/** Set one rate, as Admin → Settings → Payments saves it. */
function platformFeeRate(PlatformFeeCategory $category, string $percent, bool $enabled = true): void
{
    app(ChangePlatformFeeRates::class)->handle(test()->admin, [$category->value => ['enabled' => $enabled, 'percent' => $percent]]);
}

/**
 * When the Platform fee began: its first rates are as old as that. Dated past the
 * guard that keeps them, as only a test may.
 */
function platformFeeBegan(string $at): void
{
    DB::statement('ALTER TABLE platform_fee_rates DISABLE TRIGGER USER');
    DB::table('platform_fee_rates')->where('version', 1)->update(['created_at' => $at]);
    DB::statement('ALTER TABLE platform_fee_rates ENABLE TRIGGER USER');
}

/**
 * Take the Platform fee's migrations out, the newest first and back to this one, and put
 * them in again, the way a rollback and a deploy would.
 */
function platformFeeMigrateAgain(string $from, ?Closure $between = null): void
{
    $names = [
        '2027_03_25_100000_create_platform_fee_tables',
        '2027_03_26_100000_charge_vendors_a_platform_fee',
        '2027_03_27_100000_charge_wholesale_orders_a_platform_fee',
        '2027_03_28_100000_remove_the_cod_fee_setting',
    ];
    $migrations = array_map(
        fn (string $name): Migration => require database_path("migrations/{$name}.php"),
        array_slice($names, (int) array_search($from, $names, true)),
    );

    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }

    $between?->__invoke();

    foreach ($migrations as $migration) {
        $migration->up();
    }
}

/** Banij as it was before there was a Platform fee: no order or vendor is under one, until {@see platformFeeBegins()}. */
function platformFeeNotYet(): void
{
    app()->instance(PlatformFeeTerms::class, new class(app(PlatformFeeRates::class)) extends PlatformFeeTerms
    {
        public function of(?Order $order, ?string $paidWith = null): ?PlatformFee
        {
            return null;
        }

        public function ofPayable(SupplierPayable $payable, ?PlatformFeeRate $rate = null): ?PlatformFee
        {
            return null;
        }
    });
}

function platformFeeBegins(): void
{
    app()->forgetInstance(PlatformFeeTerms::class);
}

/** Do something as Banij did it before there was a Platform fee. */
function platformFeeBefore(Closure $work): void
{
    platformFeeNotYet();
    $work();
    platformFeeBegins();
}

/**
 * An order placed on the website, the way a storefront places one.
 *
 * @param  list<array{0: Product, 1: int, 2: string}>|null  $lines  product, quantity and price; one unit of the default product when null
 */
function platformFeeOrder(string $method = 'cod', ?array $lines = null, string $discount = '0.00'): Order
{
    $lines ??= [[test()->product, 1, '1000.00']];
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    $off = platformFeeTaka($discount);
    $subtotal = array_reduce($lines, fn (Money $sum, array $line): Money => $sum->plus(platformFeeTaka($line[2])->multipliedBy($line[1])), platformFeeTaka('0.00'));

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website->refresh(), new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-PF-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: array_map(fn (array $line): array => ['sku' => $line[0]->sku, 'quantity' => $line[1]], $lines),
        claimedUnitPrices: array_map(fn (array $line): Money => platformFeeTaka($line[2]), $lines),
        claimedTotals: [
            'subtotal' => $subtotal,
            'discount' => $off,
            'shipping' => platformFeeTaka('100.00'),
            'tax' => platformFeeTaka('0.00'),
            'grand_total' => $subtotal->minus($off)->plus(platformFeeTaka('100.00')),
        ],
        paymentMethod: $method,
        sellerDiscount: $off->isPositive() ? $off : null,
    ));

    return $order->refresh();
}

/** The gateway confirms the customer's online payment. */
function platformFeePay(Order $order): void
{
    $payment = $order->refresh()->payment;
    $payment->transitionTo(PaymentStatus::Initiated)->save();
    $payment->transitionTo(PaymentStatus::Paid);
    $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'pf-'.Str::random(8)])->save();

    app(ConfirmOrderPayment::class)->handle($payment->refresh());
}

/** Handed to the courier. */
function platformFeeShip(Order $order): Order
{
    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
    }

    return $order->refresh();
}

/**
 * Shipped, and delivered at 10:00 on 1 November as staff record it.
 *
 * @param  array<string, mixed>  $fields
 */
function platformFeeDeliver(Order $order, DeliveryOutcome $outcome = DeliveryOutcome::Delivered, array $fields = []): Order
{
    platformFeeShip($order);
    test()->travelTo(CarbonImmutable::parse('2026-11-01 10:00:00'));
    app(RecordDeliveryOutcome::class)->handle(test()->staff, $order->refresh(), new DeliveryOutcomeSubmission(...['outcome' => $outcome, ...$fields]));

    return $order->refresh();
}

/** The minute sweep, on that many days after 10:00 on 1 November: one day on, the profit is paid. */
function platformFeeSweep(int $days = 1): void
{
    $at = CarbonImmutable::parse('2026-11-01 10:00:00')->addDays($days);
    test()->travelTo($at);
    app(ReleaseDueStorefrontProfits::class)->handle($at);
}

function platformFeeProfit(Order $order): PartnerStorefrontProfit
{
    return PartnerStorefrontProfit::query()->where('order_id', $order->id)->firstOrFail();
}

/**
 * What was taken and given back for the order, oldest first, as
 * "collected settled 10.00 on 1000.00".
 *
 * @return list<string>
 */
function platformFeeEntries(Order $order): array
{
    return PlatformFeeEntry::query()
        ->whereHas('platformFee', fn ($fee) => $fee->where('order_id', $order->id))
        ->orderBy('id')
        ->get()
        ->map(fn (PlatformFeeEntry $entry): string => "{$entry->type} {$entry->cause} {$entry->amount->toDecimal()} on {$entry->base_amount->toDecimal()}")
        ->values()
        ->all();
}

/** Units of one line came back, and the return is finished; the profit follows it, unless `$follow` is off. */
function platformFeeReturn(Order $order, int $quantity, ?int $orderItemId = null, bool $follow = true): void
{
    $order = $order->refresh();
    $return = DB::table('order_returns')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'reference' => 'RT-'.Str::upper(Str::random(8)),
        'order_id' => $order->id,
        'business_account_id' => $order->business_account_id,
        'website_id' => $order->website_id,
        'source' => 'staff',
        'status' => 'completed',
        'reason' => 'Customer changed their mind',
        'requested_at' => now(),
        'received_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('order_return_items')->insert([
        'public_id' => (string) Str::ulid(),
        'order_return_id' => $return,
        'order_item_id' => $orderItemId ?? $order->items()->orderBy('id')->value('id'),
        'quantity' => $quantity,
        'approved_quantity' => $quantity,
        'received_quantity' => $quantity,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    if ($follow) {
        app(SettleStorefrontProfit::class)->sync($order->refresh());
    }
}

/** Everything in the Partner's wallet. */
function platformFeeBalance(): string
{
    return Wallet::query()->where('business_account_id', test()->account->id)->first()?->total->toDecimal() ?? '0.00';
}

/**
 * Admin → Finance → Platform fees, as staff open it: what the page is given.
 *
 * @param  array<string, string>  $query
 * @return array<string, mixed>
 */
function feeReportPage(array $query = [], ?User $reader = null): array
{
    // Named, since a vendor may have signed in last.
    return test()->actingAs($reader ?? test()->admin, 'web')
        ->get(route('admin.platform-fees.index', $query))
        ->assertOk()
        ->viewData('page')['props'];
}

/**
 * Its figures as "taken - given back = net, still to come", for each category with any.
 *
 * @param  array<string, string>  $query
 * @return array<string, string>
 */
function feeReportFigures(array $query = [], ?User $reader = null): array
{
    $figures = feeReportPage($query, $reader)['figures'];
    $all = [...array_column($figures['categories'], null, 'category'), 'total' => $figures['total']];
    $said = array_map(fn (array $row): string => "{$row['collected']['amount']} - {$row['refunded']['amount']} = {$row['net']['amount']}, {$row['pending']['amount']} to come", $all);

    return array_filter($said, fn (string $figure, string $of): bool => $of === 'total' || $figure !== '0.00 - 0.00 = 0.00, 0.00 to come', ARRAY_FILTER_USE_BOTH);
}

/**
 * Its records, the newest first, as "collected 10.00 on ORD-1".
 *
 * @param  array<string, string>  $query
 * @return list<string>
 */
function feeReportRecords(array $query = []): array
{
    return array_map(
        fn (array $row): string => $row['type'].' '.($row['given_back'] ? '-' : '').$row['amount']['amount'].' on '.$row['on']['reference'],
        feeReportPage($query)['records']['data'],
    );
}
