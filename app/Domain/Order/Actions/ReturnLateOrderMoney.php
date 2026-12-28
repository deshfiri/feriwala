<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Actions\RecordPaymentLog;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLog;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\UnpaidOrderCancellation;
use App\Domain\Order\Models\Order;
use App\Models\User;
use App\Notifications\Orders\LateOrderPaymentReturned;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Give back money that arrived for an order that had already been cancelled (D146).
 *
 * The order is over: its stock is back on sale, and it is not revived. The money goes
 * back the way it does when a paid order is cancelled:
 *
 *   - a **wholesale order's**, to the business's wallet at once, as withdrawable money
 *     (D34), and the business is told;
 *   - a **shop order's**, as a refund request for staff to send back to the customer
 *     (D75). The order waits at Refund pending until it is.
 *
 * Whatever the wallet had set aside for part of it (D138) went back when the order was
 * cancelled, so this is only ever what was paid online. No invoice, profit or Platform
 * fee follows: nothing was sold.
 *
 * Never a payment on a Partner's own gateway: Banij does not hold that money (D36).
 *
 * Runs inside the payment's settlement lock, which every caller holds. Safe to repeat:
 * an order already on its way to being refunded is left as it is.
 */
class ReturnLateOrderMoney
{
    /** Why the money goes back, for the record. */
    public const REASON = 'The payment arrived after the order was cancelled.';

    public function __construct(
        protected CancelUnpaidOrder $unpaidOrders,
        protected RefundWholesaleOrder $wholesaleRefunds,
        protected RequestCancelledOrderRefund $refundRequests,
        protected RecordAuditLog $audit,
        protected RecordPaymentLog $logs,
        protected DatabaseManager $database,
    ) {}

    /**
     * Whether the money of this payment goes back, as the order it was for is over.
     *
     * @param  bool  $lock  hold the order as it is until the caller's transaction ends
     */
    public static function isFor(Payment $payment, bool $lock = false): bool
    {
        if (! $payment->purpose->paysForOrder() || $payment->isPartnerOwned()) {
            return false;
        }

        return Order::query()
            ->where('payment_id', $payment->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first()?->status === OrderStatus::Cancelled;
    }

    /**
     * @return bool whether the money is on its way back; false leaves the payment as it is
     */
    public function handle(Payment $payment): bool
    {
        if (! $payment->purpose->paysForOrder() || $payment->isPartnerOwned()) {
            return false;
        }

        // Closed, and its order still waiting for it: the order is cancelled first, as the
        // minute sweep would.
        if ($payment->status === PaymentStatus::ReconciliationRequired) {
            $this->unpaidOrders->forPaymentWithinSettlement($payment, UnpaidOrderCancellation::PaymentCancelled);
        }

        if (! self::isFor($payment)) {
            return false;
        }

        $order = $this->database->transaction(function () use ($payment): ?Order {
            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->where('payment_id', $payment->id)->firstOrFail();

            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($order->status !== OrderStatus::Cancelled || ! $this->holdsMoney($locked)) {
                return null;
            }

            if ($locked->status === PaymentStatus::ReconciliationRequired) {
                $locked->transitionToPaidLate();
            }

            // On its way back, so no sweep needs to look for it again.
            $locked->forceFill(['late_money_waiting_at' => null])->save();

            match ($order->source) {
                OrderSource::ErpWholesale => $this->toWallet($order, $locked),
                OrderSource::Website => $this->toCustomer($order),
                default => throw new LogicException("Order {$order->reference} is not one whose late payment goes back by itself."),
            };

            $payment->setRawAttributes($locked->refresh()->getAttributes(), sync: true);

            return $order;
        });

        if ($order === null) {
            return false;
        }

        $this->logs->handle(
            gateway: (string) ($payment->gateway ?? 'manual'),
            direction: PaymentLog::OUTBOUND,
            event: 'settle',
            payment: $payment,
            amount: $payment->amount,
            outcome: $order->source === OrderSource::ErpWholesale ? 'late_money_in_wallet' : 'late_money_refund_opened',
            context: ['order' => $order->reference],
        );

        return true;
    }

    /** Verified money that arrived, before or after it was marked paid. */
    protected function holdsMoney(Payment $payment): bool
    {
        return $payment->status === PaymentStatus::ReconciliationRequired || $payment->status->isSettled();
    }

    /** What a business paid online for its own order: into its wallet, at once. */
    protected function toWallet(Order $order, Payment $payment): void
    {
        $order->moveTo(OrderStatus::RefundPending, StatusChange::bySystem(self::REASON), OrderStatusChangeSource::PaymentGateway);

        $refund = $this->wholesaleRefunds->payment(
            $order,
            $payment,
            self::REASON,
            'Paid online after the order was cancelled; returned to the business\'s wallet.',
            'late-order-payment:'.$payment->reference,
        );

        if ($refund === null) {
            throw new LogicException("Payment {$payment->reference} holds nothing to give back.");
        }

        $order->refresh()->moveTo(
            OrderStatus::Refunded,
            StatusChange::bySystem(self::REASON, 'orders.notes.late_payment_returned'),
            OrderStatusChangeSource::PaymentGateway,
        );

        $this->audit->handle(new AuditEntry(
            action: 'order.late_payment_returned',
            actorType: 'system',
            auditableType: 'order',
            auditableId: $order->id,
            after: [
                'reference' => $order->reference,
                'payment' => $payment->reference,
                'refund' => $refund->public_id,
                'amount' => $refund->amount->toDecimal(),
                'returned_to' => 'wallet',
            ],
            reason: self::REASON,
            accountId: $order->business_account_id,
        ));

        $owner = $order->businessAccount->owner;

        if ($owner instanceof User) {
            $notice = (new LateOrderPaymentReturned($order, $refund->amount))->locale($owner->locale);

            $this->database->connection()->afterCommit(fn () => rescue(fn () => $owner->notify($notice)));
        }
    }

    /** What a shop's customer paid: a refund for staff to send back the way it came. */
    protected function toCustomer(Order $order): void
    {
        $order->moveTo(
            OrderStatus::RefundPending,
            StatusChange::bySystem(self::REASON, 'store_orders.notes.late_payment'),
            OrderStatusChangeSource::PaymentGateway,
        );

        if ($this->refundRequests->handle($order, null, self::REASON) === null) {
            throw new LogicException("No refund could be opened for order {$order->reference}.");
        }
    }
}
