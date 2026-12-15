<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Enums\WholesaleChangeStatus;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Models\User;
use App\Notifications\Orders\WholesaleChangeNotApplied;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * Apply a change that was waiting for money, once the money is there (D70).
 *
 * Everything is checked again from the beginning by {@see AmendWholesaleOrder}:
 * the order's revision, its step, the stock, the prices and the wallet. And it
 * must still come to exactly what the business agreed to: a product that costs
 * more now is never charged for silently.
 *
 *   - **From the wallet**, when the business says so after adding money. What is
 *     refused leaves the change waiting, with the reason.
 *   - **Paid online**, when the gateway's confirmation settles the payment. The
 *     money is real whatever became of the order meanwhile, so a change that can
 *     no longer be applied gives all of it back to the business's wallet, in the
 *     same breath, and tells them why.
 *
 * Idempotent: a change already applied or given back is left as it is, whoever
 * asks again — a repeated callback, the sweep, or a second click.
 */
class FinishWholesaleChange
{
    /** Refusals that are about this moment, not the change: tried again by the sweep. */
    private const PASSING = ['busy'];

    public function __construct(
        protected AmendWholesaleOrder $amend,
        protected CloseWholesaleChange $close,
        protected RefundWholesaleOrder $refund,
        protected DatabaseManager $database,
        protected LogManager $log,
    ) {}

    /**
     * @param  Money  $agreed  the total the business was shown when it pressed the button
     *
     * @throws OrderRevisionRefused
     */
    public function fromWallet(User $actor, WholesaleChangeRequest $change, Money $agreed): OrderRevision
    {
        return $this->database->transaction(function () use ($actor, $change, $agreed): OrderRevision {
            $locked = WholesaleChangeRequest::query()->lockForUpdate()->findOrFail($change->id);

            if ($locked->status === WholesaleChangeStatus::Applied && $locked->revision !== null) {
                return $locked->revision;
            }

            if ($locked->status !== WholesaleChangeStatus::Saved) {
                throw OrderRevisionRefused::because('change_not_open');
            }

            $revision = $this->amend->handleForAccount($actor, $locked->order, $locked->amendment(), agreed: $agreed);
            $this->applied($locked, $revision);

            return $revision;
        });
    }

    /** The gateway confirmed the payment a change was waiting for. */
    public function paid(Payment $payment): void
    {
        $change = WholesaleChangeRequest::query()->where('payment_id', $payment->id)->first();

        if ($change === null || ! $payment->status->isSettled()) {
            return;
        }

        try {
            $this->database->transaction(function () use ($change, $payment): void {
                $locked = WholesaleChangeRequest::query()->lockForUpdate()->findOrFail($change->id);

                if ($locked->status !== WholesaleChangeStatus::AwaitingPayment) {
                    return;
                }

                // What was set aside is spent by the change itself, in this same transaction.
                $this->close->releaseClaim($locked);
                $revision = $this->amend->handleForAccount($locked->requestedBy, $locked->order, $locked->amendment(), paidOnline: $payment, agreed: $locked->total_after);
                $this->applied($locked, $revision);
            });
        } catch (OrderRevisionRefused $refused) {
            if (in_array($refused->refusal, self::PASSING, true)) {
                throw $refused;
            }

            $this->giveBack($change, $payment, $refused->getMessage());
        }
    }

    /**
     * Changes whose payment arrived and whose settlement stopped before them.
     *
     * @return int how many were finished
     */
    public function catchUp(): int
    {
        $finished = 0;

        WholesaleChangeRequest::query()
            ->where('status', WholesaleChangeStatus::AwaitingPayment->value)
            ->whereHas('payment', fn ($query) => $query->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value]))
            ->with('payment')
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->each(function (WholesaleChangeRequest $change) use (&$finished): void {
                try {
                    if ($change->payment !== null) {
                        $this->paid($change->payment);
                        $finished++;
                    }
                } catch (Throwable $throwable) {
                    $this->log->channel('payment')->error('Could not finish a paid wholesale change', [
                        'change' => $change->public_id, 'error' => $throwable->getMessage(),
                    ]);
                }
            });

        return $finished;
    }

    protected function applied(WholesaleChangeRequest $change, OrderRevision $revision): void
    {
        $change->transitionTo(WholesaleChangeStatus::Applied);
        $change->forceFill(['order_revision_id' => $revision->id, 'closed_at' => CarbonImmutable::now()])->save();
    }

    protected function giveBack(WholesaleChangeRequest $change, Payment $payment, string $why): void
    {
        $this->database->transaction(function () use ($change, $payment, $why): void {
            $locked = WholesaleChangeRequest::query()->lockForUpdate()->findOrFail($change->id);

            if ($locked->status !== WholesaleChangeStatus::AwaitingPayment) {
                return;
            }

            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail($locked->order_id);

            $this->close->releaseClaim($locked);
            $this->refund->payment(
                $order,
                $payment,
                'The change it paid for could no longer be made: '.$why,
                'Paid online for a change that could no longer be applied; returned to the business\'s wallet.',
                'wholesale-change-returned:'.$locked->public_id,
            );

            $locked->transitionTo(WholesaleChangeStatus::Refunded);
            $locked->forceFill(['closed_at' => CarbonImmutable::now(), 'closed_reason' => $why])->save();

            $owner = $order->businessAccount->owner;

            if ($owner instanceof User) {
                $this->database->connection()->afterCommit(fn () => rescue(fn () => $owner->notify(new WholesaleChangeNotApplied($order, $payment->amount))));
            }
        });
    }
}
