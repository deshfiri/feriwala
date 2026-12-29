<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\EraseAccount;
use App\Domain\Supplier\Actions\SetSupplierPasswordByStaff;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPasskey;
use App\Http\Controllers\Admin\DashboardAccessController;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\SoftwarePasskey;

/*
 * A Vendor's passkeys (D69). Vendors sign in on the same screen as everybody
 * else, so its passkey button has to work for them: they keep their own
 * passkeys on their Security page, behind their own password, and nothing here
 * ever meets a Partner's or staff's.
 */

beforeEach(function () {
    $this->supplier = Supplier::factory()->create();
    $this->passkey = new SoftwarePasskey;
});

/**
 * Sign in as a Vendor with the password, which also confirms it.
 */
function supplierPasskeySignIn(Supplier $supplier): void
{
    test()->post(route('supplier.login.store'), ['email' => $supplier->email, 'password' => 'password'])
        ->assertSessionHasNoErrors();
}

/**
 * Add a passkey from the Security page of whoever is signed in.
 */
function supplierPasskeyAdd(SoftwarePasskey $passkey, string $name = 'Laptop'): TestResponse
{
    $options = test()->getJson(route('supplier.passkey.registration-options'))->assertOk()->json('options');

    return test()->postJson(route('supplier.passkey.store'), [
        'name' => $name,
        'credential' => $passkey->register($options),
    ]);
}

/**
 * Press "Sign in with a passkey" on a sign-in page: '' is the Partner's.
 */
function supplierPasskeyUse(SoftwarePasskey $passkey, string $page = 'supplier.'): TestResponse
{
    $options = test()->getJson(route("{$page}passkey.login-options"))->assertOk()->json('options');

    return test()->postJson(route("{$page}passkey.login"), ['credential' => $passkey->sign($options)]);
}

it('signs a Vendor in with the passkey they added', function () {
    supplierPasskeySignIn($this->supplier);
    supplierPasskeyAdd($this->passkey)->assertOk()->assertJson(['name' => 'Laptop']);
    $this->post(route('supplier.logout'));
    $this->assertGuest('supplier');

    supplierPasskeyUse($this->passkey)
        ->assertOk()
        ->assertJson(['redirect' => route('supplier.dashboard')]);

    $this->assertAuthenticatedAs($this->supplier, 'supplier');
    $this->assertGuest('web');
    expect(SupplierPasskey::query()->sole()->last_used_at)->not->toBeNull();
});

it('keeps Vendors\' passkeys and everybody else\'s apart', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    supplierPasskeySignIn($this->supplier);
    supplierPasskeyAdd($this->passkey)->assertOk();
    $this->post(route('supplier.logout'));

    // A Vendor's passkey is unknown on both of the other pages.
    foreach (['', 'admin.'] as $page) {
        supplierPasskeyUse($this->passkey, $page)->assertUnprocessable()->assertJsonValidationErrors('credential');
    }

    // And a Partner's is unknown on the Vendor's.
    $partner = User::factory()->withBusinessAccount(fn ($account) => $account->active())->create();
    $theirs = new SoftwarePasskey;
    $this->actingAs($partner, 'web')->withSession(['auth.password_confirmed_at' => time()]);
    $options = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    $this->postJson(route('passkey.store'), ['name' => 'Phone', 'credential' => $theirs->register($options)])->assertOk();

    supplierPasskeyUse($theirs)->assertUnprocessable()->assertJsonValidationErrors('credential');

    $this->assertGuest('supplier');
});

it('signs a closed Vendor in to the screen that says so, as the right password does (D148)', function () {
    supplierPasskeySignIn($this->supplier);
    supplierPasskeyAdd($this->passkey)->assertOk();
    $this->post(route('supplier.logout'));

    $this->supplier->forceFill(['status' => SupplierStatus::Closed])->saveQuietly();

    supplierPasskeyUse($this->passkey)->assertOk();
    $this->app['auth']->forgetGuards();

    $this->get(route('supplier.dashboard'))->assertRedirect(route('supplier.restricted'));
});

describe('the Security page', function () {
    it('lists the Vendor\'s own passkeys', function () {
        supplierPasskeySignIn($this->supplier);
        supplierPasskeyAdd($this->passkey, 'Shop laptop')->assertOk();

        $this->get(route('supplier.security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('supplier/security')
                ->where('canManagePasskeys', true)
                ->has('passkeys', 1)
                ->where('passkeys.0.name', 'Shop laptop'),
            );
    });

    it('removes a passkey, and only one of their own', function () {
        $other = Supplier::factory()->create();
        $theirs = SupplierPasskey::query()->forceCreate([
            'supplier_id' => $other->id, 'name' => 'Phone', 'credential_id' => 'theirs', 'credential' => [],
        ]);

        supplierPasskeySignIn($this->supplier);
        supplierPasskeyAdd($this->passkey)->assertOk();
        $mine = $this->supplier->passkeys()->sole();

        $this->delete(route('supplier.passkey.destroy', $theirs->id))->assertNotFound();
        $this->delete(route('supplier.passkey.destroy', $mine->id))->assertRedirect();

        expect(SupplierPasskey::query()->pluck('id')->all())->toBe([$theirs->id]);
    });

    it('asks for the password again once it was given too long ago', function () {
        supplierPasskeySignIn($this->supplier);
        $this->get(route('supplier.security.edit'))->assertOk();

        $this->travel(4)->hours();

        $this->get(route('supplier.security.edit'))->assertRedirect(route('supplier.password.confirm'));
        $this->getJson(route('supplier.passkey.registration-options'))->assertStatus(423);

        $this->get(route('supplier.password.confirm'))->assertInertia(fn (Assert $page) => $page
            ->component('auth/confirm-password')
            ->where('portal', 'supplier'),
        );

        $this->post(route('supplier.password.confirm.store'), ['password' => 'not-it'])->assertSessionHasErrors('password');
        $this->get(route('supplier.security.edit'))->assertRedirect(route('supplier.password.confirm'));

        $this->post(route('supplier.password.confirm.store'), ['password' => 'password'])
            ->assertRedirect(route('supplier.security.edit'));
        $this->get(route('supplier.security.edit'))->assertOk();
    });

    it('keeps the list closed until the password is given', function () {
        supplierPasskeySignIn($this->supplier);
        supplierPasskeyAdd($this->passkey)->assertOk();
        $mine = $this->supplier->passkeys()->sole();

        $this->travel(4)->hours();

        $this->delete(route('supplier.passkey.destroy', $mine->id))->assertRedirect(route('supplier.password.confirm'));
        expect(SupplierPasskey::query()->whereKey($mine->id)->exists())->toBeTrue();
    });

    it('answers a wrong password, or none, in the words everybody gets', function (string $given, string $locale) {
        app()->setLocale($locale);
        $partner = User::factory()->withBusinessAccount(fn ($account) => $account->active())->create(['locale' => $locale]);
        $this->supplier->forceFill(['locale' => $locale])->save();

        $answer = fn (string $route) => $this->post(route($route), ['password' => $given])
            ->assertSessionHasErrors('password')
            ->getSession()->get('errors')->first('password');

        $this->actingAs($partner, 'web');
        $theirs = $answer('password.confirm.store');
        $this->actingAs($this->supplier, 'supplier');

        expect($answer('supplier.password.confirm.store'))->toBe($theirs)->toBe(__('auth.password', locale: $locale));
    })->with(['wrong' => 'not-it', 'empty' => ''])->with(['en', 'bn']);

    it('lets nobody guess the password there, or in the form that changes it', function (string $method, string $route, string $field) {
        $this->actingAs($this->supplier, 'supplier');
        $guess = fn () => $this->{$method}(route($route), [$field => 'not-it']);

        foreach (range(1, 6) as $ignored) {
            $guess()->assertSessionHasErrors($field);
        }

        $guess()->assertTooManyRequests();
    })->with([
        'confirming it' => ['post', 'supplier.password.confirm.store', 'password'],
        'changing it' => ['put', 'supplier.security.password.update', 'current_password'],
    ]);

    it('takes a passkey instead of the password', function () {
        supplierPasskeySignIn($this->supplier);
        supplierPasskeyAdd($this->passkey)->assertOk();
        $this->travel(4)->hours();

        $options = $this->getJson(route('supplier.passkey.confirm-options'))->assertOk()->json('options');
        $this->postJson(route('supplier.passkey.confirm'), ['credential' => $this->passkey->sign($options)])
            ->assertOk()
            ->assertJson(['redirect' => route('supplier.security.edit')]);

        $this->get(route('supplier.security.edit'))->assertOk();
    });

    it('does not take another Vendor\'s passkey instead', function () {
        $other = Supplier::factory()->create();
        supplierPasskeySignIn($other);
        supplierPasskeyAdd($this->passkey)->assertOk();
        $this->post(route('supplier.logout'));

        supplierPasskeySignIn($this->supplier);
        $this->travel(4)->hours();

        $options = $this->getJson(route('supplier.passkey.confirm-options'))->assertOk()->json('options');
        $this->postJson(route('supplier.passkey.confirm'), ['credential' => $this->passkey->sign($options)])
            ->assertUnprocessable();

        $this->get(route('supplier.security.edit'))->assertRedirect(route('supplier.password.confirm'));
    });

    it('is closed to staff looking at the Vendor\'s panel', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);

        // Staff who confirmed their own password a moment ago.
        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(DashboardAccessController::supplierLink($this->supplier, $admin))
            ->assertRedirect(route('supplier.dashboard'));
        $this->assertAuthenticatedAs($this->supplier, 'supplier');

        $this->get(route('supplier.security.edit'))->assertRedirect(route('supplier.password.confirm'));
        $this->getJson(route('supplier.passkey.registration-options'))->assertStatus(423);
        $this->postJson(route('supplier.passkey.store'), [])->assertStatus(423);
    });

    it('does not take one Vendor\'s password for another\'s', function () {
        // One browser: a Vendor signs in, then staff open another Vendor's panel.
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);
        $other = Supplier::factory()->create();

        supplierPasskeySignIn($this->supplier);
        $this->get(route('supplier.security.edit'))->assertOk();

        $this->actingAs($admin, 'web')
            ->get(DashboardAccessController::supplierLink($other, $admin))
            ->assertRedirect(route('supplier.dashboard'));
        $this->assertAuthenticatedAs($other, 'supplier');

        $this->get(route('supplier.security.edit'))->assertRedirect(route('supplier.password.confirm'));
    });

    it('offers no passkeys until a password staff set has been replaced', function () {
        $this->supplier->forceFill(['must_change_password' => true])->save();
        supplierPasskeySignIn($this->supplier);

        // Straight to the form: the password was given a moment ago.
        $this->get(route('supplier.security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('must_change_password', true)->where('canManagePasskeys', false));
    });

    it('takes a Vendor who owes a new password straight to that form', function () {
        // The browser remembered them, so nothing was confirmed today. The form
        // asks for the old password itself; a page before it that did the same
        // would be one they could neither answer nor leave.
        $this->supplier->forceFill(['must_change_password' => true])->save();
        $this->actingAs($this->supplier, 'supplier');

        $this->get(route('supplier.dashboard'))->assertRedirect(route('supplier.security.edit'));
        $this->get(route('supplier.security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canManagePasskeys', false)->where('passkeys', []));
    });

    it('asks again once the password has changed somewhere else', function () {
        // Whoever knew the old one must not leave a passkey behind.
        supplierPasskeySignIn($this->supplier);
        $this->get(route('supplier.security.edit'))->assertOk();

        $this->supplier->forceFill(['password' => 'chosen-in-another-browser'])->save();
        auth()->forgetGuards();

        $this->get(route('supplier.security.edit'))->assertRedirect(route('supplier.password.confirm'));
        $this->getJson(route('supplier.passkey.registration-options'))->assertStatus(423);
    });

    it('does not ask the Vendor who just changed it', function () {
        supplierPasskeySignIn($this->supplier);

        $this->put(route('supplier.security.password.update'), [
            'current_password' => 'password',
            'password' => testStrongPassword(),
            'password_confirmation' => testStrongPassword(),
        ])->assertSessionHasNoErrors();

        $this->get(route('supplier.security.edit'))->assertOk();
    });

    it('goes straight on when the password was given a moment ago', function () {
        supplierPasskeySignIn($this->supplier);

        $this->get(route('supplier.password.confirm'))->assertRedirect(route('supplier.security.edit'));
    });

    it('forgets what a Vendor typed in staff\'s browser before and after a visit', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);

        // The Vendor signs in beside the member of staff, who then opens their panel.
        supplierPasskeySignIn($this->supplier);
        $this->actingAs($admin, 'web')->get(DashboardAccessController::supplierLink($this->supplier, $admin));
        $this->get(route('supplier.security.edit'))->assertRedirect(route('supplier.password.confirm'));

        // And types the password during the visit, before staff leave and come back.
        $this->post(route('supplier.password.confirm.store'), ['password' => 'password']);
        $this->post(route('impersonation.stop'));
        $this->actingAs($admin, 'web')->get(DashboardAccessController::supplierLink($this->supplier, $admin));
        $this->get(route('supplier.security.edit'))->assertRedirect(route('supplier.password.confirm'));
    });

    it('does not count a Partner\'s tries against the Vendor with the same number', function () {
        $partner = User::factory()->create(['id' => 900_001]);
        $vendor = Supplier::factory()->create(['id' => 900_001]);

        foreach (range(1, 7) as $ignored) {
            $this->actingAs($partner, 'web')->put(route('user-password.update'), []);
        }

        $this->actingAs($vendor, 'supplier')
            ->post(route('supplier.password.confirm.store'), ['password' => 'password'])
            ->assertRedirect(route('supplier.security.edit'));
    });
});

it('ends the passkeys of a Vendor whose password staff set', function () {
    // The account may be changing hands; the last holder must not walk back in.
    $this->seed(RolesAndPermissionsSeeder::class);
    supplierPasskeySignIn($this->supplier);
    supplierPasskeyAdd($this->passkey)->assertOk();
    $this->post(route('supplier.logout'));

    app(SetSupplierPasswordByStaff::class)->handle(
        testPlatformStaff(PlatformRole::SuperAdmin), $this->supplier, testStrongPassword(), true, 'The shop has a new owner.',
    );

    supplierPasskeyUse($this->passkey)->assertUnprocessable();
    $this->assertGuest('supplier');
});

it('names the passkey as the Vendor\'s, for somebody who also has a Partner account', function () {
    supplierPasskeySignIn($this->supplier);

    $this->getJson(route('supplier.passkey.registration-options'))
        ->assertJsonPath('options.user.name', "{$this->supplier->email} (Vendor)")
        ->assertJsonPath('options.user.displayName', $this->supplier->business_name);
});

it('wipes the passkeys of an erased Vendor', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->supplier->passkeys()->create(['name' => 'Laptop', 'credential_id' => 'mine', 'credential' => []]);

    expect(app(EraseAccount::class)->preview($this->supplier)->deleted)->toHaveKey('supplier_passkeys', 1);
});
