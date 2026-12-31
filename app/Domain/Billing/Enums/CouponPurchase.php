<?php

namespace App\Domain\Billing\Enums;

/**
 * Which package purchase a package coupon works on (D124).
 *
 * Banij sells a package four ways: the first one, at onboarding; moving up to
 * a bigger one; renewing the term; and renewing after the term ran out, which
 * is the partner coming back. A coupon names the ones it is for, and a
 * package's offer covers the first two (D156).
 */
enum CouponPurchase: string
{
    /** A new partner's first package, at onboarding. */
    case Activation = 'activation';

    /** Moving up to a bigger package; only the extra owed is discounted. */
    case Upgrade = 'upgrade';

    /** Renewing a term that is still running, or in its grace period. */
    case Renewal = 'renewal';

    /** Renewing after the term ran out: the partner coming back. */
    case Reactivation = 'reactivation';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $one) => $one->value, self::cases());
    }
}
