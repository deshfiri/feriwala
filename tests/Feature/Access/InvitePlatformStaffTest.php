<?php

use App\Domain\Access\Actions\InvitePlatformStaff;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Models\User;
use App\Notifications\Access\PlatformStaffInvited;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

/*
 * Creating a brand-new platform staff login (Platform Staff management).
 * By default the invitee sets their own password from an emailed link; an
 * admin may instead set one for them when email cannot be relied on.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->actor = testPlatformStaff(PlatformRole::SystemAdministrator);
});

it('creates a platform staff login with the given roles, and no business account', function () {
    Notification::fake();

    $user = app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Karim Ahmed',
        email: 'karim.ahmed@example.test',
        mobile: '+8801700000001',
        roleNames: [PlatformRole::SmsManager->value],
        reason: 'Joining the SMS team.',
    );

    expect($user->name)->toBe('Karim Ahmed')
        ->and($user->email)->toBe('karim.ahmed@example.test')
        ->and($user->mobile)->toBe('+8801700000001')
        ->and($user->hasRole(PlatformRole::SmsManager->value))->toBeTrue()
        ->and($user->accountMembership()->exists())->toBeFalse();
});

it('pre-verifies the email -- there is no self-registration step to verify it against', function () {
    /*
     * Without this, HomeRoute sends every new hire to verification.notice
     * forever: nothing else ever sends them a verification email to act
     * on, only the password-setup link this action sends.
     */
    Notification::fake();

    $user = app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Karim Ahmed',
        email: 'karim.verified@example.test',
        mobile: null,
        roleNames: [PlatformRole::SmsManager->value],
        reason: 'Joining the SMS team.',
    );

    expect($user->hasVerifiedEmail())->toBeTrue();
});

it('stores a random, unusable password when the admin sets none', function () {
    Notification::fake();

    $first = app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Karim Ahmed',
        email: 'karim1@example.test',
        mobile: null,
        roleNames: [PlatformRole::SmsManager->value],
        reason: 'Joining the SMS team.',
    );

    $second = app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Fatema Begum',
        email: 'fatema1@example.test',
        mobile: null,
        roleNames: [PlatformRole::SmsManager->value],
        reason: 'Joining the SMS team.',
    );

    expect($first->password)->not->toBe($second->password)
        ->and(Hash::check('password', $first->password))->toBeFalse();
});

it('sends a password-setup notification carrying a real broker token', function () {
    Notification::fake();

    $user = app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Karim Ahmed',
        email: 'karim2@example.test',
        mobile: null,
        roleNames: [PlatformRole::SmsManager->value],
        reason: 'Joining the SMS team.',
    );

    Notification::assertSentTo(
        $user,
        PlatformStaffInvited::class,
        fn (PlatformStaffInvited $notification) => Password::broker('users')->tokenExists($user, $notification->token),
    );
});

it('resends the invite on demand', function () {
    Notification::fake();

    $user = app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Karim Ahmed',
        email: 'karim3@example.test',
        mobile: null,
        roleNames: [PlatformRole::SmsManager->value],
        reason: 'Joining the SMS team.',
    );

    app(InvitePlatformStaff::class)->sendInvite($user);

    Notification::assertSentToTimes($user, PlatformStaffInvited::class, 2);
});

it('records the invite in the audit trail, alongside the role grant', function () {
    Notification::fake();

    $user = app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Karim Ahmed',
        email: 'karim4@example.test',
        mobile: null,
        roleNames: [PlatformRole::SmsManager->value],
        reason: 'Joining the SMS team.',
    );

    expect(AuditLog::query()->where('action', 'access.staff_invited')->where('auditable_id', $user->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'access.role_assigned')->where('auditable_id', $user->id)->exists())->toBeTrue();
});

it('refuses an empty role set', function () {
    Notification::fake();

    expect(fn () => app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Karim Ahmed',
        email: 'karim5@example.test',
        mobile: null,
        roleNames: [],
        reason: 'Should be refused.',
    ))->toThrow(InvalidArgumentException::class);

    expect(User::query()->where('email', 'karim5@example.test')->exists())->toBeFalse();
});

it('refuses to invite someone as Super Admin unless the inviting actor already holds it, and does not leave a stray user behind', function () {
    Notification::fake();

    expect(fn () => app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Karim Ahmed',
        email: 'karim6@example.test',
        mobile: null,
        roleNames: [PlatformRole::SuperAdmin->value],
        reason: 'Should be refused.',
    ))->toThrow(InvalidArgumentException::class);

    expect(User::query()->where('email', 'karim6@example.test')->exists())->toBeFalse();
});

it('signs in with a password the admin set, sends no invite, and keeps the password out of the audit trail', function () {
    Notification::fake();

    $user = app(InvitePlatformStaff::class)->handle(
        actor: $this->actor,
        name: 'Karim Ahmed',
        email: 'karim6@example.test',
        mobile: null,
        roleNames: [PlatformRole::SmsManager->value],
        reason: 'Invite emails are not arriving.',
        password: 'Correct-Horse-42',
    );

    $audit = AuditLog::query()->where('action', 'access.staff_invited')->where('auditable_id', $user->id)->firstOrFail();

    expect(Hash::check('Correct-Horse-42', $user->password))->toBeTrue()
        ->and($user->hasRole(PlatformRole::SmsManager->value))->toBeTrue()
        ->and($audit->after['sign_in'] ?? null)->toBe('password_set_by_staff')
        ->and(json_encode($audit->getAttributes()))->not->toContain('Correct-Horse-42');

    Notification::assertNothingSent();
});
