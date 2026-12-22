<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Admin\DashboardAccessController;
use App\Http\Middleware\HandleInertiaRequests;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * An authorised administrator opening a partner's or a Supplier's own
 * dashboard. The link is signed, expires and is bound to the administrator it
 * was made for; the route is still gated by policy on every request.
 */

/** The headers a Banij screen sends with each request. */
function dashboardAccessInertiaHeaders(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ];
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);
});

describe('a partner', function () {
    it('is offered the link on the account screen', function () {
        $account = testBusinessAccount();

        $this->actingAs($this->superAdmin)
            ->get(route('admin.accounts.show', $account->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard_url', fn ($url) => str_contains($url, 'open-dashboard') && str_contains($url, 'signature='))
                ->where('can.complete_manually', false),
            );
    });

    it('opens the owner’s dashboard and remembers the way back', function () {
        $account = testBusinessAccount();
        $url = DashboardAccessController::partnerLink($account, $this->superAdmin);

        $this->actingAs($this->superAdmin)
            ->get($url)
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($account->owner);
        expect(session('impersonation.admin_id'))->toBe($this->superAdmin->id);
        expect(DB::table('audit_logs')->where('action', 'account.dashboard_opened')->where('actor_id', $this->superAdmin->id)->exists())->toBeTrue();
    });

    it('puts the administrator back when the visit ends', function () {
        $account = testBusinessAccount();

        $this->actingAs($account->owner)
            ->withSession([
                'impersonation.admin_id' => $this->superAdmin->id,
                'impersonation.account' => $account->public_id,
            ])
            ->post(route('impersonation.stop'))
            ->assertRedirect(route('admin.accounts.show', $account->public_id));

        $this->assertAuthenticatedAs($this->superAdmin);
        expect(session()->has('impersonation.admin_id'))->toBeFalse();
    });

    it('explains an admin page reached during the visit and offers the way back to it (owner, 2026-12-22)', function () {
        // The visit runs in another tab, but the browser has one sign-in: the
        // admin tab is now the partner. "You don't have access" with a Back
        // that led into the same refusal was all it used to say.
        $account = testBusinessAccount();
        $visit = [
            'impersonation.admin_id' => $this->superAdmin->id,
            'impersonation.account' => $account->public_id,
        ];

        $popUp = $this->actingAs($account->owner)
            ->withSession($visit)
            ->withHeaders(dashboardAccessInertiaHeaders())
            ->get('/admin/accounts');

        $popUp->assertForbidden()
            ->assertJsonPath('banijError.kind', 'viewing_as_partner')
            ->assertJsonPath('banijError.action.key', 'return_to_admin')
            ->assertJsonPath('banijError.action.method', 'post')
            ->assertJsonPath('banijError.action.href', route('impersonation.stop', ['to' => '/admin/accounts']));
        expect($popUp->json('banijError.reason'))->toContain($account->owner->name);

        // Opened directly: the same, as a page, never kept by the browser.
        $page = $this->flushHeaders()->actingAs($account->owner)->withSession($visit)->get('/admin/accounts');

        $page->assertForbidden()
            ->assertSee('Return to Admin')
            ->assertSee('<form method="post" action="'.e(route('impersonation.stop', ['to' => '/admin/accounts'])).'"', false)
            ->assertSee('href="'.route('dashboard').'"', false)
            ->assertSee("Partner's Dashboard");
        expect($page->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('refuses an admin page to a partner who is not in a visit as before', function () {
        $account = testBusinessAccount();

        $this->actingAs($account->owner)
            ->withHeaders(dashboardAccessInertiaHeaders())
            ->get('/admin/accounts')
            ->assertForbidden()
            ->assertJsonPath('banijError.kind', 'permission');
    });

    it('brings the administrator to the admin page they were opening, and only to an admin page', function () {
        $account = testBusinessAccount();
        $visit = [
            'impersonation.admin_id' => $this->superAdmin->id,
            'impersonation.account' => $account->public_id,
        ];

        $this->actingAs($account->owner)->withSession($visit)
            ->post(route('impersonation.stop', ['to' => '/admin/orders']))
            ->assertRedirect('/admin/orders');
        $this->assertAuthenticatedAs($this->superAdmin);

        foreach (['https://evil.example/admin', '//evil.example/admin', '/dashboard', '/admin/../dashboard', '/administrator'] as $to) {
            $this->actingAs($account->owner)->withSession($visit)
                ->post(route('impersonation.stop', ['to' => $to]))
                ->assertRedirect(route('admin.accounts.show', $account->public_id));
        }
    });

    it('leaves the owner\'s sign-in settings closed to the administrator', function () {
        // The administrator confirmed a password a moment ago, but their own.
        // Taking it for the owner's would let them add a passkey of theirs to
        // the owner's account and come back with it whenever they liked.
        $account = testBusinessAccount();

        $this->actingAs($this->superAdmin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(DashboardAccessController::partnerLink($account, $this->superAdmin))
            ->assertRedirect(route('dashboard'));

        $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
        $this->getJson(route('passkey.registration-options'))->assertStatus(423);
        $this->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));
    });

    it('does not let the administrator move the owner\'s email address from there', function () {
        $account = testBusinessAccount();
        $email = $account->owner->email;

        $this->actingAs($this->superAdmin)->get(DashboardAccessController::partnerLink($account, $this->superAdmin));

        $this->patch(route('profile.update'), ['name' => 'Rahim Uddin', 'email' => 'mine@example.com'])->assertSessionHasErrors('email');
        expect($account->owner->refresh()->email)->toBe($email);

        // The rest of the profile is still theirs to help with.
        $this->patch(route('profile.update'), ['name' => 'Rahim Uddin', 'email' => $email])->assertSessionHasNoErrors();
        expect($account->owner->refresh()->name)->toBe('Rahim Uddin');
    });

    it('gives the administrator no confirmed password on the way back', function () {
        // Nor the other way round: whatever was confirmed during the visit does
        // not open the administrator's own sensitive actions.
        $account = testBusinessAccount();

        $this->actingAs($account->owner)
            ->withSession([
                'impersonation.admin_id' => $this->superAdmin->id,
                'impersonation.account' => $account->public_id,
                'auth.password_confirmed_at' => time(),
            ])
            ->post(route('impersonation.stop'));

        $this->assertAuthenticatedAs($this->superAdmin);
        expect(session()->has('auth.password_confirmed_at'))->toBeFalse();
    });

    it('cannot be ended by someone who is not in a visit', function () {
        $account = testBusinessAccount();

        $this->actingAs($account->owner)
            ->post(route('impersonation.stop'))
            ->assertForbidden();
    });

    it('does not work from an unsigned or altered link', function () {
        $account = testBusinessAccount();
        $url = DashboardAccessController::partnerLink($account, $this->superAdmin);

        $this->actingAs($this->superAdmin)
            ->get(route('admin.accounts.open-dashboard', $account->public_id))
            ->assertForbidden();

        $this->actingAs($this->superAdmin)
            ->get($url.'0')
            ->assertForbidden();
    });

    it('does not work for anyone but the administrator it was made for', function () {
        $account = testBusinessAccount();
        $other = testPlatformStaff(PlatformRole::Admin);
        $url = DashboardAccessController::partnerLink($account, $this->superAdmin);

        $this->actingAs($other)->get($url)->assertForbidden();
    });

    it('is refused to staff without the sensitive-data permission', function () {
        $account = testBusinessAccount();
        $staff = testPlatformStaff(PlatformRole::ContentManager);

        expect($staff->can('account.view_sensitive_data'))->toBeFalse();

        $this->actingAs($staff)
            ->get(DashboardAccessController::partnerLink($account, $staff))
            ->assertForbidden();

        $this->assertAuthenticatedAs($staff);
    });
});

describe('a supplier', function () {
    it('opens the portal beside the administrator’s own session', function () {
        $supplier = Supplier::factory()->create();
        $url = DashboardAccessController::supplierLink($supplier, $this->superAdmin);

        $this->actingAs($this->superAdmin)
            ->get($url)
            ->assertRedirect(route('supplier.dashboard'));

        // Two guards, two identities: the administrator is not swapped out.
        $this->assertAuthenticatedAs($this->superAdmin, 'web');
        $this->assertAuthenticatedAs($supplier, 'supplier');
        expect(DB::table('audit_logs')->where('action', 'supplier.dashboard_opened')->exists())->toBeTrue();
    });

    it('is refused to staff without the sensitive-data permission', function () {
        $supplier = Supplier::factory()->create();
        $staff = testPlatformStaff(PlatformRole::ContentManager);

        $this->actingAs($staff)
            ->get(DashboardAccessController::supplierLink($supplier, $staff))
            ->assertForbidden();

        $this->assertGuest('supplier');
    });

    it('ends the visit without touching the administrator', function () {
        $supplier = Supplier::factory()->create();

        $this->actingAs($this->superAdmin)
            ->actingAs($supplier, 'supplier')
            ->withSession([
                'impersonation.supplier_by' => $this->superAdmin->id,
                'impersonation.supplier' => $supplier->public_id,
            ])
            ->post(route('impersonation.stop'))
            ->assertRedirect(route('admin.suppliers.show', $supplier->public_id));

        $this->assertGuest('supplier');
        $this->assertAuthenticatedAs($this->superAdmin, 'web');
    });
});
