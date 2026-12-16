<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Support\StatusHistory\StatusChange;

/**
 * Carry a cancelled storefront order's refund back to it (D75): once all the
 * customer paid is back, the order is Refunded. Runs whenever a refund request
 * moves; one already there changes nothing.
 */
class SyncCancelledOrderRefund
{
    public function __construct(protected RefundableAmount $refundable) {}

    public function handle(RefundRequest $refund): void
    {
        if ($refund->status !== RefundStatus::Processed) {
            return;
        }

        /** @var Order|null $order */
        $order = Order::query()
            ->where('payment_id', $refund->payment_id)
            ->where('source', OrderSource::Website->value)
            ->where('status', OrderStatus::RefundPending->value)
            ->whereNotNull('cancelled_at')
            ->lockForUpdate()
            ->first();

        if ($order === null || ! $this->refundable->isFullyRefunded($refund->payment)) {
            return;
        }

        $order->moveTo(
            OrderStatus::Refunded,
            new StatusChange(actorId: $refund->sent_by, reason: __('refunds.order_refunded'), publicNote: 'store_orders.notes.refunded'),
            $refund->hand_note === null ? OrderStatusChangeSource::PaymentGateway : OrderStatusChangeSource::Staff,
        );
    }
}
