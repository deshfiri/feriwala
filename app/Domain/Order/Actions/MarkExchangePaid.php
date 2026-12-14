<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\ReturnCaseType;
use App\Domain\Order\ExchangePayments;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * A customer's online payment for an exchange arrived (D35, amended
 * 2027-01-16): what they owed is collected, and the replacement, which waited
 * for it, may be booked and sent ({@see DispatchGate}).
 *
 * Only when what arrived covers what the case says they owe now. Less than
 * that is not collected: the replacement keeps waiting and the shortfall is
 * recorded for Finance. More is collected, and the excess recorded to be given
 * back. Money that arrives for an exchange that was called off, or that was
 * already collected another way, never marks anything collected: it is left
 * paid and recorded as to be given back, as Finance does by hand for any paid
 * order that is cancelled. The case's payment card shows each of these.
 *
 * Once: the case is collected once, and each payment is recorded once, so a
 * settlement retried by the gateway's notification, its redirect or the
 * catch-up sweep moves nothing twice.
 */
class MarkExchangePaid
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected ExchangePayments $payments,
        protected LogManager $log,
    ) {}

    public function handle(Payment $payment): void
    {
        $case = $payment->payable instanceof OrderReturn ? $payment->payable : null;

        // Only money that arrived counts towards what is owed.
        if ($case === null || $payment->purpose !== PaymentPurpose::ExchangeDifference || ! $payment->status->isSettled()) {
            return;
        }

        /** @var array{0: string, 1: OrderReturn, 2: Order|null, 3: Money} $answer */
        $answer = $this->database->transaction(function () use ($case, $payment): array {
            /** @var OrderReturn $locked */
            $locked = OrderReturn::query()->lockForUpdate()->findOrFail($case->id);
            $order = $locked->exchange_order_id === null ? null : Order::query()->find($locked->exchange_order_id);
            $due = $locked->exchange_customer_due;
            $received = $this->payments->received($locked);

            // Refused, withdrawn or failed at inspection while the money was on its way.
            if ($locked->isCalledOff() || $order?->status === OrderStatus::Cancelled) {
                return ['called_off', $locked, $order, $received];
            }

            if ($locked->exchange_difference_state === 'collected') {
                // The payment that collected it, seen again.
                if ($this->recorded('order_return.exchange_paid_online', OrderReturn::class, $locked->id, $payment)) {
                    return ['done', $locked, $order, $received];
                }

                // Collected already: by the courier, the shop, or another payment.
                return ['already_collected', $locked, $order, $received];
            }

            if ($locked->exchange_difference_state !== 'collection_pending'
                || $locked->exchange_payment_method !== ExchangePaymentMethod::Online
                || $due === null || ! $due->isPositive()) {
                return ['nothing_owed', $locked, $order, $received];
            }

            if ($received->lessThan($due)) {
                return ['short', $locked, $order, $received];
            }

            // Banij's gateway took it: the share is worked out on what Banij received.
            $locked->forceFill(['exchange_difference_state' => 'collected', 'exchange_collected_by' => 'gateway'])->save();

            // Written with the move, so the payment that collected is always known.
            $this->audit->handle(new AuditEntry(
                action: 'order_return.exchange_paid_online',
                actorId: null,
                auditableType: OrderReturn::class,
                auditableId: $locked->id,
                after: ['reference' => $locked->reference, 'payment' => $payment->reference, 'amount' => $payment->amount->toDecimal(), 'due' => $due->toDecimal()],
                accountId: $payment->business_account_id,
                module: 'order',
            ));

            return [$received->greaterThan($due) ? 'over' : 'done', $locked, $order, $received];
        });

        [$outcome, $locked, $order, $received] = $answer;

        match ($outcome) {
            'short', 'over' => $this->recordMismatch($payment, $locked, $received),
            'called_off', 'already_collected', 'nothing_owed' => $this->recordGiveBack($payment, $locked, $order, $outcome),
            default => null,
        };
    }

    /**
     * The repair for a settlement that recorded the money and stopped before the
     * case ({@see SettlePayment::applyPurpose()}): every exchange still waiting
     * for its online payment while one has arrived is looked at again, the same
     * idempotent way. Run by the unpaid-order sweep, every minute.
     *
     * @return int how many cases were collected
     */
    public function catchUp(): int
    {
        $collected = 0;

        OrderReturn::query()
            ->where('case_type', ReturnCaseType::Exchange->value)
            ->where('exchange_payment_method', ExchangePaymentMethod::Online->value)
            ->where('exchange_difference_state', 'collection_pending')
            ->whereNotIn('status', OrderReturn::CALLED_OFF)
            ->whereIn('id', Payment::query()
                ->select('payable_id')
                ->where('purpose', PaymentPurpose::ExchangeDifference->value)
                ->where('payable_type', (new OrderReturn)->getMorphClass())
                ->whereIn('status', ExchangePayments::SETTLED))
            ->chunkById(100, function ($cases) use (&$collected) {
                /** @var OrderReturn $case */
                foreach ($cases as $case) {
                    try {
                        foreach ($this->payments->settled($case) as $payment) {
                            $this->handle($payment);
                        }

                        if ($case->refresh()->exchange_difference_state === 'collected') {
                            $collected++;
                        }
                    } catch (Throwable $throwable) {
                        $this->log->channel('payment')->error('Could not record a settled exchange payment on its case', [
                            'case' => $case->reference,
                            'error' => $throwable->getMessage(),
                        ]);
                    }
                }
            });

        return $collected;
    }

    /**
     * What arrived is not what the case says is owed: less (not collected), or
     * more (collected, the rest to be given back). For Finance, once per payment.
     */
    protected function recordMismatch(Payment $payment, OrderReturn $case, Money $received): void
    {
        if ($this->recorded('order_return.exchange_payment_mismatch', OrderReturn::class, $case->id, $payment)) {
            return;
        }

        $due = $case->exchange_customer_due ?? Money::zero($received->currency);
        $short = $received->lessThan($due);

        $this->audit->handle(new AuditEntry(
            action: 'order_return.exchange_payment_mismatch',
            actorId: null,
            auditableType: OrderReturn::class,
            auditableId: $case->id,
            after: [
                'reference' => $case->reference,
                'payment' => $payment->reference,
                'received' => $received->toDecimal(),
                'due' => $due->toDecimal(),
                $short ? 'short' : 'excess' => ($short ? $due->minus($received) : $received->minus($due))->toDecimal(),
            ],
            reason: $short
                ? 'The customer paid less online than the exchange now owes; the replacement waits.'
                : 'The customer paid more online than the exchange now owes; the excess is to be given back.',
            accountId: $payment->business_account_id,
            module: 'return',
            isSensitive: true,
        ));

        $this->log->channel('payment')->warning('An exchange payment does not match what its case owes', [
            'case' => $case->reference,
            'payment' => $payment->reference,
            'received' => $received->toDecimal(),
            'due' => $due->toDecimal(),
        ]);
    }

    /**
     * Money that is not owed: the exchange was called off, or was already
     * collected another way. Left paid, and recorded as to be given back, once.
     */
    protected function recordGiveBack(Payment $payment, OrderReturn $case, ?Order $order, string $why): void
    {
        $type = $order === null ? OrderReturn::class : Order::class;
        $id = $order === null ? $case->id : $order->id;

        if ($this->recorded('exchange_order.paid_refund_needed', $type, $id, $payment)) {
            return;
        }

        $this->audit->handle(new AuditEntry(
            action: 'exchange_order.paid_refund_needed',
            actorId: null,
            auditableType: $type,
            auditableId: $id,
            after: [
                'reference' => $order === null ? $case->reference : $order->reference,
                'case' => $case->reference,
                'payment' => $payment->reference,
                'amount' => $payment->amount->toDecimal(),
                'why' => $why,
            ],
            reason: match ($why) {
                'called_off' => 'Paid online after the exchange was called off.',
                'already_collected' => 'Paid online for an exchange already collected.',
                default => 'Paid online for an exchange that no longer owes anything online.',
            },
            accountId: $payment->business_account_id,
            module: 'return',
        ));

        $this->log->channel('payment')->warning('An exchange payment arrived that is to be given back', [
            'case' => $case->reference,
            'payment' => $payment->reference,
            'why' => $why,
        ]);
    }

    /**
     * Whether this payment has already been recorded under `$action`.
     */
    protected function recorded(string $action, string $type, int $id, Payment $payment): bool
    {
        return AuditLog::query()
            ->where('auditable_type', $type)
            ->where('auditable_id', $id)
            ->where('action', $action)
            ->where('after->payment', $payment->reference)
            ->exists();
    }
}
