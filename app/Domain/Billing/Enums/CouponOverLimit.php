<?php

namespace App\Domain\Billing\Enums;

/**
 * What a coupon does when its discount is more than a budget has left (D124).
 */
enum CouponOverLimit: string
{
    /** The discount is lowered to what is left. */
    case Reduce = 'reduce';

    /** The code is refused. */
    case Refuse = 'refuse';
}
