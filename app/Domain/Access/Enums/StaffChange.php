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

    /**
     * Whether this change can wait for approval. Restoring access cannot: the
     * person it is for cannot sign in to approve it.
     */
    public function canBeRequested(): bool
    {
        return in_array($this, [self::Suspend, self::Deactivate, self::ChangeRoles], true);
    }
}
