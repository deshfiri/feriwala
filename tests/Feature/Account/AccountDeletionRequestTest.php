<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\EraseAccount;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\DeletionRequestStatus;
use App\Domain\Account\Models\AccountDeletionRequest;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Banij never deletes an account (2026-12-06, config/accounts.php).
 *
 * Nobody deletes or erases their own account, and nobody can ask to either —
 * partner, staff or Supplier, on the web or in the app. Admin and Super Admin
 * accounts are never removed. Erasure is switched off for everyone. Past
 * requests stay readable to the staff who saw them before, as history only,
 * and anything erased before this rule reads as Closed, never "Deleted".
 *
 * Helpers are prefixed because Pest loads every test file into one global
 * function namespace.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function deletionTestPartner(): User
{
    return testBusinessAccount(AccountStatus::Active)->owner;
}

/** Staff who saw requests from people before the rule, but not a Super Admin. */
function deletionTestViewer(string ...$permissions): User
{
    $staff = testPlatformStaff(PlatformRole::SmsManager);
    $staff->givePermissionTo($permissions ?: ['account.delete']);

    return $staff;
}

describe('nobody deletes their own account, or asks to', function () {
    it('has no route that deletes, erases or asks to delete a partner\'s account', function () {
        $user = deletionTestPartner();

        expect(Route::has('profile.destroy'))->toBeFalse()
            ->and(Route::has('account-deletion.store'))->toBeFalse()
            ->and(Route::has('account-deletion.destroy'))->toBeFalse()
            ->and(Route::has('mobile.v1.account-deletion.store'))->toBeFalse();

        $this->actingAs($user)->delete('/settings/profile', ['password' => 'password'])->assertStatus(405);
        $this->actingAs($user)->post('/settings/account-deletion', ['reason' => 'Closing the business.', 'current_password' => 'password'])->assertNotFound();
        $this->actingAs($user)->postJson('/api/mobile/v1/account-deletion', ['reason' => 'Closing the business.', 'current_password' => 'password'])->assertNotFound();

        expect(AccountDeletionRequest::query()->count())->toBe(0)
            ->and($user->fresh()->erased_at)->toBeNull();
    });

    it('offers a Supplier no way to delete itself or ask to', function () {
        $supplier = Supplier::factory()->create();
        supplierTestSignIn($supplier);

        expect(Route::has('supplier.account-deletion.store'))->toBeFalse()
            ->and(Route::has('mobile.v1.supplier.account-deletion.store'))->toBeFalse();

        $this->delete('/vendor/profile')->assertStatus(405);
        $this->post('/vendor/account-deletion', ['reason' => 'We have stopped trading.', 'current_password' => 'password'])->assertNotFound();

        expect(AccountDeletionRequest::query()->count())->toBe(0)
            ->and($supplier->fresh())->not->toBeNull();
    });

    it('shows no request panel on the partner\'s profile', function () {
        $this->actingAs(deletionTestPartner())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('deletionRequest'));
    });
});

describe('nothing erases an account', function () {
    it('refuses erasure to everyone, a Super Admin included, and leaves the account whole', function () {
        $partner = deletionTestPartner();
        $superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);
        $admin = testPlatformStaff(PlatformRole::Admin);

        expect(fn () => app(EraseAccount::class)->handle($partner, $superAdmin, 'Requested by the owner.', $partner->email))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => app(EraseAccount::class)->handle($admin, $superAdmin, 'No longer with us.', $admin->email))
            ->toThrow(AuthorizationException::class);

        expect($partner->fresh()->erased_at)->toBeNull()
            ->and($partner->fresh()->name)->not->toBe('Closed account')
            ->and($admin->fresh()->erased_at)->toBeNull();
    });

    it('has no route left to approve an erasure', function () {
        expect(Route::has('admin.deletions.approve'))->toBeFalse()
            ->and(Route::has('admin.deletions.reject'))->toBeFalse();
    });
});

describe('past requests, as history', function () {
    it('lists them to the staff who could see them before, and only those', function () {
        AccountDeletionRequest::create(['user_id' => deletionTestPartner()->id, 'reason' => 'Closing the business.', 'requested_at' => now(), 'status' => DeletionRequestStatus::Rejected]);
        AccountDeletionRequest::create(['supplier_id' => Supplier::factory()->create()->id, 'reason' => 'We have stopped trading.', 'requested_at' => now(), 'status' => DeletionRequestStatus::Rejected]);

        $this->actingAs(deletionTestViewer('account.delete'))->get(route('admin.deletions.index'))
            ->assertInertia(fn (Assert $page) => $page->has('requests.data', 1)->where('requests.data.0.kind', 'partner'));

        $this->actingAs(deletionTestViewer('supplier.delete'))->get(route('admin.deletions.index'))
            ->assertInertia(fn (Assert $page) => $page->has('requests.data', 1)->where('requests.data.0.kind', 'supplier'));

        $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))->get(route('admin.deletions.index'))->assertForbidden();
        $this->actingAs(deletionTestPartner())->get(route('admin.deletions.index'))->assertForbidden();
    });

    it('finds a request by the person\'s mobile in any form, or the vendor\'s ID, and never one the reader may not see', function () {
        $karim = tap(deletionTestPartner(), fn (User $owner) => $owner->forceFill(['mobile' => '+8801912345678'])->save());
        $vendor = Supplier::factory()->create();
        AccountDeletionRequest::create(['user_id' => $karim->id, 'reason' => 'Closing the business.', 'requested_at' => now(), 'status' => DeletionRequestStatus::Rejected]);
        AccountDeletionRequest::create(['user_id' => deletionTestPartner()->id, 'reason' => 'Moving abroad.', 'requested_at' => now(), 'status' => DeletionRequestStatus::Rejected]);
        AccountDeletionRequest::create(['supplier_id' => $vendor->id, 'reason' => 'We have stopped trading.', 'requested_at' => now(), 'status' => DeletionRequestStatus::Rejected]);
        $serial = substr((string) DB::table('suppliers')->where('id', $vendor->id)->value('reference'), -6);

        $found = fn (User $viewer, string $typed) => $this->actingAs($viewer)->get(route('admin.deletions.index', ['search' => $typed]))->viewData('page')['props']['requests']['data'];

        expect($found(deletionTestViewer('account.delete'), '01912-345678'))->toHaveCount(1)
            ->and($found(deletionTestViewer('supplier.delete'), $serial))->toHaveCount(1)
            ->and($found(deletionTestViewer('account.delete'), $serial))->toBe([]);
    });

    it('shows one as a record, with nothing to decide', function () {
        $request = AccountDeletionRequest::create(['user_id' => deletionTestPartner()->id, 'reason' => 'Closing the business.', 'requested_at' => now(), 'status' => DeletionRequestStatus::Rejected]);

        $this->actingAs(deletionTestViewer('account.delete'))
            ->get(route('admin.deletions.show', $request->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/deletions/show')
                ->where('notice', __('deletion.admin.history_only'))
                ->missing('can_decide')
                ->missing('impact'));
    });

    it('puts no deletion card on the admin dashboard', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->get(route('admin.dashboard'))->assertInertia(function (Assert $page) {
            $keys = collect($page->toArray()['props']['cards'])->pluck('key');

            expect($keys)->not->toContain('account_deletions')->not->toContain('supplier_deletions');
        });
    });
});

describe('the switch-over', function () {
    it('closes requests still waiting, and turns "Deleted" placeholders into Closed ones', function () {
        $waiting = AccountDeletionRequest::create(['user_id' => deletionTestPartner()->id, 'reason' => 'Closing the business.', 'requested_at' => now()]);
        $erased = User::factory()->create(['name' => 'Deleted account', 'erased_at' => now()]);
        $account = testBusinessAccount();
        DB::table('business_accounts')->where('id', $account->id)->update(['name' => 'Deleted account ERASED-ABCD1234', 'erased_at' => now()]);
        $supplier = Supplier::factory()->create();
        DB::table('suppliers')->where('id', $supplier->id)->update(['business_name' => 'Deleted supplier ERASED-EFGH5678', 'contact_person_name' => 'Deleted', 'erased_at' => now()]);

        (require database_path('migrations/2026_12_28_100000_stop_deleting_accounts.php'))->up();

        $waiting->refresh();
        expect($waiting->status)->toBe(DeletionRequestStatus::Rejected)
            ->and($waiting->decision_note)->toContain('no longer deletes accounts')
            ->and($erased->fresh()->name)->toBe('Closed account')
            ->and(DB::table('business_accounts')->where('id', $account->id)->value('name'))->toBe('Closed account ERASED-ABCD1234')
            ->and(DB::table('suppliers')->where('id', $supplier->id)->value('business_name'))->toBe('Closed supplier ERASED-EFGH5678');
    });
});
