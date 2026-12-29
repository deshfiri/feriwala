<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\ReactivateAccount;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Middleware\EnsureBusinessAccountIsActivated;
use App\Http\Middleware\EnsurePanelIsOpen;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * All a suspended (D147) or closed (D148) partner or vendor has: one screen that
 * says so, and support. Every other page leads there, on both panels.
 */

beforeEach(function () {
    Notification::fake();
    $this->seed(RolesAndPermissionsSeeder::class);
});

/** @return Collection<int, RoutingRoute> the panel's pages whose address needs nothing filled in */
function restrictedPanelPages(string $gate): Collection
{
    return collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $route) => in_array('GET', $route->methods(), true)
        && in_array($gate, app('router')->gatherRouteMiddleware($route), true)
        && ! str_contains($route->uri(), '{'));
}

dataset('restrictions', [
    'suspended' => [AccountStatus::Suspended, SupplierStatus::Suspended, 'suspended'],
    'closed' => [AccountStatus::Closed, SupplierStatus::Closed, 'closed'],
]);

it('leads every partner page to the one that says so, support aside', function (AccountStatus $status, SupplierStatus $_, string $restriction) {
    $owner = testBusinessAccount($status)->owner;
    $open = [];
    $pages = restrictedPanelPages(EnsureBusinessAccountIsActivated::class);

    foreach ($pages as $route) {
        $response = $this->actingAs($owner)->get('/'.$route->uri());

        if ($response->headers->get('Location') !== route('account.restricted')) {
            $open[] = $route->getName();
        }
    }

    expect($pages->count())->toBeGreaterThan(40)
        ->and(collect($open)->sort()->values()->all())->toBe(['support.create', 'support.index']);

    $this->get(route('account.restricted'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('account-restricted')
        ->where('restriction', $restriction)
        ->where('panelRestriction', $restriction)
        ->where('verification_url', null)
        ->where('business.name', $owner->businessAccount->name));
})->with('restrictions');

it('leads every vendor page to the one that says so, support aside', function (AccountStatus $_, SupplierStatus $status, string $restriction) {
    $supplier = Supplier::factory()->create(['status' => $status]);
    $open = [];
    $pages = restrictedPanelPages(EnsurePanelIsOpen::class.':supplier');

    foreach ($pages as $route) {
        supplierTestSignIn($supplier);
        $response = $this->get('/'.$route->uri());

        if ($response->headers->get('Location') !== route('supplier.restricted')) {
            $open[] = $route->getName();
        }
    }

    expect($pages->count())->toBeGreaterThan(15)
        ->and(collect($open)->sort()->values()->all())->toBe(['supplier.restricted', 'supplier.support.create', 'supplier.support.index']);

    $this->get(route('supplier.restricted'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('supplier/account-restricted')
        ->where('restriction', $restriction)
        ->where('panelRestriction', $restriction)
        ->where('business.reference', $supplier->reference));
})->with('restrictions');

it('changes nothing either, and tells a request for data why', function (AccountStatus $status, SupplierStatus $vendorStatus) {
    $this->actingAs(testBusinessAccount($status)->owner)
        ->patch(route('profile.update'), ['name' => 'Somebody Else'])
        ->assertRedirect(route('account.restricted'));
    $this->postJson(route('cases.evidence.store'))->assertForbidden();
    $this->getJson(route('dashboard'))->assertForbidden();

    supplierTestSignIn(Supplier::factory()->create(['status' => $vendorStatus]));
    $this->getJson(route('supplier.wallet.show'))->assertForbidden();
})->with('restrictions');

it('leads an open account home from the page', function () {
    $this->actingAs(testBusinessAccount(AccountStatus::Active)->owner)
        ->get(route('account.restricted'))->assertRedirect(route('dashboard'));

    supplierTestSignIn(Supplier::factory()->create());
    $this->get(route('supplier.restricted'))->assertRedirect(route('supplier.dashboard'));
});

it('opens the panel again once the suspension is lifted', function () {
    $account = testBusinessAccount(AccountStatus::Suspended);
    app(ReactivateAccount::class)->handle($account, testPlatformStaff(PlatformRole::Admin)->id, 'Cleared.');

    $this->actingAs($account->owner->fresh())->get(route('dashboard'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('panelRestriction', null));
});

it('keeps the admin menu, and their own sign-in settings, for staff who own the business', function (AccountStatus $status) {
    $owner = testBusinessAccount($status)->owner;
    $owner->assignRole(PlatformRole::CustomerSupport->value);

    $this->actingAs($owner)->get(route('profile.edit'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('panelRestriction', null));
    $this->get(route('orders.index'))->assertRedirect(route('account.restricted'));
})->with('restrictions');

describe('a verification Banij is waiting for', function () {
    it('can still be sent by a suspended partner, never by a closed one', function () {
        $account = testBusinessAccount(AccountStatus::Active);
        $account->forceFill(['activated_at' => now()->subMonth()])->save();
        KycSubmission::create(['business_account_id' => $account->id, 'status' => KycStatus::Approved, 'round' => 1, 'reviewed_at' => now()]);
        KycSubmission::create([
            'business_account_id' => $account->id, 'status' => KycStatus::Draft, 'round' => 2,
            'purpose' => KycRoundPurpose::Reverification, 'deadline_at' => now()->subDay(),
        ]);

        $account->forceFill(['status' => AccountStatus::Suspended])->save();
        $this->actingAs($account->owner->fresh())->get(route('account.restricted'))
            ->assertInertia(fn (Assert $page) => $page->where('verification_url', route('kyc.create', absolute: false)));
        $this->get(route('kyc.create'))->assertOk();

        $account->forceFill(['status' => AccountStatus::Closed])->save();
        $this->actingAs($account->owner->fresh())->get(route('kyc.create'))->assertRedirect(route('account.restricted'));
    });

    it('can still be opened by a suspended vendor, never by a closed one', function () {
        $supplier = Supplier::factory()->create(['status' => SupplierStatus::Suspended]);
        $supplier->kycSubmissions()->create([
            'round' => 2, 'status' => SupplierKycStatus::Draft, 'purpose' => KycRoundPurpose::Reverification,
            'deadline_at' => now()->subDay(),
        ]);

        supplierTestSignIn($supplier);
        $this->get(route('supplier.restricted'))
            ->assertInertia(fn (Assert $page) => $page->where('verification_url', route('supplier.kyc.create', absolute: false)));
        $this->get(route('supplier.kyc.create'))->assertOk();

        $supplier->forceFill(['status' => SupplierStatus::Closed])->save();
        $this->get(route('supplier.kyc.create'))->assertRedirect(route('supplier.restricted'));
    });
});

it('has a vendor replace a password staff set before anything, unless the account is closed', function () {
    $supplier = Supplier::factory()->create(['status' => SupplierStatus::Suspended, 'must_change_password' => true]);

    supplierTestSignIn($supplier);
    $this->get(route('supplier.dashboard'))->assertRedirect(route('supplier.security.edit'));
    $this->get(route('supplier.security.edit'))->assertOk();

    $supplier->forceFill(['status' => SupplierStatus::Closed])->save();
    $this->get(route('supplier.security.edit'))->assertRedirect(route('supplier.restricted'));
});
