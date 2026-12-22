<?php

namespace App\Domain\Access\Enums;

use App\Domain\Access\StaffAuthority;

/**
 * Something one member of the platform staff does to another's login.
 *
 * {@see StaffAuthority} decides, for each, whether the
 * actor may do it straight away, only with the subject's approval, or not at
 * all.
 */
enum StaffChange: string
{
    case Activate = 'activate';
    case Suspend = 'suspend';
    case Deactivate = 'deactivate';
    case Lock = 'lock';
    case ChangeRoles = 'change_roles';

    /** A staff member's name, email and mobile (D107). */
    case EditDetails = 'edit_details';

    /** A new password, set for a staff member (D107). */
    case ChangePassword = 'change_password';

    /** Taking a staff member off Banij for good (D107). */
    case Remove = 'remove';

    /**
     * Whether this change can wait for approval. Restoring access cannot: the
     * person it is for cannot sign in to approve it.
     */
    public function canBeRequested(): bool
    {
        return in_array($this, [self::Suspend, self::Deactivate, self::ChangeRoles], true);
    }

    /**
     * What only a Super Admin does, and only to staff below them: another
     * Super Admin's own login details are theirs to change (D107).
     */
    public function isSuperAdminsAlone(): bool
    {
        return in_array($this, [self::EditDetails, self::ChangePassword, self::Remove], true);
    }
}
