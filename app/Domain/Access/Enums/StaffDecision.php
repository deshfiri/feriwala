<?php

namespace App\Domain\Access\Enums;

use App\Domain\Access\StaffAuthority;

/**
 * The answer {@see StaffAuthority::decide()} gives.
 */
enum StaffDecision: string
{
    /** The actor may make the change now. */
    case Allowed = 'allowed';

    /** Only with the subject's own approval: one Super Admin acting on another. */
    case NeedsApproval = 'needs_approval';

    /** Not at all. */
    case Refused = 'refused';
}
