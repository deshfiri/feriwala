<?php

namespace App\Domain\Billing\Enums;

/**
 * Which of Banij's two coupon lists a coupon belongs to (D124).
 *
 * A package coupon comes off what a partner pays for a package; a wholesale
 * coupon comes off wholesale goods. They never cross: each checkout reads only
 * its own module's codes, so a code from the other list is refused by name.
 */
enum CouponModule: string
{
    case Package = 'package';

    case Wholesale = 'wholesale';

    /**
     * The scopes a coupon of this module may come off.
     *
     * @return list<CouponScope>
     */
    public function scopes(): array
    {
        return match ($this) {
            self::Package => [CouponScope::PackageFee, CouponScope::Fees, CouponScope::RegistrationFee],
            self::Wholesale => [CouponScope::WholesaleOrder, CouponScope::WholesaleDelivery],
        };
    }

    public static function forScope(CouponScope $scope): self
    {
        return in_array($scope, [CouponScope::WholesaleOrder, CouponScope::WholesaleDelivery], true) ? self::Wholesale : self::Package;
    }
}
