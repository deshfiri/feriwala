<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Billing\Actions\PreparePackageCheckout;
use App\Domain\Billing\Data\CouponOutcome;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A package checkout never sends somebody to pay more than its page showed.
 *
 * The total is worked out again when they press Pay, so an offer that ended
 * (D156) no longer applies, and a coupon that ended or ran low while the page
 * was open comes off for less, or not at all. That is
 * said, with the new total on the page, before any money is asked for. The
 * total sent is only compared, never charged (§36.1).
 */
trait ChargesNoMoreThanShown
{
    /**
     * Run a step of {@see PreparePackageCheckout}, saying its refusal beside
     * the way to pay.
     *
     * @param  callable(): void  $step
     *
     * @throws ValidationException
     */
    protected function prepared(callable $step): void
    {
        try {
            $step();
        } catch (RuntimeException $refused) {
            throw ValidationException::withMessages(['gateway' => $refused->getMessage()]);
        }
    }

    /**
     * @throws ValidationException
     */
    protected function assertTotalAsShown(Request $request, Money $total, ?CouponOutcome $coupon): void
    {
        $validated = $request->validate([
            'shown_total' => ['nullable', new DecimalAmountRule],
        ]);

        $shown = $validated['shown_total'] ?? null;

        if ($shown === null || ! $total->greaterThan(DecimalAmount::parse((string) $shown, $total->currency))) {
            return;
        }

        $reason = $coupon !== null && ! $coupon->isAccepted ? $coupon->message() : null;

        throw ValidationException::withMessages([
            'coupon' => trim($reason.' '.__('billing.coupons.total_changed')),
        ]);
    }
}
