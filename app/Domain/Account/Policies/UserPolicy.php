<?php

namespace App\Domain\Account\Policies;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\Enums\StaffChange;
use App\Domain\Access\Enums\StaffDecision;
use App\Domain\Access\StaffAuthority;
use App\Models\User;

/**
 * Who may change whether a person can sign in at all (§6, §32).
 *
 * This is the identity question, not the commercial one. Locking a login takes
 * every screen away — administration included — and leaves the business account
 * exactly where it was; {@see BusinessAccountPolicy} governs the other half.
 *
 * Whose platform staff login an actor may change is {@see StaffAuthority}'s
 * rule, not this class's: these methods add the permission and ask it. A
 * Super Admin actor never reaches them -- `Gate::before` answers first -- so
 * the Actions ask {@see StaffAuthority} again for themselves.
 */
class UserPolicy
{
    public function __construct(
        protected StaffAuthority $authority,
    ) {}

    /**
     * Whether the actor may lock or unlock this person's sign-in.
     *
     * Two rules on top of the permission:
     *
     * **Nobody locks themselves.** An administrator who does is a support call,
     * and if they held the only account that could undo it, an outage.
     *
     * **Only a Super Admin locks a Super Admin.** Otherwise anybody holding
     * `account.edit` could take the platform's last unrestricted login away, and
     * the recovery from that is a database console. A Super Admin actor never
     * reaches this method — `Gate::before` answers first — which is precisely
     * the case being allowed.
     *
     * **Never a member of the platform staff.** This is the business owner's
     * lock, behind `account.edit`, which an Admin holds; a staff login is
     * suspended from its own screen, under the staff rules, so this route
     * cannot be used to step around them.
     */
    public function lock(User $actor, User $subject): bool
    {
        if ($actor->is($subject)) {
            return false;
        }

        if ($subject->hasRole(PlatformRole::SuperAdmin->value) || $this->authority->isPlatformStaff($subject)) {
            return false;
        }

        return $actor->can('account.edit');
    }

    /**
     * Whether the actor may change which platform role(s) this person holds:
     * `access.manage_staff`, and {@see StaffAuthority} allowing it outright (nobody
     * re-roles themselves, an Admin or a Super Admin).
     */
    public function assignRole(User $actor, User $subject): bool
    {
        return $actor->can('access.manage_staff')
            && $this->authority->decide($actor, $subject, StaffChange::ChangeRoles) === StaffDecision::Allowed;
    }

    /**
     * Whether the actor may change this *platform staff* member's sign-in
     * status (activate/suspend/deactivate).
     *
     * {@see StaffAuthority}'s rules, gated on
     * `access.manage_staff` instead of `account.edit` -- `lock()` governs a
     * *business owner's* identity, reached from the account dossier, and
     * conflating the two would mean granting `access.manage_staff` (Platform Staff
     * management) accidentally also granted the power to lock a business
     * owner's login, which is a different job under a different permission.
     */
    public function manageStaffAccess(User $actor, User $subject): bool
    {
        return $actor->can('access.manage_staff')
            && $this->authority->decide($actor, $subject, StaffChange::Suspend) === StaffDecision::Allowed;
    }
}
