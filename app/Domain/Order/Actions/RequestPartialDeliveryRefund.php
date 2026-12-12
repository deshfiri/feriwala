<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Models\Order;
use App\Models\User;
use App\Support\Money\Money;

/**
 * Open the refund a partial delivery of an online-paid order owes its
 * customer (D67): what they paid for the goods they did not keep.
 *
 * The existing refund process takes it from there (D17): an administrator
 * decides it, the gateway that took the money sends it back, and only its
 * confirmation completes it. Until then the Partner's profit on the kept
 * goods waits (`refund_open`).
 *
 * Only Banij's own gateway payments: a payment on the Partner's own gateway
 * was the Partner's to refund (D36). One refund at a time: while a refund on
 * the payment is still open, a corrected outcome opens no second one.
 */
class RequestPartialDeliveryRefund
{
    public function __construct(
        protected RefundableAmount $refundable,
        protected RecordAuditLog $audit,
    ) {}

    /** The refund opened, or null when there is nothing for Banij to refund here. */
    public function handle(User $actor, Order $order, Money $amount): ?RefundRequest
    {
        $payment = $order->payment_id === null ? null : Payment::query()->lockForUpdate()->find($order->payment_id);

        if ($payment === null || $payment->gateway === null || $payment->isPartnerOwned()) {
            return null;
        }

        if (! $payment->status->isSettled() && $payment->status !== PaymentStatus::PartiallyRefunded) {
            return null;
        }

        $open = RefundRequest::query()
            ->where('payment_id', $payment->id)
            ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value])
            ->exists();

        if ($open) {
            return null;
        }

        $remaining = $this->refundable->handle($payment);
        $amount = $amount->greaterThan($remaining) ? $remaining : $amount;

        if (! $amount->isPositive()) {
            return null;
        }

        /** @var RefundRequest $refund */
        $refund = RefundRequest::create([
            'payment_id' => $payment->id,
            'business_account_id' => $payment->business_account_id,
            'allocation_type' => AllocationType::WebsiteGoods,
            'amount' => $amount,
            'currency_code' => $amount->currency->value,
            'refundability' => Refundability::Always,
            'status' => RefundStatus::Requested,
            'reason' => __('delivery_outcome.partial_refund_reason', ['order' => $order->reference]),
            'requested_by' => $actor->id,
        ]);

        $this->audit->handle(new AuditEntry(
            action: 'order.partial_delivery_refund_requested',
            actorId: $actor->id,
            auditableType: Order::class,
            auditableId: $order->id,
            after: [
                'order' => $order->reference,
                'refund' => $refund->public_id,
                'amount' => $amount->toDecimal(),
            ],
            module: 'order',
        ));

        return $refund;
    }
}
