<?php

namespace App\Domain\Access\Actions;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\Enums\StaffChange;
use App\Domain\Access\Models\Role;
use App\Domain\Access\Models\StaffChangeRequest;
use App\Domain\Access\StaffAuthority;
use App\Domain\Account\Actions\EndAuthenticatedSessions;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Models\User;
use App\Support\Security\SignInPortal;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Assigns a platform staff member the full set of roles they should hold
 * afterward -- one or more of the twenty-one {@see PlatformRole} enum cases,
 * and (from the custom-role management half of this batch) any
 * database-backed role an administrator has created. This replaces the
 * subject's whole role set; it does not add to it -- callers that mean
 * "add" or "remove one" compute the new full set themselves first.
 *
 * Rules refused here rather than in the policy, because `Gate::before`
 * passes a Super Admin actor straight over a policy method:
 *
 * **Only a Super Admin may grant Super Admin.** Otherwise anybody holding
 * `access.edit` could hand a third party the one role that passes every
 * check unconditionally, a strictly bigger power than `access.edit` is
 * meant to carry. Every *other* fixed role is an ordinary grant behind
 * `access.edit` — assigning `WalletManager` or `KycManager` is precisely
 * what a centralized role-assignment screen is for, and does not require
 * the assigning admin to personally hold every permission the role
 * bundles.
 *
 * **Nobody may grant a *custom* role carrying a permission they do not
 * themselves hold.** A custom role's permission bundle was invented by
 * whoever created it, not hand-declared and reviewed the way the fixed
 * twenty-one are — so here, unlike the fixed roles, the actor's own
 * authority is the ceiling. Otherwise anybody holding `access.edit` could
 * bundle a sensitive permission into a role they invent and grant it to a
 * third party (or themselves).
 *
 * **The platform's last active Super Admin may never lose the role.** If
 * theirs were the only active login holding it, the recovery from that
 * mistake is a database console.
 *
 * **Whose roles the actor may change at all** is {@see StaffAuthority}'s:
 * nobody changes their own, only a Super Admin changes an Admin's or grants
 * the Admin role, and one Super Admin changes another's only once that
 * person has approved the exact role set ({@see StaffChangeRequest}).
 */
class AssignPlatformRole
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected StaffAuthority $authority,
        protected EndAuthenticatedSessions $sessions,
    ) {}

    /**
     * @param  list<string>  $roleNames  every role this subject should hold afterward
     * @param  ?StaffChangeRequest  $approval  the subject's approval, when one Super Admin changes another
     */
    public function handle(User $subject, User $actor, array $roleNames, string $reason, ?StaffChangeRequest $approval = null): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Assigning a role requires a recorded reason.');
        }

        if ($roleNames === []) {
            throw new InvalidArgumentException('A platform staff member needs at least one role.');
        }

        if ($subject->accountMembership()->exists()) {
            throw new InvalidArgumentException('Only a platform staff member may hold a platform role.');
        }

        $this->assertWithinActorAuthority($actor, $roleNames);

        $this->database->transaction(function () use ($subject, $roleNames, $actor, $reason, $approval) {
            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($subject->id);

            $this->authority->authorize($actor, $locked, StaffChange::ChangeRoles, $approval, $roleNames);
            $this->authority->assertMayGrant($actor, $roleNames, $locked);

            $before = $locked->getRoleNames()->all();

            if (
                in_array(PlatformRole::SuperAdmin->value, $before, true)
                && ! in_array(PlatformRole::SuperAdmin->value, $roleNames, true)
            ) {
                $this->authority->assertNotLastActiveSuperAdmin($locked);
            }

            $wasStaff = SignInPortal::for($locked) === SignInPortal::Admin;

            $locked->syncRoles($roleNames);

            // Signed in as anything else, on a page that does not open the
            // admin panel. A browser still signed in from then must not open it.
            if (! $wasStaff) {
                $locked->forceFill(['remember_token' => Str::random(60)])->save();
                $this->sessions->all($locked);
            }

            $this->audit->handle(new AuditEntry(
                action: 'access.role_assigned',
                actorId: $actor->id,
                auditableType: User::class,
                auditableId: $subject->id,
                before: ['roles' => $before],
                after: array_filter([
                    'roles' => $roleNames,
                    'approved_request' => $approval?->public_id,
                ]),
                reason: $reason,
                module: 'access',
                isSensitive: true,
            ));
        });
    }

    /**
     * @param  list<string>  $roleNames
     */
    protected function assertWithinActorAuthority(User $actor, array $roleNames): void
    {
        if ($actor->hasRole(PlatformRole::SuperAdmin->value)) {
            return;
        }

        foreach ($roleNames as $roleName) {
            $platformRole = PlatformRole::tryFrom($roleName);

            if ($platformRole !== null) {
                if ($platformRole === PlatformRole::SuperAdmin) {
                    throw new InvalidArgumentException('Only a Super Admin may grant the Super Admin role.');
                }

                continue;
            }

            foreach ($this->permissionsFor($roleName) as $permission) {
                if (! $actor->can($permission)) {
                    throw new InvalidArgumentException(
                        "Granting the [{$roleName}] role would hand over the [{$permission}] permission, which you do not hold yourself."
                    );
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    protected function permissionsFor(string $roleName): array
    {
        /** @var Role $role */
        $role = Role::findByName($roleName);

        // What the role carries now, so a fixed role a Super Admin customised
        // is checked against its current permissions, not its defaults.
        return $role->effectivePermissionNames();
    }
}
