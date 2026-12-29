<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Actions\PlaceOrderOnBehalf;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Payout\Models\PayoutMethod;
use App\Domain\Restriction\Actions\ApplyFeatureRestrictions;
use App\Domain\Restriction\Data\RestrictionRequest;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Enums\RestrictionLength;
use App\Domain\Restriction\Exceptions\FeatureRestricted;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Supplier\Actions\PlaceSupplierStockOrder;
use App\Domain\Supplier\Actions\RequestSupplierWithdrawal;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Exceptions\SupplierAllocationRefused;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Queries\ResolvePreferredOffer;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Website\Actions\SelectProductForWebsite;
use App\Domain\Website\Models\Website;
use App\Domain\Withdrawal\Actions\RequestAccountWithdrawal;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * A restricted feature refused everywhere it can be reached (D137): its route
 * on the web and in the app, the Actions behind it, the storefront; its page
 * drawn locked with none of its data; and nothing else of the account touched.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = testAccountWithPackageFeatures([
        PackageFeature::WholesaleEnabled->value => '1',
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::DedicatedWebsite->value => '1',
        PackageFeature::StaffLimit->value => '3',
        PackageFeature::ContentLibrary->value => '1',
    ]);
    $this->owner = $this->account->owner;
});

/**
 * @param  list<RestrictedFeature>  $features
 */
function restrictionEnforce(object $test, BusinessAccount|Supplier $subject, array $features, RestrictionLength $length = RestrictionLength::Days7): void
{
    app(ApplyFeatureRestrictions::class)->handle(
        $test->admin,
        $subject,
        array_map(fn (RestrictedFeature $feature) => new RestrictionRequest($feature, $length), $features),
        'Internal reason the account must never see',
    );
    app(FeatureRestrictions::class)->forget();
}

it('refuses a restricted route with the error pop-up and Contact Support', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::WholesaleOrdering]);

    $this->actingAs($this->owner)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post(route('wholesale.cart.items.store'), [])
        ->assertForbidden()
        ->assertJsonPath('banijError.kind', 'feature_restricted')
        ->assertJsonPath('banijError.action.href', route('support.create'))
        ->assertJsonMissing(['reason' => 'Internal reason the account must never see']);
});

it('draws a restricted page locked, sending none of its data', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::ContentLibrary], RestrictionLength::UntilRemoved);

    $this->actingAs($this->owner)
        ->get(route('content-library.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('content-library/index')
            ->where('restricted.feature', 'content_library')
            ->where('restricted.ends_at', null)
            ->missing('products')
            ->where('account.restrictions.0.feature', 'content_library'));

    $this->actingAs($this->owner)
        ->postJson(route('content-library.read-all'))
        ->assertForbidden();
});

it('tells every page which features are restricted, never why', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::WalletWithdrawal]);

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('account.restrictions', 1)
            ->where('account.restrictions.0.feature', 'wallet_withdrawal')
            ->where('account.restrictions.0', fn ($row) => collect($row)->keys()->all() === ['feature', 'ends_at']));
});

it('refuses the mobile app with a code it can draw a lock from', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::TeamManagement]);
    Sanctum::actingAs($this->owner);

    $this->postJson(route('mobile.v1.staff.invitations.store'), ['email' => 'new@example.test', 'role' => 'staff'])
        ->assertForbidden()
        ->assertJsonPath('code', 'feature_restricted')
        ->assertJsonPath('feature', 'team_management')
        ->assertJsonMissingPath('reason');
});

it('lists the restrictions for the app up front', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::ContentLibrary], RestrictionLength::UntilRemoved);
    Sanctum::actingAs($this->owner);

    $this->getJson(route('mobile.v1.auth.me'))
        ->assertOk()
        ->assertJsonPath('data.restrictions.0.feature', 'content_library')
        ->assertJsonPath('data.restrictions.0.ends_at', null)
        ->assertDontSee('Internal reason');
});

it('refuses a withdrawal inside the Action itself, whatever reached it', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::WalletWithdrawal]);

    expect(fn () => app(RequestAccountWithdrawal::class)->handle(
        $this->account,
        new Wallet,
        new PayoutMethod,
        Money::fromDecimal('500.00', Currency::BDT),
        'key-1',
    ))->toThrow(FeatureRestricted::class);

    $this->actingAs($this->owner)
        ->post(route('withdrawals.store'), [])
        ->assertForbidden();
});

it('stops the storefront taking orders but leaves orders placed by hand to their own restriction', function () {
    $website = Website::factory()->active()->forAccount($this->account)->create();
    $rules = app(WebsiteCheckoutRules::class);

    $rules->assertAcceptingOrders($website);

    restrictionEnforce($this, $this->account, [RestrictedFeature::StorefrontAccess]);

    expect(fn () => $rules->assertAcceptingOrders($website->refresh()))->toThrow(WebsiteOrderRefused::class);
    $rules->assertAcceptingOrders($website, fromStorefront: false);

    restrictionEnforce($this, $this->account, [RestrictedFeature::ManualOrderCreation]);

    expect(fn () => app(PlaceOrderOnBehalf::class)->handle($website->refresh(), $this->owner, ['mobile' => '01711111111'], [], [], 'key-2'))
        ->toThrow(FeatureRestricted::class);
});

it('refuses the New order popup its data, while the page shows only the locked state', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::ManualOrderCreation]);

    $this->actingAs($this->owner)->getJson(route('store-orders.create'))
        ->assertForbidden()
        ->assertJsonMissingPath('storefronts');
    $this->actingAs($this->owner)->get(route('store-orders.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('store-orders/create')
            ->where('restricted.feature', 'manual_order_creation')
            ->missing('storefronts'));
});

it('stops new Partner Selling products being added to a website', function () {
    $website = Website::factory()->active()->forAccount($this->account)->create();
    restrictionEnforce($this, $this->account, [RestrictedFeature::PartnerSelling]);

    expect(fn () => app(SelectProductForWebsite::class)->handle($website, websiteTestProduct(), $this->owner))
        ->toThrow(FeatureRestricted::class);
});

it('blocks nothing once it has ended, without waiting for the sweep', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::WholesaleOrdering], RestrictionLength::Hours24);
    $this->travel(25)->hours();
    app(FeatureRestrictions::class)->forget();

    $this->actingAs($this->owner)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post(route('wholesale.cart.items.store'), [])
        ->assertStatus(302);
});

it('keeps what is already there open: the order history, and other features', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::WholesaleOrdering, RestrictedFeature::OrderModification]);

    $this->actingAs($this->owner)->followingRedirects()->get(route('wholesale.orders.index'))->assertOk();
    $this->actingAs($this->owner)->get(route('withdrawals.index'))->assertOk();
    $this->actingAs($this->owner)->get(route('content-library.index'))
        ->assertInertia(fn (Assert $page) => $page->missing('restricted'));
});

it('leaves a suspended account as suspension has it', function () {
    restrictionEnforce($this, $this->account, [RestrictedFeature::ContentLibrary]);
    $this->account->forceFill(['status' => AccountStatus::Suspended])->save();

    $this->actingAs($this->owner)
        ->get(route('content-library.index'))
        ->assertRedirect(route('account.restricted'));
});

describe('a vendor', function () {
    beforeEach(function () {
        $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
        $this->offer = supplierTestOffer($this->supplier, preferred: true);
        supplierTestOfferPriceVersion($this->offer);
    });

    it('cannot change its prices, on the panel or in the app', function () {
        restrictionEnforce($this, $this->supplier, [RestrictedFeature::PriceModification]);

        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.offers.rate', $this->offer->public_id), ['rate' => '900.00'])
            ->assertForbidden();

        Sanctum::actingAs($this->supplier);
        $this->postJson(route('mobile.v1.supplier.offers.rate', $this->offer->public_id), ['rate' => '900.00'])
            ->assertForbidden()
            ->assertJsonPath('code', 'feature_restricted');

        expect($this->offer->refresh()->supplier_rate->toDecimal())->toBe('1000.00');
    });

    it('sees its withdrawal request page locked, and the Action refuses too', function () {
        restrictionEnforce($this, $this->supplier, [RestrictedFeature::WithdrawalRequests]);

        $this->actingAs($this->supplier, 'supplier')
            ->get(route('supplier.withdrawals.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('supplier/withdrawals/create')
                ->where('restricted.feature', 'withdrawal_requests')
                ->where('supplierAccount.restrictions.0.feature', 'withdrawal_requests'));

        expect(fn () => app(RequestSupplierWithdrawal::class)->handle(
            $this->supplier->refresh(),
            new PayoutMethod,
            Money::fromDecimal('500.00', Currency::BDT),
            'key-3',
        ))->toThrow(FeatureRestricted::class);
    });

    it('is not chosen to supply new orders', function () {
        $resolve = fn () => app(ResolvePreferredOffer::class)->resolve($this->offer->product, null, 1, Currency::BDT);

        expect($resolve())->not->toBeNull();

        restrictionEnforce($this, $this->supplier, [RestrictedFeature::ProductSupply]);

        expect($resolve)->toThrow(SupplierAllocationRefused::class);

        // Nor ordered stock from by Banij (D131).
        $warehouse = Warehouse::create(['code' => 'CTG', 'name' => 'Chattogram']);

        expect(fn () => app(PlaceSupplierStockOrder::class)->handle($this->offer, $warehouse, 2, $this->admin))
            ->toThrow(InvalidArgumentException::class, __('restriction.supply_restricted'));
    });
});
