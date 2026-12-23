<?php

use App\Domain\Access\Enums\PlatformRole;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The permission-filtered settings hub (commit-order item 4).
 *
 * A navigational wrapper: every card comes from a permission the target
 * screen already requires, so this mirrors the same "never shows a door the
 * viewer could not otherwise open" invariant {@see AdminDashboardTest}
 * covers for the dashboard's cards.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('redirects a guest to the login page', function () {
    $this->get(route('admin.settings'))->assertRedirect(route('admin.login'));
});

it('shows only the Money section, and only the items payment.view unlocks, to a Payment Manager', function () {
    $staff = testPlatformStaff(PlatformRole::PaymentManager);

    $this->actingAs($staff)
        ->get(route('admin.settings'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/settings/index')
            ->has('sections', 1)
            ->where('sections.0.key', 'money')
            ->has('sections.0.items', 2)
            ->where('sections.0.items.0.key', 'billing_rules')
            ->where('sections.0.items.0.href', route('admin.billing.index'))
            // Gateways and their keys are one card: Payments.
            ->where('sections.0.items.1.key', 'payments')
            ->where('sections.0.items.1.href', route('admin.gateways.switches')),
        );
});

it('shows both wallet-and-withdrawal-gated items to a Withdrawal Approver, and nothing payment-view-only needs', function () {
    $staff = testPlatformStaff(PlatformRole::WithdrawalApprover);

    $this->actingAs($staff)
        ->get(route('admin.settings'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/settings/index')
            ->has('sections', 1)
            ->where('sections.0.key', 'money')
            ->has('sections.0.items', 2)
            ->where('sections.0.items.0.key', 'deposit_rules')
            ->where('sections.0.items.1.key', 'withdrawal_limits')
            ->where('sections.0.items.1.href', route('admin.withdrawal-limits.index')),
        );
});

it('shows only the sms item, never branding, to an SMS Manager', function () {
    $staff = testPlatformStaff(PlatformRole::SmsManager);

    $this->actingAs($staff)
        ->get(route('admin.settings'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/settings/index')
            ->has('sections', 1)
            ->where('sections.0.key', 'communication')
            ->has('sections.0.items', 1)
            ->where('sections.0.items.0.key', 'sms'),
        );
});

it('shows the storage item under its own integrations section to a System Administrator', function () {
    // System::ManageSettings is also granted to this role, so company details
    // and branding (communication) show too -- the assertion here is only that
    // integrations/storage exists and needs nothing else to appear.
    $staff = testPlatformStaff(PlatformRole::SystemAdministrator);

    $this->actingAs($staff)
        ->get(route('admin.settings'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/settings/index')
            ->has('sections', 3)
            ->where('sections.0.key', 'platform')
            ->has('sections.0.items', 1)
            ->where('sections.0.items.0.key', 'activity_log_retention')
            ->where('sections.1.key', 'communication')
            ->has('sections.1.items', 2)
            ->where('sections.1.items.0.key', 'company_profile')
            ->where('sections.1.items.0.href', route('admin.company-profile.edit'))
            ->where('sections.1.items.1.key', 'branding')
            ->where('sections.2.key', 'integrations')
            ->has('sections.2.items', 1)
            ->where('sections.2.items.0.key', 'storage')
            ->where('sections.2.items.0.href', route('admin.storage-settings.index')),
        );
});

it('shows account verification only to a role holding account.manage_settings', function () {
    $admin = testPlatformStaff(PlatformRole::Admin);

    $response = $this->actingAs($admin)->get(route('admin.settings'))->assertOk();

    $sections = $response->viewData('page')['props']['sections'];
    $platform = collect($sections)->firstWhere('key', 'platform');
    $item = collect($platform['items'])->firstWhere('key', 'account_verification_settings');

    expect($item)->not->toBeNull()
        ->and($item['href'])->toBe(route('admin.account-verification-settings.index'));

    // PackageManager holds account.view but not account.manage_settings --
    // confirms this is its own, narrower permission rather than inherited.
    $packageManager = testPlatformStaff(PlatformRole::PackageManager);

    $response = $this->actingAs($packageManager)->get(route('admin.settings'))->assertOk();

    $sections = $response->viewData('page')['props']['sections'];
    $platform = collect($sections)->firstWhere('key', 'platform');
    $item = $platform === null ? null : collect($platform['items'])->firstWhere('key', 'account_verification_settings');

    expect($item)->toBeNull();
});

it('shows an empty hub to a role holding none of the covered settings permissions', function () {
    $staff = testPlatformStaff(PlatformRole::SeoManager);

    $this->actingAs($staff)
        ->get(route('admin.settings'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/settings/index')
            ->where('sections', []),
        );
});

it('shows every section and every item to a Super Admin', function () {
    $staff = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->actingAs($staff)
        ->get(route('admin.settings'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/settings/index')
            ->has('sections', 4)
            ->has('sections.0.items', 6)
            // KYC settings (D111), Wholesale order settings (D116) and Package coupons (D118) join the platform policy items.
            ->has('sections.1.items', 11)
            ->where('sections.1.items.1.key', 'storefront_policies')
            ->where('sections.1.items.2.key', 'wholesale_order_settings')
            ->where('sections.1.items.5.key', 'package_coupons')
            ->has('sections.2.items', 3)
            ->where('sections.3.key', 'integrations')
            ->has('sections.3.items', 4)
            ->where('sections.3.items.0.key', 'marketing_tracking')
            ->where('sections.3.items.1.key', 'storage')
            ->where('sections.3.items.1.href', route('admin.storage-settings.index'))
            ->where('sections.3.items.2.key', 'backups')
            ->where('sections.3.items.2.href', route('admin.backups.index'))
            ->where('sections.3.items.3.key', 'couriers')
            ->where('sections.3.items.3.href', route('admin.courier.index')),
        );
});

it('shows only the Couriers item, under integrations, to a Courier Manager', function () {
    $staff = testPlatformStaff(PlatformRole::CourierManager);

    $this->actingAs($staff)
        ->get(route('admin.settings'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/settings/index')
            // Under integrations, Couriers alone (other sections may hold its other cards).
            ->where('sections', fn ($sections) => collect(collect($sections)->firstWhere('key', 'integrations')['items'])
                ->pluck('href')->all() === [route('admin.courier.index')]),
        );
});

it('does not show the Couriers item to someone without courier.manage_integrations', function () {
    $staff = testPlatformStaff(PlatformRole::SmsManager);

    $response = $this->actingAs($staff)->get(route('admin.settings'))->assertOk();

    $keys = collect($response->viewData('page')['props']['sections'])->flatMap(fn ($section) => collect($section['items'])->pluck('key'));

    expect($keys->contains('couriers'))->toBeFalse();
});
