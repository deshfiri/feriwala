<?php

namespace App\Domain\Access\Actions;

use App\Domain\Access\Enums\StaffChange;
use App\Domain\Access\StaffAuthority;
use App\Domain\Account\Actions\EndAuthenticatedSessions;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\Account\Models\AuthenticatedSession;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Models\User;
use App\Notifications\Account\IdentityClosed;
use App\Notifications\Account\StaffLoginChanged;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A Super Admin managing the staff below them (D107): their name, email and
 * mobile, a new password, and deleting them.
 *
 * Only a Super Admin does this, never to another Super Admin and never to
 * themselves ({@see StaffAuthority}); every change carries a reason, is audited
 * and is told to the person, at their old address too when the email changes.
 *
 * **Deleting is not removing the row.** Orders, approvals, payments and the
 * audit trail point at the person, and Banij keeps those whole. So a deleted
 * staff member is closed for good, loses every role, their password, passkeys,
 * two-factor and sessions, and their email and mobile are freed for someone
 * else; only their name stays, on what they did, and they leave the staff list.
 */
class ManageStaffLogin
{
    public function __construct(
        protected StaffAuthority $authority,
        protected EndAuthenticatedSessions $endSessions,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @return list<string> what changed: name, email, mobile
     */
    public function updateDetails(User $actor, User $subject, string $name, string $email, ?string $mobile, string $reason): array
    {
        $this->guard($actor, $subject, StaffChange::EditDetails, $reason);

        $email = mb_strtolower(trim($email));
        $mobile = $mobile === null || trim($mobile) === '' ? null : trim($mobile);
        $before = ['name' => $subject->name, 'email' => $subject->email, 'mobile' => $subject->mobile];
        $after = ['name' => trim($name), 'email' => $email, 'mobile' => $mobile];
        $changed = array_keys(array_diff_assoc(array_map(fn ($value) => (string) $value, $after), array_map(fn ($value) => (string) $value, $before)));

        if ($changed === []) {
            return [];
        }

        $this->database->transaction(function () use ($subject, $after, $before): void {
            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($subject->id);

            $locked->forceFill([
                'name' => $after['name'],
                'email' => $after['email'],
                'mobile' => $after['mobile'],
                // The Super Admin vouches for what they typed: the person signs in with it next.
                'email_verified_at' => $after['email'] !== $before['email'] ? now() : $locked->email_verified_at,
                'mobile_verified_at' => $after['mobile'] === null ? null : ($after['mobile'] !== $before['mobile'] ? now() : $locked->mobile_verified_at),
            ])->save();

            $subject->setRawAttributes($locked->getAttributes(), sync: true);
        });

        $subject->notify(new StaffLoginChanged($changed));

        if (in_array('email', $changed, true)) {
            Notification::route('mail', $before['email'])->notify(new StaffLoginChanged($changed));
        }

        $this->record('staff.details_changed', $actor, $subject, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)), $reason);

        return $changed;
    }

    /** A new password, and an end to every session signed in with the old one. */
    public function changePassword(User $actor, User $subject, string $password, string $reason): void
    {
        $this->guard($actor, $subject, StaffChange::ChangePassword, $reason);

        $this->database->transaction(function () use ($subject, $password): void {
            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($subject->id);
            $locked->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $subject->setRawAttributes($locked->getAttributes(), sync: true);
        });

        $this->endSessions->all($subject, AuthenticatedSession::ENDED_REVOKED);
        $subject->notify(new StaffLoginChanged(['password']));
        $this->record('staff.password_changed', $actor, $subject, null, null, $reason);
    }

    /** Take a staff member off Banij for good. */
    public function remove(User $actor, User $subject, string $reason): void
    {
        $this->guard($actor, $subject, StaffChange::Remove, $reason);
        $this->authority->assertNotLastActiveSuperAdmin($subject);

        $before = ['name' => $subject->name, 'email' => $subject->email, 'mobile' => $subject->mobile, 'roles' => $subject->getRoleNames()->values()->all()];

        $this->database->transaction(function () use ($subject): void {
            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($subject->id);

            if ($locked->identity_status !== UserStatus::Closed) {
                $locked->transitionTo(UserStatus::Closed);
                $locked->forceFill(['identity_status_changed_at' => now()]);
            }

            $locked->forceFill([
                'email' => 'deleted-'.Str::lower($locked->public_id).'@staff.banij.invalid',
                'email_verified_at' => null,
                'mobile' => null,
                'mobile_verified_at' => null,
                'password' => Str::random(64),
                'remember_token' => Str::random(60),
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'erased_at' => now(),
            ])->save();

            $locked->syncRoles([]);
            $locked->syncPermissions([]);
            $locked->passkeys()->delete();
            $locked->tokens()->delete();

            $subject->setRawAttributes($locked->getAttributes(), sync: true);
        });

        $this->endSessions->all($subject, AuthenticatedSession::ENDED_REVOKED);

        if ($before['email'] !== '') {
            Notification::route('mail', $before['email'])->notify(new IdentityClosed);
        }

        $this->record('staff.removed', $actor, $subject, $before, ['identity_status' => UserStatus::Closed->value], $reason);
    }

    protected function guard(User $actor, User $subject, StaffChange $change, string $reason): void
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw new InvalidArgumentException('A reason of at least 5 letters is needed.');
        }

        if ($subject->erased_at !== null) {
            throw new InvalidArgumentException('This staff member has been deleted.');
        }

        $this->authority->authorize($actor, $subject, $change);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    protected function record(string $action, User $actor, User $subject, ?array $before, ?array $after, string $reason): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: User::class,
            auditableId: $subject->id,
            before: $before,
            after: $after,
            reason: $reason,
            module: 'identity',
            isSensitive: true,
        ));
    }
}
