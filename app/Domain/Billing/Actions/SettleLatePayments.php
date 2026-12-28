<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Actions\ReturnLateOrderMoney;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * The scheduled pass over money that came too late and is not yet where it belongs (D146).
 *
 * Settlement puts it there as it arrives ({@see SettlePayment::placeLateMoney()}). This
 * comes back to whatever stopped then, and to an order that was on hold, which is only over
 * once staff cancel it.
 *
 * Only payments that say they are waiting: one whose money came late before D146 says
 * nothing, as staff may have dealt with it since. Those are listed (`php artisan
 * payments:late`), and each is put where it belongs only when it is named ({@see one()}).
 *
 * Idempotent, and each payment under its own settlement lock: one that a callback or a
 * person is settling is left for the next pass, and one that fails never stops the rest.
 */
class SettleLatePayments
{
    public function __construct(
        protected SettlePayment $settle,
        protected RefundableAmount $refundable,
        protected DistributedLock $lock,
        protected LogManager $log,
    ) {}

    /**
     * @return int how many are where they belong now
     */
    public function handle(): int
    {
        $placed = 0;

        Payment::query()
            ->whereNotNull('late_money_waiting_at')
            ->chunkById(100, function ($payments) use (&$placed) {
                foreach ($payments as $payment) {
                    try {
                        $placed += $this->place($payment) ? 1 : 0;
                    } catch (LockTimeout) {
                        // Being settled right now: the next pass finds what became of it.
                    } catch (Throwable $throwable) {
                        $this->log->channel('payment')->error('Could not look at money that came too late', [
                            'payment' => $payment->reference,
                            'error' => $throwable->getMessage(),
                        ]);
                    }
                }
            });

        return $placed;
    }

    /**
     * Whether money that came too late for this payment can be put where it belongs by
     * Banij: it still waits for a person, or was marked paid for an order that was already
     * cancelled and never went back.
     */
    public function canPlace(Payment $payment): bool
    {
        if (! $payment->purpose->placesLateMoney() || $payment->isPartnerOwned() || $payment->gateway === null) {
            return false;
        }

        return $payment->needsReconciliation()
            || ($payment->status->isSettled() && ReturnLateOrderMoney::isFor($payment) && $this->refundable->handle($payment)->isPositive());
    }

    /**
     * One that came late before D146, on somebody's word: from here on it is treated as
     * money that arrives now, so the sweep finishes what stops here.
     *
     * @return bool whether it is where it belongs now
     *
     * @throws LockTimeout when the payment is being settled
     */
    public function one(Payment $payment): bool
    {
        return $this->lock->run(
            key: 'payment:settle:'.$payment->id,
            callback: function () use ($payment): bool {
                $payment->refresh();

                if (! $this->canPlace($payment)) {
                    return false;
                }

                if ($payment->late_money_waiting_at === null) {
                    $payment->forceFill(['late_money_waiting_at' => now()])->save();
                }

                return $this->settle->placeLateMoney($payment);
            },
            ttlSeconds: 30,
            waitSeconds: 10,
        );
    }

    /**
     * @throws LockTimeout when the payment is being settled
     */
    protected function place(Payment $payment): bool
    {
        return $this->lock->run(
            key: 'payment:settle:'.$payment->id,
            callback: fn (): bool => $this->settle->placeLateMoney($payment->refresh()),
            ttlSeconds: 30,
            waitSeconds: 1,
        );
    }
}
