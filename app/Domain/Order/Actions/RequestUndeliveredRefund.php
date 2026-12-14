<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Domain\Order\Queries\DeliveryOutcomeSettlement;
use App\Models\User;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Open the refund of an online-paid order that was never delivered, because
 * the customer asked for their money back (D56).
 *
 * **Never automatic, and never money moving by itself.** An undelivered order
 * is sent again first where that is possible; a refund starts only when staff
 * say the customer asked for one. It opens a refund request for everything the
 * customer paid for the order — the goods and the delivery — and the existing
 * refund process takes it from there: an administrator decides it (D17), the
 * gateway that took the money sends it back, and only its confirmation
 * completes it. {@see SyncUndeliveredRefund} carries the answer back to the
 * order.
 *
 * Only Banij's own gateway payments can be refunded here. A payment taken on a
 * Partner's own gateway was the Partner's (D36), and cash on delivery was never
 * collected for an undelivered order.
 */
class RequestUndeliveredRefund
{
    /** Where an undelivered order can be while its customer asks for their money back. */
    public const UNDELIVERED = [
        OrderDeliveryStatus::FailedDelivery,
        OrderDeliveryStatus::ReturnRequested,
        OrderDeliveryStatus::Returned,
    ];

    public function __construct(
        protected DatabaseManager $database,
        protected DeliveryOutcomeSettlement $settlement,
        protected RefundableAmount $refundable,
        protected RecordAuditLog $audit,
    ) {}

    public function handle(User $actor, Order $order, string $reason): OrderUndeliveredRefund
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('undelivered.refused.reason_required'));
        }

        return $this->database->transaction(function () use ($actor, $order, $reason) {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->with('payment')->findOrFail($order->id);

            if (($refusal = $this->refusal($locked)) !== null) {
                throw new InvalidArgumentException($refusal);
            }

            /** @var Payment $payment */
            $payment = Payment::query()->lockForUpdate()->findOrFail($locked->payment_id);
            $amount = $this->amount($locked, $payment);

            if (! $amount->isPositive()) {
                throw new InvalidArgumentException(__('undelivered.refused.nothing_to_refund'));
            }

            /** @var RefundRequest $refund */
            $refund = RefundRequest::create([
                'payment_id' => $payment->id,
                'business_account_id' => $payment->business_account_id,
                // "Send my stock to me" paid only its delivery charge (2026-12-15).
                'allocation_type' => match (true) {
                    $locked->shipsPartnerStock() => AllocationType::DeliveryCharge,
                    $payment->purpose === PaymentPurpose::WholesaleOrder => AllocationType::WholesaleGoods,
                    default => AllocationType::WebsiteGoods,
                },
                'amount' => $amount,
                'currency_code' => $amount->currency->value,
                'refundability' => Refundability::Always,
                'status' => RefundStatus::Requested,
                'reason' => __('undelivered.refund_reason', ['order' => $locked->reference, 'reason' => $reason]),
                'requested_by' => $actor->id,
            ]);

            /** @var OrderUndeliveredRefund $row */
            $row = OrderUndeliveredRefund::create([
                'order_id' => $locked->id,
                'refund_request_id' => $refund->id,
                'amount' => $amount,
                'currency_code' => $amount->currency->value,
                'reason' => $reason,
                'status' => UndeliveredRefundStatus::Requested,
                'actor_id' => $actor->id,
            ]);

            $this->audit->handle(new AuditEntry(
                action: 'order.undelivered_refund_requested',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                before: ['delivery_status' => $locked->delivery_status->value],
                after: [
                    'order' => $locked->reference,
                    'refund' => $refund->public_id,
                    'amount' => $amount->toDecimal(),
                    'reason' => $reason,
                ],
                module: 'order',
            ));

            return $row;
        });
    }

    /**
     * Why this order's customer cannot be refunded here right now, or null when they can.
     */
    public function refusal(Order $order): ?string
    {
        $payment = $order->payment;

        if ($payment === null || $payment->gateway === null) {
            return __('undelivered.refused.not_online');
        }

        if ($payment->isPartnerOwned()) {
            return __('undelivered.refused.partner_gateway');
        }

        if (! $payment->status->isSettled() && $payment->status !== PaymentStatus::PartiallyRefunded) {
            return __('undelivered.refused.not_settled');
        }

        if (! in_array($order->delivery_status, self::UNDELIVERED, true) || $this->settlement->wasDelivered($order)) {
            return __('undelivered.refused.not_undelivered');
        }

        if (OrderUndeliveredRefund::liveFor($order) !== null) {
            return __('undelivered.refused.refund_open');
        }

        return null;
    }

    /**
     * Everything the customer paid for the order — goods and delivery — and never
     * more than is still refundable on the payment.
     */
    public function amount(Order $order, Payment $payment): Money
    {
        $remaining = $this->refundable->handle($payment);

        return $order->total->greaterThan($remaining) ? $remaining : $order->total;
    }
}
