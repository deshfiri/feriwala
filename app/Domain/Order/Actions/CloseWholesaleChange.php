<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Enums\WholesaleChangeStatus;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Domain\Wallet\Enums\WalletTransactionStatus;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * Let a waiting change go without applying it (D71): the business changed its
 * mind, asked for another, cancelled the order, or the time to pay ran out. The
 * order was never touched, so there is nothing to undo on it: its payment is
 * closed and what was set aside in the wallet is spendable again.
 *
 * Money the gateway confirms after that goes to reconciliation, as any late
 * payment does, and never to a change nobody is waiting for.
 */
class CloseWholesaleChange
{
    public function __construct(
        protected WalletService $wallets,
        protected DatabaseManager $database,
        protected DistributedLock $lock,
        protected LogManager $log,
    ) {}

    /**
     * The business letting it go.
     *
     * @throws OrderRevisionRefused when the gateway is confirming its payment
     */
    public function cancel(WholesaleChangeRequest $change): WholesaleChangeRequest
    {
        return $this->underPaymentLock($change, fn () => $this->database->transaction(function () use ($change) {
            $locked = $this->locked($change);

            return $locked->status->isTerminal() ? $locked : $this->close($locked, WholesaleChangeStatus::Cancelled, 'Cancelled by the business.');
        }));
    }

    /**
     * Another change takes its place, or its order is being cancelled. Inside
     * the caller's transaction, with the change locked.
     *
     * @throws OrderRevisionRefused when the gateway is confirming its payment
     */
    public function replace(WholesaleChangeRequest $locked, string $why = 'Replaced by another change.', bool $release = true): WholesaleChangeRequest
    {
        return $this->close($locked, WholesaleChangeStatus::Cancelled, $why, release: $release);
    }

    /**
     * Another change to the order is being saved, so one still waiting for money
     * was asked for an order that will no longer be: it is let go. Inside the
     * caller's transaction, with the order locked.
     *
     * What its wallet part set aside is the caller's to give back
     * ({@see releaseClaim()}), once the stock is done: the wallet is locked last.
     * One the gateway has taken money for, or is deciding, is left to its answer.
     * So is one whose payment page is open: it cannot be taken back from the
     * person paying. It can no longer be made, so what they pay goes to their
     * wallet, by itself; left unpaid, it lapses.
     *
     * @return list<WholesaleChangeRequest> whose wallet part is to be given back
     */
    public function makeWay(Order $order): array
    {
        $gone = [];

        foreach (WholesaleChangeRequest::query()->open()->where('order_id', $order->id)->lockForUpdate()->get() as $change) {
            $payment = $change->payment;

            if ($payment?->status->isSettled() === true || $payment?->status === PaymentStatus::Pending) {
                continue;
            }

            $gone[] = $payment?->status === PaymentStatus::Initiated
                ? $change
                : $this->close($change, WholesaleChangeStatus::Cancelled, 'The order was changed another way.', release: false);
        }

        return $gone;
    }

    /**
     * The gateway said no. Nothing can be paid on that attempt any more, so the
     * change is let go and the wallet's part is spendable again at once. Runs
     * inside the settlement lock its payment is already under.
     */
    public function declined(Payment $payment): void
    {
        $change = WholesaleChangeRequest::query()->where('payment_id', $payment->id)->first();

        if ($change === null) {
            return;
        }

        $this->database->transaction(function () use ($change): void {
            $locked = $this->locked($change);

            if (! $locked->status->isTerminal()) {
                $this->close($locked, WholesaleChangeStatus::Cancelled, 'The payment was declined.');
            }
        });
    }

    /**
     * Every minute: changes whose time to be paid for or finished has run out.
     *
     * @return int how many were let go
     */
    public function expire(): int
    {
        $closed = 0;

        WholesaleChangeRequest::query()
            ->open()
            ->where('expires_at', '<=', CarbonImmutable::now())
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->each(function (WholesaleChangeRequest $change) use (&$closed): void {
                try {
                    $after = $this->underPaymentLock($change, fn () => $this->database->transaction(function () use ($change) {
                        $locked = $this->locked($change);

                        // Finished, paid, or given longer since it was read.
                        return $locked->status->isTerminal() || $locked->expires_at?->isFuture() === true || $locked->payment?->status->isSettled() === true
                            ? $locked
                            : $this->close($locked, WholesaleChangeStatus::Expired, 'The time to pay for it ran out.', evenIfConfirming: true);
                    }));
                    $closed += $after->status === WholesaleChangeStatus::Expired ? 1 : 0;
                } catch (Throwable $throwable) {
                    $this->log->channel('payment')->error('Could not let a waiting wholesale change go', [
                        'change' => $change->public_id, 'error' => $throwable->getMessage(),
                    ]);
                }
            });

        return $closed;
    }

    /** Give back what the wallet had set aside, once. Inside the caller's transaction. */
    public function releaseClaim(WholesaleChangeRequest $change): void
    {
        $claim = $change->wallet_claim_id === null ? null : WalletTransaction::query()->lockForUpdate()->find($change->wallet_claim_id);

        if ($claim !== null && $claim->status === WalletTransactionStatus::Pending) {
            $this->wallets->release($claim);
        }
    }

    /**
     * @throws OrderRevisionRefused
     */
    protected function close(WholesaleChangeRequest $change, WholesaleChangeStatus $to, string $why, bool $evenIfConfirming = false, bool $release = true): WholesaleChangeRequest
    {
        /** @var Payment|null $payment */
        $payment = $change->payment_id === null ? null : Payment::query()->lockForUpdate()->find($change->payment_id);

        // Paid already, or the gateway is deciding: its answer comes first.
        if ($payment?->status->isSettled() === true || ($payment?->status === PaymentStatus::Pending && ! $evenIfConfirming)) {
            throw OrderRevisionRefused::because('change_being_paid');
        }

        if ($payment !== null && $payment->canTransitionTo(PaymentStatus::Cancelled)) {
            $payment->transitionTo(PaymentStatus::Cancelled);
            $payment->forceFill(['cancelled_at' => CarbonImmutable::now()])->save();
        }

        if ($release) {
            $this->releaseClaim($change);
        }

        $change->transitionTo($to);
        $change->forceFill(['closed_at' => CarbonImmutable::now(), 'closed_reason' => $why])->save();

        return $change;
    }

    protected function locked(WholesaleChangeRequest $change): WholesaleChangeRequest
    {
        return WholesaleChangeRequest::query()->with('payment')->lockForUpdate()->findOrFail($change->id);
    }

    /**
     * The lock a settlement takes, so closing a change and its payment arriving
     * queue rather than race.
     *
     * @param  Closure(): WholesaleChangeRequest  $callback
     *
     * @throws OrderRevisionRefused
     */
    protected function underPaymentLock(WholesaleChangeRequest $change, Closure $callback): WholesaleChangeRequest
    {
        if ($change->payment_id === null) {
            return $callback();
        }

        try {
            return $this->lock->run(key: 'payment:settle:'.$change->payment_id, callback: $callback, ttlSeconds: 30, waitSeconds: 10);
        } catch (LockTimeout) {
            throw OrderRevisionRefused::busy();
        }
    }
}
