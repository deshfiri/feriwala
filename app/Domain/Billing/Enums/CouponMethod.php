<?php

namespace App\Domain\Billing\Enums;

/**
 * How a coupon came to be on a purchase (D124).
 */
enum CouponMethod: string
{
    /** The partner typed its code. */
    case Manual = 'manual';

    /** Banij chose it for the partner. */
    case Automatic = 'automatic';

    /** Staff gave it to this partner. */
    case Assigned = 'assigned';
}
