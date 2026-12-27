<?php

use App\Domain\Account\Data\AccountContext;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\StaffAllowance;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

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
        ->assertInertia(fn (Assert $page) => $page->where('showsOverview', false));

    $this->actingAs(packageGatingPro()->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('showsOverview', true));
});
