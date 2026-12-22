<?php

namespace App\Domain\Access;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\Enums\StaffChange;
use App\Domain\Access\Enums\StaffChangeRequestStatus;
use App\Domain\Access\Enums\StaffDecision;
use App\Domain\Access\Models\StaffChangeRequest;
use App\Domain\Account\Enums\UserStatus;
use App\Models\User;
use InvalidArgumentException;

/**
 * Who may change whose platform staff login, and how.
 *
 * Holding `access.manage_staff` says somebody manages staff at all. This says whom:
 *
 * - **Nobody changes their own login**, Super Admin included: not their
 *   sign-in status and not their roles. A self-demotion is a support call; a
 *   self-promotion is the escalation every other rule here exists to stop.
 * - **Only a Super Admin manages an Admin**, and only a Super Admin grants or
 *   removes the Admin role. An Admin, or anybody else who manages staff, may
 *   not suspend, close, lock or re-role an Admin.
 * - **Nobody but a Super Admin touches a Super Admin.**
 * - **One Super Admin changing another needs that person's approval**
 *   ({@see StaffChangeRequest}). Restoring access is the exception: the
 *   person it is for cannot sign in to approve it.
 * - The platform's last active Super Admin is never suspended, closed, locked
 *   or demoted, approval or not ({@see assertNotLastActiveSuperAdmin()}).
 *
 * This is the one place those rules live. The policy asks {@see decide()} to
 * decide what to show and whom to let through; every Action that changes a
 * login calls {@see authorize()} itself, because `Gate::before` passes a
 * Super Admin straight over every policy and an Action can be reached without
 * one.
 */
class StaffAuthority
{
    public function decide(User $actor, User $subject, StaffChange $change): StaffDecision
    {
        return $this->evaluate($actor, $subject, $change)[0];
    }

    /**
     * Why the change is refused, or null when it is allowed or needs approval.
     */
    public function refusal(User $actor, User $subject, StaffChange $change): ?string
    {
        return $this->evaluate($actor, $subject, $change)[1];
    }

    /**
     * Throw unless the actor may make this change now: directly, or because
     * the subject approved exactly this request.
     *
     * @param  list<string>|null  $roles  the role set being applied, for a role change
     *
     * @throws InvalidArgumentException
     */
    public function authorize(
        User $actor,
        User $subject,
        StaffChange $change,
        ?StaffChangeRequest $approval = null,
        ?array $roles = null,
    ): void {
        [$decision, $refusal] = $this->evaluate($actor, $subject, $change);

        if ($decision === StaffDecision::Refused) {
            throw new InvalidArgumentException($refusal ?? 'You may not change this login.');
        }

        if ($decision === StaffDecision::NeedsApproval && ! $this->approves($approval, $actor, $subject, $change, $roles)) {
            throw new InvalidArgumentException('Changing another Super Admin needs their approval first.');
        }
    }

    /**
     * Refuse any role set that grants the Admin or Super Admin role unless the
     * actor is a Super Admin, so nobody below one raises a login to a rank that
     * would put it beyond their own reach.
     *
     * @param  list<string>  $roleNames
     *
     * @throws InvalidArgumentException
     */
    public function assertMayGrant(User $actor, array $roleNames, User $subject): void
    {
        if ($this->isSuperAdmin($actor)) {
            return;
        }

        if (in_array(PlatformRole::SuperAdmin->value, $roleNames, true)) {
            throw new InvalidArgumentException('Only a Super Admin may grant the Super Admin role.');
        }

        if (in_array(PlatformRole::Admin->value, $roleNames, true) && ! $subject->hasRole(PlatformRole::Admin->value)) {
            throw new InvalidArgumentException('Only a Super Admin may grant the Admin role.');
        }
    }

    /**
     * Refuse to leave the platform without an active Super Admin. A locked or
     * suspended Super Admin cannot use the role today, so only active ones
     * count.
     *
     * @throws InvalidArgumentException
     */
    public function assertNotLastActiveSuperAdmin(User $subject): void
    {
        if (! $this->isSuperAdmin($subject)) {
            return;
        }

        $another = User::role(PlatformRole::SuperAdmin->value)
            ->where('id', '!=', $subject->id)
            ->where('identity_status', UserStatus::Active->value)
            ->exists();

        if (! $another) {
            throw new InvalidArgumentException('The platform must always have at least one active Super Admin.');
        }
    }

    public function isSuperAdmin(User $user): bool
    {
        return $user->hasRole(PlatformRole::SuperAdmin->value);
    }

    public function isAdmin(User $user): bool
    {
        return $user->hasRole(PlatformRole::Admin->value);
    }

    /**
     * Whether this login belongs to the platform's own staff: it holds one of
     * the fixed platform roles, or a custom platform role and no business.
     */
    public function isPlatformStaff(User $user): bool
    {
        if ($user->roles()->whereIn('name', array_map(fn (PlatformRole $role) => $role->value, PlatformRole::cases()))->exists()) {
            return true;
        }

        return $user->roles()->exists() && ! $user->accountMembership()->exists();
    }

    /**
     * @return array{0: StaffDecision, 1: ?string}
     */
    protected function evaluate(User $actor, User $subject, StaffChange $change): array
    {
        if ($actor->is($subject)) {
            return [StaffDecision::Refused, 'You cannot change your own sign-in or roles.'];
        }

        if ($change->isSuperAdminsAlone()) {
            if (! $this->isSuperAdmin($actor)) {
                return [StaffDecision::Refused, 'Only a Super Admin can change another staff member\'s login details or delete them.'];
            }

            return $this->isSuperAdmin($subject)
                ? [StaffDecision::Refused, 'A Super Admin\'s login details are their own to change.']
                : [StaffDecision::Allowed, null];
        }

        if ($this->isSuperAdmin($subject)) {
            if (! $this->isSuperAdmin($actor)) {
                return [StaffDecision::Refused, 'Only a Super Admin can change a Super Admin.'];
            }

            return $change->canBeRequested()
                ? [StaffDecision::NeedsApproval, null]
                : [StaffDecision::Allowed, null];
        }

        if ($this->isAdmin($subject) && ! $this->isSuperAdmin($actor)) {
            return [StaffDecision::Refused, 'Only a Super Admin can change an Admin.'];
        }

        return [StaffDecision::Allowed, null];
    }

    /**
     * @param  list<string>|null  $roles
     */
    protected function approves(
        ?StaffChangeRequest $approval,
        User $actor,
        User $subject,
        StaffChange $change,
        ?array $roles,
    ): bool {
        if ($approval === null || $approval->status !== StaffChangeRequestStatus::Approved) {
            return false;
        }

        if ($approval->requester_id !== $actor->id || $approval->subject_id !== $subject->id || $approval->change !== $change) {
            return false;
        }

        if ($change !== StaffChange::ChangeRoles) {
            return true;
        }

        $asked = $approval->roles ?? [];
        $applied = $roles ?? [];
        sort($asked);
        sort($applied);

        return $asked === $applied;
    }
}
