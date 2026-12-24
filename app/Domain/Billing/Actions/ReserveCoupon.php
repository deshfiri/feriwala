<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\CouponBudget;
use App\Domain\Billing\CouponHistory;
use App\Domain\Billing\Data\CouponDetails;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Enums\CouponMethod;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponAssignment;
use App\Domain\Billing\Models\CouponEvent;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Billing\Models\Payment;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/**
 * Holds one use of a coupon against a payment (§9).
 *
 * A reservation is not a redemption. It is taken when a payment is **recorded**
 * — the moment somebody commits to paying — and it occupies a slot against the
 * coupon's limits so two checkouts started at once cannot both spend the last
 * one. It becomes a redemption only when the money arrives
 * ({@see RedeemCoupon}), and goes back if it never does
 * ({@see ReleaseCoupon}).
 *
 * Checking a code to see what it is worth reserves nothing. That happens on
 * every checkout render, and a code spent by looking at it would be spent by
 * anybody who opened the page.
 *
 * **The coupon row is locked, then the limits are counted.** Reading the count
 * first and locking after is the classic way to oversell the last slot: two
 * requests both read "one left" and both insert. The lock makes them queue, so
 * the second reads what the first wrote.
 *
 * Idempotent on the payment. `payment_id` is unique, so a retried submission
 * reserves once and the index settles it rather than a check the retry would
 * also pass.
 *
 * **Budgets are checked here too, inside the same lock** (D124): what is left
 * of the campaign, today's and this partner's budget is read from the uses
 * themselves, so the last taka of a budget goes to one checkout only. The hold
 * keeps the coupon's terms as they stood (its version and a snapshot), so a
 * change to the coupon afterwards changes nothing already bought.
 */
class ReserveCoupon
{
    public function __construct(
        protected DatabaseManager $database,
        protected CouponBudget $budgets,
        protected CouponHistory $history,
    ) {}

    /**
     * @param  CouponOutcome|null  $outcome  the accepted check this hold follows, for how
     *                                       the coupon came to be applied and what it asked for
     */
    public function handle(
        Coupon $coupon,
        BusinessAccount $account,
        Payment $payment,
        Money $amount,
        ?CouponOutcome $outcome = null,
    ): CouponRedemption {
        $existing = CouponRedemption::query()->where('payment_id', $payment->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->database->transaction(
                fn () => $this->reserve($coupon, $account, $payment, $amount, $outcome)
            );
        } catch (UniqueConstraintViolationException $exception) {
            $reservation = CouponRedemption::query()->where('payment_id', $payment->id)->first();

            if ($reservation === null) {
                throw $exception;
            }

            return $reservation;
        }
    }

    protected function reserve(
        Coupon $coupon,
        BusinessAccount $account,
        Payment $payment,
        Money $amount,
        ?CouponOutcome $outcome,
    ): CouponRedemption {
        /** @var Coupon $locked */
        $locked = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);

        // Re-checked inside the lock, not trusted from the render that offered
        // it: the window can close and the last slot can go between the two.
        if (! $locked->isOpen()) {
            throw new RuntimeException('That coupon is no longer available.');
        }

        $remaining = $locked->remainingUses();

        if ($remaining !== null && $remaining < 1) {
            throw new RuntimeException('That coupon has been fully used.');
        }

        $assignment = $outcome?->assignment === null
            ? null
            : CouponAssignment::query()->find($outcome->assignment->id);

        if ($assignment !== null && ! $assignment->isLive()) {
            throw new RuntimeException('That coupon is no longer available.');
        }

        if ($assignment?->uses_allowed !== null) {
            if ($assignment->usesSoFar() >= $assignment->uses_allowed) {
                throw new RuntimeException('This account has already used that coupon.');
            }
        } elseif ($locked->per_account_limit !== null
            && $locked->usesBy($account->id) >= $locked->per_account_limit) {
            throw new RuntimeException('This account has already used that coupon.');
        }

        // The budgets, read under the lock: the discount shown must still fit.
        $room = $this->budgets->room($locked, $account->id);

        if ($room !== null && $amount->greaterThan($room)) {
            throw new RuntimeException('That coupon has reached its limit.');
        }

        $method = $outcome->method ?? CouponMethod::Manual;
        $requested = $outcome->requested ?? $amount;

        $reservation = CouponRedemption::create([
            'coupon_id' => $locked->id,
            'coupon_version' => $locked->version,
            'business_account_id' => $account->id,
            'coupon_assignment_id' => $assignment?->id,
            'payment_id' => $payment->id,
            'status' => RedemptionStatus::Reserved,
            'method' => $method,
            // Snapshotted: the coupon can be edited afterwards and this has to
            // go on reconciling with the payment allocation it produced.
            'amount' => $amount,
            'requested_amount' => $requested,
            'currency_code' => $amount->currency->value,
            'snapshot' => [
                'coupon' => $locked->public_id,
                'code' => $locked->code,
                'module' => $locked->module->value,
                'version' => $locked->version,
                'method' => $method->value,
                'terms' => CouponDetails::fromCoupon($locked)->auditable(),
                'requested' => $requested->toDecimal(),
                'applied' => $amount->toDecimal(),
                'currency' => $amount->currency->value,
                'payment' => $payment->reference,
                'assignment' => $assignment?->public_id,
                // How the module's own protection capped it (D124): staff only.
                'protection' => $outcome === null ? [] : $outcome->protection,
            ],
            'reserved_at' => now(),
        ]);

        // Incremented on the locked row rather than recounted, so the counter
        // and the rows cannot disagree under concurrency.
        $locked->forceFill(['redeemed_count' => $locked->redeemed_count + 1])->save();

        $this->history->record($locked, CouponEvent::HELD, redemption: $reservation, amount: $amount, details: [
            'payment' => $payment->reference,
            'method' => $method->value,
        ]);

        return $reservation;
    }
}
