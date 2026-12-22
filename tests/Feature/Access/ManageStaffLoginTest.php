<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\Account\Models\AuthenticatedSession;
use App\Domain\Audit\Models\AuditLog;
use App\Models\User;
use App\Notifications\Account\IdentityClosed;
use App\Notifications\Account\StaffLoginChanged;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A Super Admin managing the staff below them (D107): name, email and mobile,
 * a new password, and deleting them. Only a Super Admin, never to another
 * Super Admin or themselves, always behind a confirmed password.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    $this->owner = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->member = testPlatformStaff(PlatformRole::OrderManager);
    $this->member->forceFill(['name' => 'Rafiq Hasan', 'email' => 'rafiq@banij.test', 'mobile' => '+8801711000001'])->save();
});

function staffLoginConfirmed(User $actor): TestCase
{
    return test()->actingAs($actor)->withSession(['auth.password_confirmed_at' => now()->unix()]);
}

it('shows a Super Admin the details as text, with the three changes offered', function () {
    staffLoginConfirmed($this->owner)
        ->get(route('admin.staff.show', $this->member->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('staffMember.email', 'rafiq@banij.test')
            ->where('can.editDetails', true)
            ->where('can.changePassword', true)
            ->where('can.remove', true));
});

it('changes the name, email and mobile, and tells them at both addresses', function () {
    staffLoginConfirmed($this->owner)
        ->put(route('admin.staff.details.update', $this->member->public_id), [
            'name' => 'Rafiq Hasan Khan', 'email' => 'Rafiq.Khan@banij.test', 'mobile' => '01712-000002', 'mobile_country' => 'BD', 'reason' => 'Name and number corrected.',
        ])
        ->assertSessionHasNoErrors();

    expect($this->member->refresh())
        ->name->toBe('Rafiq Hasan Khan')
        ->email->toBe('rafiq.khan@banij.test')
        ->mobile->toBe('+8801712000002')
        ->and(AuditLog::query()->where('action', 'staff.details_changed')->value('reason'))->toBe('Name and number corrected.');

    Notification::assertSentTo($this->member, StaffLoginChanged::class, fn (StaffLoginChanged $sent) => $sent->changed === ['name', 'email', 'mobile']);
    Notification::assertSentTo(new AnonymousNotifiable, StaffLoginChanged::class, fn ($sent, $channels, $notifiable) => $notifiable->routes['mail'] === 'rafiq@banij.test');
});

it('refuses an email or mobile another login already has', function () {
    testPlatformStaff(PlatformRole::KycManager)->forceFill(['email' => 'taken@banij.test'])->save();

    staffLoginConfirmed($this->owner)
        ->put(route('admin.staff.details.update', $this->member->public_id), ['name' => 'Rafiq', 'email' => 'taken@banij.test', 'reason' => 'Changing the email.'])
        ->assertSessionHasErrors('email');
});

it('sets a new password and signs them out everywhere', function () {
    $session = AuthenticatedSession::query()->create([
        'user_id' => $this->member->id,
        'session_key' => AuthenticatedSession::keyFor($id = fake()->uuid()),
        'session_id' => $id,
        'device_label' => 'Chrome on Windows',
        'device_fingerprint' => 'test',
        'last_active_at' => now(),
    ]);

    staffLoginConfirmed($this->owner)
        ->put(route('admin.staff.password.update', $this->member->public_id), [
            'password' => 'A-new-Passw0rd!2026', 'password_confirmation' => 'A-new-Passw0rd!2026', 'reason' => 'They forgot it.',
        ])
        ->assertSessionHasNoErrors();

    expect(Hash::check('A-new-Passw0rd!2026', $this->member->refresh()->password))->toBeTrue()
        ->and($session->refresh()->ended_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'staff.password_changed')->exists())->toBeTrue();
    Notification::assertSentTo($this->member, StaffLoginChanged::class, fn (StaffLoginChanged $sent) => $sent->changed === ['password']);
});

it('deletes a staff member for good, keeping only their name on what they did', function () {
    staffLoginConfirmed($this->owner)
        ->delete(route('admin.staff.destroy', $this->member->public_id), ['reason' => 'Left the company.'])
        ->assertRedirect(route('admin.staff.index'));

    $gone = $this->member->refresh();
    expect($gone)
        ->identity_status->toBe(UserStatus::Closed)
        ->name->toBe('Rafiq Hasan')
        ->email->toStartWith('deleted-')
        ->mobile->toBeNull()
        ->erased_at->not->toBeNull()
        ->and($gone->getRoleNames()->all())->toBe([])
        ->and(AuditLog::query()->where('action', 'staff.removed')->value('reason'))->toBe('Left the company.');
    Notification::assertSentTo(new AnonymousNotifiable, IdentityClosed::class, fn ($sent, $channels, $notifiable) => $notifiable->routes['mail'] === 'rafiq@banij.test');

    // Off the list, and no page of their own any more.
    staffLoginConfirmed($this->owner)->get(route('admin.staff.index'))
        ->assertInertia(fn (Assert $page) => $page->where('staff.data', fn ($rows) => collect($rows)->pluck('public_id')->doesntContain($gone->public_id)));
    staffLoginConfirmed($this->owner)->get(route('admin.staff.show', $gone->public_id))->assertNotFound();

    // Their email is free for somebody else.
    $other = testPlatformStaff(PlatformRole::KycManager);
    staffLoginConfirmed($this->owner)
        ->put(route('admin.staff.details.update', $other->public_id), ['name' => 'Nadia', 'email' => 'rafiq@banij.test', 'reason' => 'Their new work email.'])
        ->assertSessionHasNoErrors();
});

it('is a Super Admin\'s alone, and never for another Super Admin or themselves', function () {
    $admin = testPlatformStaff(PlatformRole::Admin);
    $otherOwner = testPlatformStaff(PlatformRole::SuperAdmin);

    foreach ([[$admin, $this->member], [$this->owner, $otherOwner], [$this->owner, $this->owner]] as [$actor, $subject]) {
        staffLoginConfirmed($actor)->put(route('admin.staff.details.update', $subject->public_id), ['name' => 'X', 'email' => 'x@banij.test', 'reason' => 'Should not work.'])->assertForbidden();
        staffLoginConfirmed($actor)->put(route('admin.staff.password.update', $subject->public_id), ['password' => 'A-new-Passw0rd!2026', 'password_confirmation' => 'A-new-Passw0rd!2026', 'reason' => 'Should not work.'])->assertForbidden();
        staffLoginConfirmed($actor)->delete(route('admin.staff.destroy', $subject->public_id), ['reason' => 'Should not work.'])->assertForbidden();
    }

    expect($this->member->refresh()->erased_at)->toBeNull()->and($otherOwner->refresh()->erased_at)->toBeNull();
});

it('asks for the Super Admin\'s password first', function () {
    $this->actingAs($this->owner)
        ->delete(route('admin.staff.destroy', $this->member->public_id), ['reason' => 'Left the company.'])
        ->assertRedirect();

    expect($this->member->refresh()->erased_at)->toBeNull();
});
