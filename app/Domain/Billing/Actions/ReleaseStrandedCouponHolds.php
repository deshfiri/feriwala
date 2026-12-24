<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Billing\Models\Payment;

/**
 * Gives back any coupon hold whose payment has already ended without money
 * (D124): failed or cancelled, but the hold was never released.
 *
 * Every path that ends a payment releases its hold itself; this only catches
 * one that was missed, so a use and its budget are never stuck behind a
 * checkout nobody can pay any more. A payment that is still open, paid, or
 * being reconciled is never touched: its hold is still the right one.
 */
class ReleaseStrandedCouponHolds
{
    public function __construct(protected SettleCouponRedemption $settle) {}

    /** How many holds went back. */
    public function handle(): int
    {
        $released = 0;

        CouponRedemption::query()
            ->where('status', RedemptionStatus::Reserved->value)
            ->whereHas('payment', fn ($payment) => $payment->whereIn('status', [
                PaymentStatus::Failed->value,
                PaymentStatus::Cancelled->value,
            ]))
            ->with('payment')
            ->chunkById(200, function ($holds) use (&$released) {
                foreach ($holds as $hold) {
                    if ($hold->payment instanceof Payment
                        && $this->settle->release($hold->payment)?->status === RedemptionStatus::Released) {
                        $released++;
                    }
                }
            });

        return $released;
    }
}
