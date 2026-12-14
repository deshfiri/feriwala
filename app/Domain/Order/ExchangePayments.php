<?php

namespace App\Domain\Order;

use App\Domain\Billing\Actions\ExpireUnpaidPayments;
use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Models\OrderReturn;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a customer pays online for an exchange (D35, amended 2027-01-16): the
 * payments kept on its case, and the rules that keep them honest.
 *
 * One open at a time, and only ever for what the case says the customer owes
 * now: one made for an amount the case no longer owes, or whose time has run
 * out, is closed through its status map before another is made. A payment in
 * flight (handed to the gateway, not yet answered) is never closed or replaced:
 * whatever changes what is owed waits for its answer.
 */
class ExchangePayments
{
    /** The statuses a payment can still be paid from. */
    public const PAYABLE = [PaymentStatus::Draft, PaymentStatus::Initiated];

    /** The statuses whose money arrived. */
    public const SETTLED = [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded];

    public function __construct(
        protected DistributedLock $lock,
        protected RefundableAmount $refundable,
    ) {}

    /**
     * @return Builder<Payment>
     */
    public function of(OrderReturn $case): Builder
    {
        return Payment::query()
            ->where('purpose', PaymentPurpose::ExchangeDifference->value)
            ->where('payable_type', $case->getMorphClass())
            ->where('payable_id', $case->getKey());
    }

    /**
     * Run `$callback` holding the settlement lock of every payment of the case
     * that is still open — taken before any row is locked, as
     * {@see SettlePayment} takes it, so a gateway's confirmation and a change to
     * what is owed queue rather than race. Lowest id first, so two callers never
     * wait on each other.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws LockTimeout when a settlement is holding one of them
     */
    public function underSettlementLocks(OrderReturn $case, Closure $callback): mixed
    {
        /** @var list<int> $ids */
        $ids = $this->of($case)->whereIn('status', PaymentStatus::open())->orderBy('id')->pluck('id')->all();

        return $this->holding($ids, $callback);
    }

    /**
     * Whether a payment is in flight: handed to the gateway for confirmation, and
     * not yet answered either way.
     */
    public function inFlight(OrderReturn $case): bool
    {
        return $this->of($case)->where('status', PaymentStatus::Pending->value)->exists();
    }

    /**
     * Whether money has arrived for the exchange online, whatever became of it since.
     */
    public function hasReceived(OrderReturn $case): bool
    {
        return $this->of($case)->whereIn('status', self::SETTLED)->exists();
    }

    /**
     * @return Collection<int, Payment> the payments whose money arrived, oldest first
     */
    public function settled(OrderReturn $case): Collection
    {
        return $this->of($case)->whereIn('status', self::SETTLED)->orderBy('id')->get();
    }

    /**
     * What the customer has paid online for the exchange and not been given
     * back: every settled payment, less what has been refunded from it.
     */
    public function received(OrderReturn $case): Money
    {
        $total = Money::zero($case->exchange_customer_due?->currency);

        foreach ($this->settled($case) as $payment) {
            $total = $total->plus($this->refundable->handle($payment));
        }

        return $total;
    }

    /**
     * The newest payment, if it can still be paid for exactly `$due`: open,
     * within its time, and for that amount. Any other is no payment for what
     * the customer owes now.
     */
    public function fitting(OrderReturn $case, Money $due): ?Payment
    {
        /** @var Payment|null $latest */
        $latest = $this->of($case)->latest('id')->first();

        return $latest !== null
            && in_array($latest->status, self::PAYABLE, true)
            && $latest->expires_at !== null && $latest->expires_at->isFuture()
            && $latest->amount->equals($due)
                ? $latest
                : null;
    }

    /**
     * Close every payment of the case that could still be paid, but `$keep`:
     * cancelled through its status map, its idempotency key released with it,
     * as an expired checkout's is ({@see ExpireUnpaidPayments}). A payment in
     * flight or settled is never touched.
     *
     * Inside the caller's transaction, under {@see underSettlementLocks()}.
     *
     * @return int how many were closed
     */
    public function closeOpen(OrderReturn $case, ?Payment $keep = null): int
    {
        $open = $this->of($case)
            ->whereIn('status', self::PAYABLE)
            ->when($keep !== null, fn (Builder $query) => $query->whereKeyNot($keep?->id))
            ->lockForUpdate()
            ->get();

        $closed = 0;

        foreach ($open as $payment) {
            if (! $payment->canTransitionTo(PaymentStatus::Cancelled)) {
                continue;
            }

            $payment->transitionTo(PaymentStatus::Cancelled);
            $payment->forceFill(['cancelled_at' => CarbonImmutable::now(), 'idempotency_key' => null])->save();
            $closed++;
        }

        return $closed;
    }

    /**
     * @template TReturn
     *
     * @param  list<int>  $ids
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    protected function holding(array $ids, Closure $callback): mixed
    {
        if ($ids === []) {
            return $callback();
        }

        $id = array_shift($ids);

        return $this->lock->run(
            key: 'payment:settle:'.$id,
            callback: fn () => $this->holding($ids, $callback),
            ttlSeconds: 30,
            waitSeconds: 10,
        );
    }
}
