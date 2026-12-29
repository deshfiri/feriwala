<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\CloseAccount;
use App\Domain\Account\Actions\ReopenAccount;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Supplier\Actions\DeactivateSupplier;
use App\Domain\Supplier\Actions\ReopenSupplier;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Notifications\Account\AccountClosed;
use App\Notifications\Account\AccountReopened;
use App\Notifications\Supplier\SupplierReopened;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Closing a partner's or vendor's account and opening it again (D148). Nothing
 * is deleted, every service to it stops, and only staff allowed to bring it back do.
 */

beforeEach(function () {
    Notification::fake();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = testPlatformStaff(PlatformRole::Admin);
});

function closureTestMobileLogin(User $user): TestResponse
{
    return test()->postJson(route('mobile.v1.auth.login'), [
        'email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel 8',
    ]);
}

/**
 * Every row of every table, but for when it was last touched.
 *
 * @return array<string, list<string>>
 */
function closureTestEverything(): array
{
    return collect(Schema::getTables(schema: Schema::getCurrentSchemaName()))->pluck('name')->sort()->mapWithKeys(fn (string $table) => [
        $table => DB::table($table)->get()->map(fn (object $row) => json_encode(collect((array) $row)->except('updated_at')))->sort()->values()->all(),
    ])->all();
}

/**
 * The tables that are not as they were.
 *
 * @param  array<string, list<string>>  $before
 * @return list<string>
 */
function closureTestChanged(array $before): array
{
    return array_keys(array_filter(closureTestEverything(), fn (array $rows, string $table) => $rows !== $before[$table], ARRAY_FILTER_USE_BOTH));
}

describe('a partner', function () {
    beforeEach(function () {
        $this->account = testBusinessAccount(AccountStatus::Active);
    });

    it('is closed with a reason they are never shown, and told', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.accounts.close', $this->account), ['reason' => 'Fraud ring.', 'feedback' => 'Closed as you asked.'])
            ->assertSessionHasNoErrors();

        $entry = AuditLog::query()->where('action', 'account.closed')->sole();

        expect($this->account->refresh()->status)->toBe(AccountStatus::Closed)
            ->and($entry->reason)->toBe('Fraud ring.')
            ->and($entry->is_sensitive)->toBeTrue()
            ->and($entry->before['status'])->toBe('active');

        Notification::assertSentTo($this->account->owner, AccountClosed::class, function (AccountClosed $notice) {
            $said = json_encode([$notice->toArray($this->account->owner), $notice->toMail($this->account->owner)->toArray()]);

            return str_contains($said, 'Closed as you asked.') && ! str_contains($said, 'Fraud ring.');
        });
    });

    it('goes back, on reopening, to the status it was closed from', function (AccountStatus $before) {
        $account = testBusinessAccount($before);
        app(CloseAccount::class)->handle($account, $this->admin->id, 'Requested.');

        $this->actingAs($this->admin)
            ->post(route('admin.accounts.reopen', $account), ['reason' => 'Asked to come back.'])
            ->assertSessionHasNoErrors();

        expect($account->refresh()->status)->toBe($before)
            ->and($account->statusHistory()->count())->toBeGreaterThanOrEqual(2)
            ->and(AuditLog::query()->where('action', 'account.reopened')->sole()->after['status'])->toBe($before->value);
        Notification::assertSentTo($account->owner, AccountReopened::class);
    })->with([AccountStatus::Active, AccountStatus::Suspended, AccountStatus::KycPending, AccountStatus::PackageExpired]);

    it('needs a reason, both ways', function () {
        $this->actingAs($this->admin)->post(route('admin.accounts.close', $this->account), [])->assertSessionHasErrors('reason');
        expect($this->account->refresh()->status)->toBe(AccountStatus::Active);

        app(CloseAccount::class)->handle($this->account, $this->admin->id, 'Requested.');
        $this->post(route('admin.accounts.reopen', $this->account), [])->assertSessionHasErrors('reason');
        expect($this->account->refresh()->status)->toBe(AccountStatus::Closed);
    });

    it('is closed once and reopened once', function () {
        app(CloseAccount::class)->handle($this->account, $this->admin->id, 'Requested.');
        $this->actingAs($this->admin)->post(route('admin.accounts.close', $this->account), ['reason' => 'Again.'])->assertSessionHasErrors('reason');

        app(ReopenAccount::class)->handle($this->account, $this->admin->id, 'Back.');
        $this->post(route('admin.accounts.reopen', $this->account), ['reason' => 'Again.'])->assertSessionHasErrors('reason');
    });

    it('is brought back by nothing but reopening', function () {
        app(CloseAccount::class)->handle($this->account, $this->admin->id, 'Requested.');

        expect(fn () => $this->account->refresh()->transitionTo(AccountStatus::Active))->toThrow(IllegalStateTransition::class)
            ->and(fn () => testBusinessAccount(AccountStatus::Active)->reopenTo(AccountStatus::Suspended))->toThrow(IllegalStateTransition::class);
    });

    it('is offered each to those allowed it alone, never to its own members', function () {
        $closer = User::factory()->staff()->create();
        $closer->givePermissionTo(['account.view', 'account.deactivate']);

        $this->actingAs($closer)->get(route('admin.accounts.show', $this->account))
            ->assertInertia(fn (Assert $page) => $page->where('can.close', true)->where('can.reopen', false));
        $this->post(route('admin.accounts.close', $this->account), ['reason' => 'Requested.'])->assertSessionHasNoErrors();

        // Closing is not undoing: that is a permission of its own.
        $this->post(route('admin.accounts.reopen', $this->account), ['reason' => 'Oops.'])->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.accounts.show', $this->account))
            ->assertInertia(fn (Assert $page) => $page->where('can.close', false)->where('can.reopen', true));

        $this->account->owner->givePermissionTo(['account.deactivate', 'account.reopen']);
        expect($this->account->owner->can('reopen', $this->account->refresh()))->toBeFalse()
            ->and($this->account->owner->can('close', $this->account))->toBeFalse();
    });

    it('loses nothing it had, and is after reopening exactly as it was before', function () {
        $account = websiteTestAccount();
        Website::factory()->forAccount($account)->create(['status' => WebsiteStatus::Active]);
        $before = closureTestEverything();

        app(CloseAccount::class)->handle($account, $this->admin->id, 'Requested.');
        expect(closureTestChanged($before))->toBe(['audit_logs', 'business_account_status_history', 'business_accounts']);

        app(ReopenAccount::class)->handle($account->refresh(), $this->admin->id, 'Back.');
        expect(closureTestChanged($before))->toBe(['audit_logs', 'business_account_status_history']);
    });

    it('is signed out of the app and cannot sign in to it until reopened', function () {
        $owner = $this->account->owner;
        $token = closureTestMobileLogin($owner)->assertOk()->json('token');

        app(CloseAccount::class)->handle($this->account, $this->admin->id, 'Requested.');
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson(route('mobile.v1.auth.me'))
            ->assertForbidden()->assertJsonPath('code', 'account_unavailable');
        closureTestMobileLogin($owner)->assertForbidden()->assertJsonPath('code', 'account_unavailable');
        expect($owner->tokens()->count())->toBe(0);

        app(ReopenAccount::class)->handle($this->account, $this->admin->id, 'Back.');
        closureTestMobileLogin($owner)->assertOk();
    });
});

it('stops the partner\'s website, and starts it again on reopening', function () {
    $account = websiteTestAccount();
    $website = Website::factory()->forAccount($account)->create(['status' => WebsiteStatus::Active]);
    [$credential, $secret] = storefrontCredential($website);
    storefrontCall($credential, $secret, 'products')->assertOk();

    app(CloseAccount::class)->handle($account, $this->admin->id, 'Requested.');

    foreach (['connection', 'products'] as $path) {
        storefrontCall($credential, $secret, $path)->assertForbidden()->assertJsonPath('error.code', 'website_unavailable');
    }
    expect($website->refresh()->acceptsSync())->toBeFalse()
        ->and(Website::query()->ofOpenAccounts()->whereKey($website->id)->exists())->toBeFalse()
        ->and($website->status)->toBe(WebsiteStatus::Active);

    app(ReopenAccount::class)->handle($account->refresh(), $this->admin->id, 'Back.');
    storefrontCall($credential, $secret, 'products')->assertOk();
    expect($website->refresh()->acceptsSync())->toBeTrue();
});

describe('a vendor', function () {
    it('goes back, on reopening, to the status it was closed from', function (SupplierStatus $before) {
        $supplier = Supplier::factory()->create(['status' => $before]);
        app(DeactivateSupplier::class)->handle($supplier, $this->admin->id, 'Requested.');

        $this->actingAs($this->admin)->get(route('admin.suppliers.show', $supplier))
            ->assertInertia(fn (Assert $page) => $page->where('supplier.can_deactivate', false)->where('supplier.can_reopen', true));
        $this->post(route('admin.suppliers.reopening.store', $supplier), ['reason' => 'Asked to come back.', 'note' => 'Welcome back.'])
            ->assertSessionHasNoErrors();

        expect($supplier->refresh()->status)->toBe($before)
            ->and($supplier->closed_at)->toBeNull()
            ->and($supplier->statusHistory()->reorder('id', 'desc')->first()->new_status)->toBe($before)
            ->and(AuditLog::query()->where('action', 'supplier.reopened')->sole()->reason)->toBe('Asked to come back.');
        Notification::assertSentTo($supplier, SupplierReopened::class);
    })->with([SupplierStatus::Approved, SupplierStatus::Suspended, SupplierStatus::KycPending]);

    it('loses nothing it had, and is after reopening exactly as it was before', function () {
        $supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
        $before = closureTestEverything();

        app(DeactivateSupplier::class)->handle($supplier, $this->admin->id, 'Requested.');
        app(ReopenSupplier::class)->handle($supplier->refresh(), $this->admin->id, 'Back.');

        expect(closureTestChanged($before))->toBe(['audit_logs', 'supplier_status_history']);
    });

    it('is reopened only with a reason, by those allowed to, and only when closed', function () {
        $supplier = Supplier::factory()->create();
        $this->actingAs($this->admin)->post(route('admin.suppliers.reopening.store', $supplier), ['reason' => 'Open.'])->assertSessionHasErrors('reason');

        app(DeactivateSupplier::class)->handle($supplier, $this->admin->id, 'Requested.');
        $this->post(route('admin.suppliers.reopening.store', $supplier), [])->assertSessionHasErrors('reason');
        $this->actingAs(testPlatformStaff(PlatformRole::SupplierManager))
            ->post(route('admin.suppliers.reopening.store', $supplier), ['reason' => 'Open.'])->assertForbidden();

        expect($supplier->refresh()->status)->toBe(SupplierStatus::Closed);
    });
});

it('goes back to waiting for staff when no history says where it was', function () {
    $traded = BusinessAccount::factory()->create(['status' => AccountStatus::Closed]);
    $traded->forceFill(['activated_at' => now()->subYear()])->save();
    $never = BusinessAccount::factory()->create(['status' => AccountStatus::Closed]);

    foreach ([$traded, $never] as $account) {
        app(ReopenAccount::class)->handle($account, $this->admin->id, 'Back.');
    }

    expect($traded->refresh()->status)->toBe(AccountStatus::Suspended)
        ->and($never->refresh()->status)->toBe(AccountStatus::Registered);
});
