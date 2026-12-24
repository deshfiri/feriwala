<?php

namespace App\Domain\Billing\Enums;

/**
 * Which partners a coupon is for, by what they have bought before (D124).
 *
 * "Bought before" is read within the coupon's own module: a partner who has
 * paid for a package but never placed a wholesale order is still on their
 * first wholesale purchase.
 */
enum CouponAudience: string
{
    case Anyone = 'anyone';

    /** Only a partner who has not bought in this module yet. */
    case FirstPurchase = 'first_purchase';

    /** Only a partner who has bought in this module before. */
    case Returning = 'returning';
}
