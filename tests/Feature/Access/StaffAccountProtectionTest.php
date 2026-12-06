<?php

use App\Domain\Access\Actions\AssignPlatformRole;
use App\Domain\Access\Actions\ManageStaffChangeRequest;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\Enums\StaffChange;
use App\Domain\Access\Enums\StaffChangeRequestStatus;
use App\Domain\Access\Models\StaffChangeRequest;
use App\Domain\Account\Actions\ChangeIdentityAccess;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\Audit\Models\AuditLog;
use App\Models\User;
use App\Notifications\Access\StaffChangeDecided;
use App\Notifications\Access\StaffChangeRequested;
use App\Notifications\Access\StaffChangeWithdrawn;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

/*
 * Who may change whose platform staff login (StaffAuthority):
 *
 * - nobody changes their own sign-in or roles;
 * - an Admin never changes a Super Admin, nor suspends, closes or re-roles
 *   another Admin -- only a Super Admin manages an Admin;
 * - one Super Admin suspending, closing or re-roling another only files a
 *   request, and nothing changes until that person approves it.
 *
 * Each rule is tried at the HTTP boundary and against the Action directly,
 * because a Super Admin passes every policy through Gate::before and an Action
 * can be reached without a controller.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
});

/**
 * An Admin, who manages the staff below them through `access.manage_staff`.
 */
function staffGuardAdmin(): User
{
    return testPlatformStaff(PlatformRole::Admin);
}

function staffGuardConfirmed(User $actor): TestCase
{
    return test()->actingAs($actor)->withSession(['auth.password_confirmed_at' => now()->unix()]);
}

function staffGuardRequest(User $requester, User $subject, StaffChange $change = StaffChange::Suspend, ?array $roles = null): StaffChangeRequest
{
    return app(ManageStaffChangeRequest::class)->request($requester, $subject, $change, 'Leaving the company this week.', $roles);
}

describe('nobody changes their own login', function () {
    it('refuses a self-suspension, self-closure and self-role-change over HTTP', function (Closure $makeActor) {
        $actor = $makeActor();

        foreach (['admin.staff.suspend', 'admin.staff.deactivate'] as $route) {
            staffGuardConfirmed($actor)
                ->post(route($route, $actor->public_id), ['reason' => 'Trying my own login.'])
                ->assertForbidden();
        }

        staffGuardConfirmed($actor)
            ->put(route('admin.staff.roles.update', $actor->public_id), [
                'roles' => [PlatformRole::SmsManager->value],
                'reason' => 'Trying my own roles.',
            ])
            ->assertForbidden();

        expect($actor->refresh()->identity_status)->toBe(UserStatus::Active)
            ->and(StaffChangeRequest::query()->count())->toBe(0);
    })->with([
        'Super Admin' => [fn () => testPlatformStaff(PlatformRole::SuperAdmin)],
        'Admin' => [fn () => staffGuardAdmin()],
    ]);

    it('refuses a Super Admin demoting themselves even with another Super Admin around', function () {
        $actor = testPlatformStaff(PlatformRole::SuperAdmin);
        testPlatformStaff(PlatformRole::SuperAdmin);

        expect(fn () => app(AssignPlatformRole::class)->handle($actor, $actor, [PlatformRole::SmsManager->value], 'Stepping down.'))
            ->toThrow(InvalidArgumentException::class, 'your own');

        expect($actor->refresh()->hasRole(PlatformRole::SuperAdmin->value))->toBeTrue();
    });
});

describe('an Admin\'s limits', function () {
    it('cannot suspend, close or re-role a Super Admin', function () {
        $admin = staffGuardAdmin();
        $superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);

        foreach (['admin.staff.suspend', 'admin.staff.deactivate'] as $route) {
            staffGuardConfirmed($admin)
                ->post(route($route, $superAdmin->public_id), ['reason' => 'Should be refused.'])
                ->assertForbidden();
        }

        staffGuardConfirmed($admin)
            ->put(route('admin.staff.roles.update', $superAdmin->public_id), [
                'roles' => [PlatformRole::SmsManager->value],
                'reason' => 'Should be refused.',
            ])
            ->assertForbidden();

        expect(fn () => app(ChangeIdentityAccess::class)->suspend($superAdmin, $admin, 'Straight to the action.'))
            ->toThrow(InvalidArgumentException::class, 'Only a Super Admin');

        expect($superAdmin->refresh()->identity_status)->toBe(UserStatus::Active)
            ->and($superAdmin->hasRole(PlatformRole::SuperAdmin->value))->toBeTrue();
    });

    it('cannot suspend, close or re-role another Admin', function () {
        $admin = staffGuardAdmin();
        $otherAdmin = testPlatformStaff(PlatformRole::Admin);

        foreach (['admin.staff.suspend', 'admin.staff.deactivate'] as $route) {
            staffGuardConfirmed($admin)
                ->post(route($route, $otherAdmin->public_id), ['reason' => 'Should be refused.'])
                ->assertForbidden();
        }

        staffGuardConfirmed($admin)
            ->put(route('admin.staff.roles.update', $otherAdmin->public_id), [
                'roles' => [PlatformRole::SmsManager->value],
                'reason' => 'Should be refused.',
            ])
            ->assertForbidden();

        expect(fn () => app(ChangeIdentityAccess::class)->deactivate($otherAdmin, $admin, 'Straight to the action.'))
            ->toThrow(InvalidArgumentException::class, 'Only a Super Admin can change an Admin');

        expect($otherAdmin->refresh()->identity_status)->toBe(UserStatus::Active);
    });

    it('keeps anybody else who manages staff away from an Admin too', function () {
        $systemAdministrator = testPlatformStaff(PlatformRole::SystemAdministrator);
        $admin = testPlatformStaff(PlatformRole::Admin);

        staffGuardConfirmed($systemAdministrator)
            ->post(route('admin.staff.suspend', $admin->public_id), ['reason' => 'Should be refused.'])
            ->assertForbidden();

        expect($admin->refresh()->identity_status)->toBe(UserStatus::Active);
    });

    it('cannot hand out the Admin role, on an invite or a role change', function () {
        $systemAdministrator = testPlatformStaff(PlatformRole::SystemAdministrator);
        $subject = testPlatformStaff(PlatformRole::SmsManager);

        staffGuardConfirmed($systemAdministrator)
            ->post(route('admin.staff.store'), [
                'name' => 'Karim Ahmed',
                'email' => 'karim-admin@example.test',
                'roles' => [PlatformRole::Admin->value],
                'reason' => 'Should be refused.',
            ])
            ->assertSessionHasErrors('roles');

        staffGuardConfirmed($systemAdministrator)
            ->put(route('admin.staff.roles.update', $subject->public_id), [
                'roles' => [PlatformRole::Admin->value],
                'reason' => 'Should be refused.',
            ])
            ->assertSessionHasErrors('roles');

        expect(User::query()->where('email', 'karim-admin@example.test')->exists())->toBeFalse()
            ->and($subject->refresh()->hasRole(PlatformRole::Admin->value))->toBeFalse();
    });

    it('cannot lock a staff login through the business owner\'s lock instead', function () {
        $admin = testPlatformStaff(PlatformRole::Admin);
        $staff = testPlatformStaff(PlatformRole::SmsManager);

        staffGuardConfirmed($admin)
            ->post(route('admin.identities.lock', $staff->public_id), ['reason' => 'Stepping around the staff screen.'])
            ->assertForbidden();

        expect($staff->refresh()->identity_status)->toBe(UserStatus::Active);
    });
});

describe('an Admin over the staff below them', function () {
    it('invites, re-roles, suspends, restores and closes a lower-level staff member', function () {
        $admin = staffGuardAdmin();

        staffGuardConfirmed($admin)
            ->post(route('admin.staff.store'), [
                'name' => 'Karim Ahmed',
                'email' => 'karim-team@example.test',
                'roles' => [PlatformRole::SmsManager->value],
                'reason' => 'Joining the SMS team.',
            ])
            ->assertSessionHasNoErrors();

        $staff = User::query()->where('email', 'karim-team@example.test')->firstOrFail();

        staffGuardConfirmed($admin)
            ->put(route('admin.staff.roles.update', $staff->public_id), [
                'roles' => [PlatformRole::SeoManager->value],
                'reason' => 'Moving to SEO.',
            ])
            ->assertSessionHasNoErrors();
        expect($staff->refresh()->hasRole(PlatformRole::SeoManager->value))->toBeTrue();

        staffGuardConfirmed($admin)
            ->post(route('admin.staff.suspend', $staff->public_id), ['reason' => 'Under review.'])
            ->assertSessionHasNoErrors();
        expect($staff->refresh()->identity_status)->toBe(UserStatus::Suspended);

        staffGuardConfirmed($admin)
            ->post(route('admin.staff.activate', $staff->public_id), ['reason' => 'Review finished.'])
            ->assertSessionHasNoErrors();
        expect($staff->refresh()->identity_status)->toBe(UserStatus::Active);

        staffGuardConfirmed($admin)
            ->post(route('admin.staff.deactivate', $staff->public_id), ['reason' => 'Left the company.'])
            ->assertSessionHasNoErrors();
        expect($staff->refresh()->identity_status)->toBe(UserStatus::Closed);
    });

    it('does not let an Admin redefine what a role may do', function () {
        $admin = staffGuardAdmin();

        expect($admin->can('access.manage_staff'))->toBeTrue()
            ->and($admin->can('access.edit'))->toBeFalse();

        staffGuardConfirmed($admin)->get(route('admin.roles.create'))->assertForbidden();
    });
});

describe('a Super Admin over an Admin', function () {
    it('suspends, restores, re-roles and closes an Admin directly', function () {
        $superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);
        $admin = testPlatformStaff(PlatformRole::Admin);

        staffGuardConfirmed($superAdmin)
            ->post(route('admin.staff.suspend', $admin->public_id), ['reason' => 'Under review.'])
            ->assertSessionHasNoErrors();
        expect($admin->refresh()->identity_status)->toBe(UserStatus::Suspended);

        staffGuardConfirmed($superAdmin)
            ->post(route('admin.staff.activate', $admin->public_id), ['reason' => 'Review finished.'])
            ->assertSessionHasNoErrors();
        expect($admin->refresh()->identity_status)->toBe(UserStatus::Active);

        staffGuardConfirmed($superAdmin)
            ->put(route('admin.staff.roles.update', $admin->public_id), [
                'roles' => [PlatformRole::SmsManager->value],
                'reason' => 'Moving to the SMS team.',
            ])
            ->assertSessionHasNoErrors();
        expect($admin->refresh()->hasRole(PlatformRole::Admin->value))->toBeFalse();

        staffGuardConfirmed($superAdmin)
            ->post(route('admin.staff.deactivate', $admin->public_id), ['reason' => 'Left the company.'])
            ->assertSessionHasNoErrors();
        expect($admin->refresh()->identity_status)->toBe(UserStatus::Closed)
            ->and(StaffChangeRequest::query()->count())->toBe(0);
    });
});

describe('one Super Admin changing another', function () {
    beforeEach(function () {
        $this->requester = testPlatformStaff(PlatformRole::SuperAdmin);
        $this->subject = testPlatformStaff(PlatformRole::SuperAdmin);
    });

    it('files a request instead of suspending, closing or re-roling', function () {
        staffGuardConfirmed($this->requester)
            ->post(route('admin.staff.suspend', $this->subject->public_id), ['reason' => 'Leaving the company this week.'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        staffGuardConfirmed($this->requester)
            ->put(route('admin.staff.roles.update', $this->subject->public_id), [
                'roles' => [PlatformRole::Admin->value],
                'reason' => 'Stepping back to Admin.',
            ])
            ->assertSessionHasNoErrors();

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Active)
            ->and($this->subject->hasRole(PlatformRole::SuperAdmin->value))->toBeTrue()
            ->and(StaffChangeRequest::query()->where('subject_id', $this->subject->id)->open()->count())->toBe(2)
            ->and(AuditLog::query()->where('action', 'access.change_requested')->count())->toBe(2);

        Notification::assertSentTo($this->subject, StaffChangeRequested::class);
    });

    it('still needs a reason to ask', function () {
        staffGuardConfirmed($this->requester)
            ->post(route('admin.staff.deactivate', $this->subject->public_id), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        expect(StaffChangeRequest::query()->count())->toBe(0);
    });

    it('makes the change once the subject approves, with a freshly confirmed password', function () {
        $request = staffGuardRequest($this->requester, $this->subject);

        staffGuardConfirmed($this->subject)
            ->post(route('admin.staff.requests.approve', $request->public_id))
            ->assertSessionHasNoErrors();

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Suspended)
            ->and($request->refresh()->status)->toBe(StaffChangeRequestStatus::Approved)
            ->and(AuditLog::query()->where('action', 'access.change_approved')->exists())->toBeTrue()
            ->and(AuditLog::query()->where('action', 'identity.suspended')->where('actor_id', $this->requester->id)->exists())->toBeTrue();

        Notification::assertSentTo($this->requester, StaffChangeDecided::class);
    });

    it('applies exactly the role set that was approved', function () {
        $request = staffGuardRequest($this->requester, $this->subject, StaffChange::ChangeRoles, [PlatformRole::Admin->value]);

        staffGuardConfirmed($this->subject)
            ->post(route('admin.staff.requests.approve', $request->public_id))
            ->assertSessionHasNoErrors();

        expect($this->subject->refresh()->getRoleNames()->all())->toBe([PlatformRole::Admin->value]);
    });

    it('asks for the password again when it was confirmed more than five minutes ago', function () {
        $request = staffGuardRequest($this->requester, $this->subject);

        $this->actingAs($this->subject)
            ->withSession(['auth.password_confirmed_at' => time() - 600])
            ->post(route('admin.staff.requests.approve', $request->public_id))
            ->assertRedirect(route('password.confirm'));

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Active)
            ->and($request->refresh()->status)->toBe(StaffChangeRequestStatus::Pending);
    });

    it('lets only the subject approve or reject', function () {
        $request = staffGuardRequest($this->requester, $this->subject);
        $third = testPlatformStaff(PlatformRole::SuperAdmin);

        foreach ([$this->requester, $third] as $intruder) {
            staffGuardConfirmed($intruder)->post(route('admin.staff.requests.approve', $request->public_id))->assertForbidden();
            staffGuardConfirmed($intruder)->post(route('admin.staff.requests.reject', $request->public_id), ['reason' => 'Not mine to decide.'])->assertForbidden();
        }

        expect(fn () => app(ManageStaffChangeRequest::class)->approve($request, $this->requester))
            ->toThrow(InvalidArgumentException::class, 'Only the person');

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Active)
            ->and($request->refresh()->status)->toBe(StaffChangeRequestStatus::Pending);
    });

    it('changes nothing when rejected', function () {
        $request = staffGuardRequest($this->requester, $this->subject, StaffChange::Deactivate);

        staffGuardConfirmed($this->subject)
            ->post(route('admin.staff.requests.reject', $request->public_id), ['reason' => 'I am not leaving.'])
            ->assertSessionHasNoErrors();

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Active)
            ->and($request->refresh()->status)->toBe(StaffChangeRequestStatus::Rejected)
            ->and(AuditLog::query()->where('action', 'access.change_rejected')->exists())->toBeTrue();

        Notification::assertSentTo($this->requester, StaffChangeDecided::class);

        staffGuardConfirmed($this->subject)
            ->post(route('admin.staff.requests.approve', $request->public_id))
            ->assertSessionHasErrors('request');

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Active);
    });

    it('cannot be approved once it has expired', function () {
        $request = staffGuardRequest($this->requester, $this->subject);
        $this->travel(StaffChangeRequest::EXPIRES_AFTER_DAYS + 1)->days();

        staffGuardConfirmed($this->subject)
            ->post(route('admin.staff.requests.approve', $request->public_id))
            ->assertSessionHasErrors('request');

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Active);
    });

    it('refuses a second open request for the same change', function () {
        staffGuardRequest($this->requester, $this->subject);

        expect(fn () => staffGuardRequest(testPlatformStaff(PlatformRole::SuperAdmin), $this->subject))
            ->toThrow(InvalidArgumentException::class, 'already waiting');
    });

    it('refuses to make the change when the requester is no longer an active Super Admin', function () {
        $request = staffGuardRequest($this->requester, $this->subject);
        $this->requester->forceFill(['identity_status' => UserStatus::Suspended])->save();

        staffGuardConfirmed($this->subject)
            ->post(route('admin.staff.requests.approve', $request->public_id))
            ->assertSessionHasErrors('request');

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Active)
            ->and($request->refresh()->status)->toBe(StaffChangeRequestStatus::Pending);
    });

    it('cannot be stepped around by calling the Actions directly', function () {
        expect(fn () => app(ChangeIdentityAccess::class)->suspend($this->subject, $this->requester, 'No approval.'))
            ->toThrow(InvalidArgumentException::class, 'needs their approval')
            ->and(fn () => app(AssignPlatformRole::class)->handle($this->subject, $this->requester, [PlatformRole::SmsManager->value], 'No approval.'))
            ->toThrow(InvalidArgumentException::class, 'needs their approval');

        // An approval is for exactly what was asked: not another change, not other roles.
        $request = staffGuardRequest($this->requester, $this->subject, StaffChange::ChangeRoles, [PlatformRole::Admin->value]);
        $request->transitionTo(StaffChangeRequestStatus::Approved)->save();

        expect(fn () => app(ChangeIdentityAccess::class)->deactivate($this->subject, $this->requester, 'Reusing it.', $request))
            ->toThrow(InvalidArgumentException::class, 'needs their approval')
            ->and(fn () => app(AssignPlatformRole::class)->handle($this->subject, $this->requester, [PlatformRole::SmsManager->value], 'Other roles.', $request))
            ->toThrow(InvalidArgumentException::class, 'needs their approval');

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Active)
            ->and($this->subject->hasRole(PlatformRole::SuperAdmin->value))->toBeTrue();
    });

    it('lets the requester, and only the requester, withdraw it', function () {
        $request = staffGuardRequest($this->requester, $this->subject);

        staffGuardConfirmed($this->subject)
            ->post(route('admin.staff.requests.withdraw', $request->public_id), ['reason' => 'Not mine to withdraw.'])
            ->assertForbidden();

        staffGuardConfirmed($this->requester)
            ->post(route('admin.staff.requests.withdraw', $request->public_id), ['reason' => 'Asked by mistake.'])
            ->assertSessionHasNoErrors();

        expect($request->refresh()->status)->toBe(StaffChangeRequestStatus::Withdrawn)
            ->and(AuditLog::query()->where('action', 'access.change_withdrawn')->exists())->toBeTrue();

        Notification::assertSentTo($this->subject, StaffChangeWithdrawn::class);
    });

    it('restores a suspended Super Admin directly, since they cannot sign in to approve it', function () {
        $this->subject->forceFill(['identity_status' => UserStatus::Suspended])->save();

        staffGuardConfirmed($this->requester)
            ->post(route('admin.staff.activate', $this->subject->public_id), ['reason' => 'Back from leave.'])
            ->assertSessionHasNoErrors();

        expect($this->subject->refresh()->identity_status)->toBe(UserStatus::Active);
    });

    it('shows the subject the request to decide, and the requester the request to withdraw', function () {
        staffGuardRequest($this->requester, $this->subject);

        staffGuardConfirmed($this->subject)
            ->get(route('admin.staff.show', $this->subject->public_id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('requests.0.can_decide', true)
                ->where('requests.0.can_withdraw', false)
                ->where('can.manageStatus', false));

        staffGuardConfirmed($this->requester)
            ->get(route('admin.staff.show', $this->subject->public_id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('requests.0.can_decide', false)
                ->where('requests.0.can_withdraw', true)
                ->where('needsApproval', true));
    });
});
