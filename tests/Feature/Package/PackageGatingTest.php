<?php

use App\Domain\Account\Data\AccountContext;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\StaffAllowance;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * A package gives what it includes and nothing else (D136): on Banij
 * Wholesale, Partner Selling, the Content Library, websites, customers and
 * staff are not in the menu, and a page of them opened anyway shows that it is
 * not included, with the way to a bigger package.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function packageGatingWholesale()
{
    return testAccountWithPackageFeatures([
        PackageFeature::WholesaleEnabled->value => '1',
        PackageFeature::PartnerSellingEnabled->value => '0',
        PackageFeature::DedicatedWebsite->value => '0',
        PackageFeature::ContentLibrary->value => '0',
        PackageFeature::StaffLimit->value => '0',
    ], AccountStatus::Active);
}

function packageGatingPro()
{
    return testAccountWithPackageFeatures([
        PackageFeature::WholesaleEnabled->value => '1',
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::DedicatedWebsite->value => '1',
        PackageFeature::WebsiteLimit->value => '1',
        PackageFeature::ContentLibrary->value => '1',
        PackageFeature::StaffLimit->value => '2',
    ], AccountStatus::Active);
}

it('tells the menu what a Wholesale package leaves out', function () {
    $wholesale = AccountContext::forUser(packageGatingWholesale()->owner, app(StaffAllowance::class), app(Entitlements::class));
    $pro = AccountContext::forUser(packageGatingPro()->owner, app(StaffAllowance::class), app(Entitlements::class));

    expect($wholesale->allowsWholesale)->toBeTrue()
        ->and($wholesale->allowsPartnerSelling)->toBeFalse()
        ->and($wholesale->allowsWebsites)->toBeFalse()
        ->and($wholesale->allowsContentLibrary)->toBeFalse()
        ->and($wholesale->allowsStaff)->toBeFalse()
        ->and($pro->allowsContentLibrary)->toBeTrue();
});

it('shows a page the package leaves out as not included, with the way up', function (string $route, string $feature) {
    $account = packageGatingWholesale();

    $this->actingAs($account->owner)
        ->get(route($route))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('package/not-included')
            ->where('feature', $feature));
})->with([
    'Partner Selling' => ['catalog.partner-selling.index', 'partner_selling'],
    'Content Library' => ['content-library.index', 'content_library'],
    'Staff' => ['staff.index', 'staff'],
    'My Products' => ['catalog.mine', 'my_products'],
]);

it('still refuses anything but opening the page', function () {
    $this->actingAs(packageGatingWholesale()->owner)
        ->post(route('content-library.read-all'))
        ->assertForbidden();
});

it('opens those pages for a package that includes them', function () {
    $this->actingAs(packageGatingPro()->owner)
        ->get(route('content-library.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('content-library/index'));
});

it('shows the sales and profit overview only with Partner Selling', function () {
    $this->actingAs(packageGatingWholesale()->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('overview', 'wholesale'));

    $this->actingAs(packageGatingPro()->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('overview', 'sales'));
});

it('shows a wholesale-only package what it bought, and nothing it sold', function () {
    $account = packageGatingWholesale();
    $bought = Order::factory()->create([
        'business_account_id' => $account->id,
        'subtotal' => Money::fromDecimal('5000.00'),
        'total' => Money::fromDecimal('5000.00'),
        'placed_at' => now()->subDay(),
    ]);
    expect($bought->source->value)->toBe('erp_wholesale');
    DB::table('orders')->where('id', $bought->id)->update(['stage' => 'shipped']);
    // A sale from a store it once had, now closed, is never a purchase.
    Order::factory()->fromStorefront()->create([
        'business_account_id' => $account->id,
        'subtotal' => Money::fromDecimal('900.00'),
        'total' => Money::fromDecimal('900.00'),
        'placed_at' => now()->subDay(),
    ]);
    DB::table('websites')->where('business_account_id', $account->id)->update(['status' => 'closed']);
    // Another business's purchase is not theirs.
    Order::factory()->create(['business_account_id' => packageGatingPro()->id, 'placed_at' => now()->subDay()]);

    $this->actingAs($account->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('websiteOptions', [])
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('kpis.purchases_placed.value.amount', '5000.00')
                ->where('kpis.orders.value', 1)
                ->where('kpis.on_the_way.value', 1)
                ->where('kpis.in_progress.value', 0)
                ->missing('kpis.sales_placed')
                ->missing('kpis.profit_released')
                ->where('charts.stages.total', 1)
                ->has('lists.recent_orders', 1)
                ->where('lists.recent_orders.0.reference', $bought->reference)));
});

it('tells the app whether the package has Partner Selling, and keeps the app\'s My Products to those that do', function () {
    Sanctum::actingAs(packageGatingWholesale()->owner);

    $this->getJson(route('mobile.v1.auth.me'))
        ->assertOk()
        ->assertJsonPath('data.business_account.allows_partner_selling', false);
    $this->getJson(route('mobile.v1.catalog.mine.index'))->assertForbidden();

    Sanctum::actingAs(packageGatingPro()->owner);

    $this->getJson(route('mobile.v1.auth.me'))
        ->assertJsonPath('data.business_account.allows_partner_selling', true);
    $this->getJson(route('mobile.v1.catalog.mine.index'))->assertOk();
});
