<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Data\CouponAccess;
use App\Domain\Billing\Enums\CouponAudience;
use App\Domain\Billing\Enums\CouponMethod;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponAssignment;
use App\Domain\Billing\Models\CouponPartner;
use App\Domain\Billing\Models\Payment;
use Carbon\CarbonImmutable;

/**
 * The partner rules every coupon shares, package or wholesale (D124): which
 * partners it is for, whether staff must have given it to them, and whether it
 * is for a first purchase or a returning one.
 *
 * Reads only. The order is fixed so the refusal names the first thing that
 * stands in the way: kept from this partner, then not given to them, then not
 * their kind of purchase, then their own uses used up.
 */
class CouponEligibility
{
    /** Payment kinds that count as buying a package. */
    private const PACKAGE_PURPOSES = [
        PaymentPurpose::Activation,
        PaymentPurpose::PackageRenewal,
        PaymentPurpose::PackageUpgrade,
        PaymentPurpose::PackageDowngrade,
    ];

    public function check(Coupon $coupon, int $businessAccountId, ?CarbonImmutable $at = null): CouponAccess
    {
        $at ??= CarbonImmutable::now();

        $rules = $coupon->partners()->pluck('rule', 'business_account_id');

        if (($rules[$businessAccountId] ?? null) === CouponPartner::EXCLUDE) {
            return CouponAccess::refused('billing.coupons.refused.not_for_account');
        }

        $assignment = CouponAssignment::query()
            ->where('coupon_id', $coupon->id)
            ->where('business_account_id', $businessAccountId)
            ->live($at)
            ->first();

        $included = $rules->contains(CouponPartner::INCLUDE);

        if ($assignment === null
            && ($coupon->assigned_only || ($included && ($rules[$businessAccountId] ?? null) !== CouponPartner::INCLUDE))) {
            return CouponAccess::refused('billing.coupons.refused.not_for_account');
        }

        if ($coupon->audience !== CouponAudience::Anyone) {
            $boughtBefore = $this->hasBoughtBefore($businessAccountId, $coupon->module);

            if ($coupon->audience === CouponAudience::FirstPurchase && $boughtBefore) {
                return CouponAccess::refused('billing.coupons.refused.first_purchase_only');
            }

            if ($coupon->audience === CouponAudience::Returning && ! $boughtBefore) {
                return CouponAccess::refused('billing.coupons.refused.returning_only');
            }
        }

        if ($assignment !== null) {
            if ($assignment->uses_allowed !== null && $assignment->usesSoFar() >= $assignment->uses_allowed) {
                return CouponAccess::refused('billing.coupons.refused.already_used');
            }

            return CouponAccess::allowed(CouponMethod::Assigned, $assignment);
        }

        return CouponAccess::allowed(CouponMethod::Manual);
    }

    /**
     * Whether this account has paid for something in this module before: a
     * package (any of its payments), or a wholesale order. A purchase refunded
     * in full does not count.
     */
    public function hasBoughtBefore(int $businessAccountId, CouponModule $module): bool
    {
        $purposes = $module === CouponModule::Package
            ? self::PACKAGE_PURPOSES
            : [PaymentPurpose::WholesaleOrder];

        return Payment::query()
            ->where('business_account_id', $businessAccountId)
            ->whereIn('purpose', array_map(fn (PaymentPurpose $purpose) => $purpose->value, $purposes))
            ->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value])
            ->exists();
    }
}
