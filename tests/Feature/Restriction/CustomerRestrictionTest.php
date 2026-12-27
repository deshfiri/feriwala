<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Restriction\Actions\ExpireFeatureRestrictions;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\Models\RestrictedCustomer;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A customer restricted Banij-wide by mobile number (D137, Release 3): staff
 * stop Order Placement, Cash on Delivery or Coupon Usage from the customer
 * panel of an order, every Banij website's checkout refuses only that, and the
 * shop sees it read-only on its Customer page. The product sells at 2,600.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::fake();
    Notification::fake();
    config(['inertia.ssr.enabled' => false]);
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    websiteTestWallet($this->account, '100000.00');
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['domain' => 'shop.test']);
    [$this->credential, $this->secret] = storefrontCredential($this->website, [
        CredentialScope::CatalogRead, CredentialScope::OrdersWrite, CredentialScope::OrdersRead, CredentialScope::CustomersWrite,
    ]);
    websiteTestFee(FeeType::WebsiteDelivery, 6000);

    $this->selection = WebsiteProduct::create([
        'website_id' => $this->website->id,
        'business_account_id' => $this->account->id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);
    websiteTestOwnsSelection($this->selection, 50);

    $this->admin = testPlatformStaff(PlatformRole::Admin);
});

/** @param array<string, mixed> $body */
function customerRestrictionQuote(array $body = []): TestResponse
{
    return storefrontCall(test()->credential, test()->secret, 'checkout/quote', method: 'POST', body: (string) json_encode([
        'items' => [['sku' => test()->selection->product->sku, 'quantity' => 1]],
        'payment_method' => 'cod',
        'delivery' => ['area_id' => deliveryTestAreaId()],
        'customer_mobile' => '01712345678',
        ...$body,
    ]), overrides: ['headers' => ['Content-Type' => 'application/json']]);
}

/** Place the order a quote describes. @param array<string, mixed> $overrides */
function customerRestrictionOrder(TestResponse $quote, array $overrides = [], string $phone = '01712345678'): TestResponse
{
    $data = $quote->json('data');
    $money = fn (array $value) => ['amount' => $value['amount'], 'currency' => $value['currency']];

    return storefrontCall(test()->credential, test()->secret, 'orders', method: 'POST', body: (string) json_encode([
        'storefront_order_reference' => 'SF-'.Str::random(8),
        'placed_at' => now()->toIso8601String(),
        'customer' => ['name' => 'Ayesha Rahman', 'phone' => $phone, 'is_guest' => true],
        'shipping_address' => ['line1' => 'House 12', 'city' => 'Dhaka', 'district' => 'Dhaka', 'country' => 'BD', 'area_id' => deliveryTestAreaId()],
        'items' => array_map(fn (array $line) => ['sku' => $line['sku'], 'quantity' => $line['quantity'], 'unit_price' => $money($line['unit_price'])], $data['items']),
        'totals' => array_map($money, array_intersect_key($data, array_flip(['subtotal', 'discount', 'shipping', 'tax', 'grand_total']))),
        'payment' => ['method' => 'cod'],
        ...$overrides,
    ]), overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']]);
}

/** An order the customer already placed, whose panel staff work from. */
function customerRestrictionPlacedOrder(): Order
{
    customerRestrictionOrder(customerRestrictionQuote())->assertCreated();

    return websiteTestOrders()->latest('id')->firstOrFail();
}

/** Staff restricting the customer on an order. @param list<array<string, string>> $items */
function customerRestrictionApply(object $test, Order $order, array $items, ?object $staff = null): TestResponse
{
    return $test->actingAs($staff ?? $test->admin)
        ->post(route('admin.orders.customer-restrictions.store', $order->public_id), [
            'restrictions' => $items,
            'reason' => 'Refused three parcels',
        ]);
}

it('stops new orders for the number on every Banij website, and lets earlier ones carry on', function () {
    $order = customerRestrictionPlacedOrder();

    customerRestrictionApply($this, $order, [['feature' => 'order_placement', 'length' => '7_days']])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $customer = RestrictedCustomer::query()->sole();
    expect($customer->mobile_hash)->not->toContain('1712345678')
        ->and($customer->mobile)->toBe(WebsiteCustomer::query()->sole()->mobile);

    customerRestrictionOrder(customerRestrictionQuote())
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'order_not_accepted');

    // Another number is not touched, nor the order already placed.
    customerRestrictionOrder(customerRestrictionQuote(['customer_mobile' => '01812345678']), phone: '01812345678')->assertCreated();
    expect($order->refresh()->status)->not->toBe(OrderStatus::Cancelled);

    // The number is what is restricted, whichever website it orders on.
    expect(app(FeatureRestrictions::class)->restrictsCustomer($customer->mobile, RestrictedFeature::OrderPlacement))->toBeTrue();
});

it('stops cash on delivery only, and says so in the quote', function () {
    $order = customerRestrictionPlacedOrder();

    customerRestrictionApply($this, $order, [['feature' => 'cash_on_delivery', 'length' => 'until_removed']])->assertSessionHasNoErrors();

    $quote = customerRestrictionQuote()->assertOk()
        ->assertJsonPath('data.payment.cod.eligible', false);
    customerRestrictionQuote(['customer_mobile' => '01812345678'])->assertOk()
        ->assertJsonPath('data.payment.cod.eligible', true);

    customerRestrictionOrder($quote)
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'payment_method_unavailable')
        ->assertJsonPath('error.details.method', 'cod');
});

it('stops coupons only, at the quote and at the order', function () {
    WebsiteCoupon::query()->create([
        'website_id' => $this->website->id, 'code' => 'EID10', 'type' => 'percent',
        'currency_code' => 'BDT', 'percent_off' => '10',
    ]);
    $order = customerRestrictionPlacedOrder();

    customerRestrictionApply($this, $order, [['feature' => 'coupon_usage', 'length' => '30_days']])->assertSessionHasNoErrors();

    customerRestrictionQuote(['coupon_code' => 'EID10'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'coupon_not_applicable')
        ->assertJsonPath('error.details.reason', 'customer_restricted');
    customerRestrictionQuote(['coupon_code' => 'EID10', 'customer_mobile' => '01812345678'])->assertOk();

    // Without a coupon the same customer still orders.
    customerRestrictionOrder(customerRestrictionQuote())->assertCreated();
});

it('tells the shop taking an order by hand in its own words', function () {
    Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    $chain = addressTestLocationChain();
    $order = customerRestrictionPlacedOrder();
    customerRestrictionApply($this, $order, [['feature' => 'order_placement', 'length' => '7_days']])->assertSessionHasNoErrors();

    $body = fn (string $phone) => [
        'storefront' => $this->website->public_id,
        'token' => (string) Str::uuid(),
        'customer_name' => 'Ayesha Rahman',
        'customer_phone' => $phone,
        'division_id' => $chain['division']->id,
        'district_id' => $chain['district']->id,
        'upazila_id' => $chain['upazila']->id,
        'union_id' => $chain['union']->id,
        'line1' => 'House 12, Road 3',
        'items' => [['sku' => $this->selection->product->sku, 'quantity' => 1]],
    ];

    $this->actingAs($this->account->owner)->post(route('store-orders.store'), $body('01712-345678'))
        ->assertSessionHasErrors(['customer_phone' => __('store_orders.create.customer_restricted.order')]);

    $this->post(route('store-orders.store'), $body('01812-345678'))->assertSessionHasNoErrors();
});

it('is for staff who may restrict customers only', function () {
    $order = customerRestrictionPlacedOrder();

    customerRestrictionApply($this, $order, [['feature' => 'order_placement', 'length' => '7_days']], testPlatformStaff(PlatformRole::FinanceManager))
        ->assertForbidden();

    // An Order Manager may: the same people who block a number.
    customerRestrictionApply($this, $order, [['feature' => 'order_placement', 'length' => '7_days']], testPlatformStaff(PlatformRole::OrderManager))
        ->assertSessionHasNoErrors();

    // A partner feature is never offered for a customer.
    customerRestrictionApply($this, $order, [['feature' => 'content_library', 'length' => '7_days']])
        ->assertSessionHasErrors();

    expect(FeatureRestriction::query()->count())->toBe(1);
});

it('shows staff the panel in the customer history, and the shop only what is in force', function () {
    $order = customerRestrictionPlacedOrder();
    customerRestrictionApply($this, $order, [['feature' => 'cash_on_delivery', 'length' => '7_days']])->assertSessionHasNoErrors();

    $this->actingAs($this->admin)->getJson(route('admin.orders.customer-history.show', $order->public_id))
        ->assertOk()
        ->assertJsonPath('restrictions.0.feature', 'cash_on_delivery')
        ->assertJsonPath('restriction_panel.in_force.0.reason', 'Refused three parcels')
        ->assertJsonPath('restriction_panel.offered.*.value', ['order_placement', 'cash_on_delivery', 'coupon_usage'])
        ->assertJsonPath('urls.restrictions.store', route('admin.orders.customer-restrictions.store', $order->public_id));

    $customer = WebsiteCustomer::query()->sole();

    $this->actingAs($this->account->owner)
        ->get(route('customers.show', ['website', $customer->public_id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('customers/show')
            ->where('customer.restrictions.0.feature', 'cash_on_delivery')
            ->missing('customer.restrictions.0.reason'));
});

it('changes and removes a restriction, keeping the history, and never notifies anyone', function () {
    $order = customerRestrictionPlacedOrder();
    customerRestrictionApply($this, $order, [
        ['feature' => 'cash_on_delivery', 'length' => '7_days'],
        ['feature' => 'coupon_usage', 'length' => '7_days'],
    ])->assertSessionHasNoErrors();

    $cod = FeatureRestriction::query()->where('feature', 'cash_on_delivery')->sole();

    $this->put(route('admin.orders.customer-restrictions.update', [$order->public_id, $cod->public_id]), [
        'length' => 'until_removed', 'reason' => 'Still refusing',
    ])->assertSessionHasNoErrors();
    expect($cod->refresh()->ends_at)->toBeNull();

    $this->post(route('admin.orders.customer-restrictions.remove', $order->public_id), [
        'restrictions' => [$cod->public_id], 'reason' => 'Paid what was owed',
    ])->assertSessionHasNoErrors();

    expect($cod->refresh()->end_kind)->toBe(FeatureRestriction::ENDED_REMOVED)
        ->and(app(FeatureRestrictions::class)->restrictsCustomer(RestrictedCustomer::query()->sole()->mobile, RestrictedFeature::CashOnDelivery))->toBeFalse()
        ->and(AuditLog::query()->where('auditable_type', FeatureRestriction::class)->pluck('action')->sort()->values()->all())
        ->toBe(['restriction.applied', 'restriction.applied', 'restriction.extended', 'restriction.removed'])
        ->and(AuditLog::query()->where('action', 'restriction.applied')->first()?->after['subject'])->toBe('customer');

    Notification::assertNothingSent();
});

it('ends by itself when its time runs out', function () {
    $order = customerRestrictionPlacedOrder();
    customerRestrictionApply($this, $order, [['feature' => 'order_placement', 'length' => '24_hours']])->assertSessionHasNoErrors();

    $this->travel(25)->hours();

    // Open again at once, before the sweep has written it down.
    customerRestrictionOrder(customerRestrictionQuote())->assertCreated();

    expect(app(ExpireFeatureRestrictions::class)->sweep())->toBe(1)
        ->and(FeatureRestriction::query()->sole()->end_kind)->toBe(FeatureRestriction::ENDED_EXPIRED);

    Notification::assertNothingSent();
});

it('never mixes a customer never restricted with partner and vendor restrictions', function () {
    $partner = FeatureRestriction::query()->create([
        'business_account_id' => $this->account->id,
        'feature' => RestrictedFeature::WalletWithdrawal,
        'reason' => 'x',
        'starts_at' => now(),
    ]);

    expect(FeatureRestriction::query()->of(new RestrictedCustomer)->count())->toBe(0)
        ->and($partner->exists)->toBeTrue();
});
