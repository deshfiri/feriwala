<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Carry what happened to an undelivered order's refund back to the order (D56).
 *
 * Runs whenever the refund request's status moves, whatever moved it: a
 * decision, the gateway's answer, or the sweep that asks a gateway later.
 *
 *   - **Processed**: the money went back. The order ends as Refunded, and the
 *     Partner's profit on it is cancelled.
 *   - **Rejected**: an administrator refused it. The order is undelivered again,
 *     to be sent again or refunded later.
 *   - **Failed**: the gateway said no. It can be sent again under the same
 *     decision; the order says so.
 *
 * Idempotent: a move already reflected changes nothing.
 */
class SyncUndeliveredRefund
{
    public function __construct(
        protected RecordDeliveryOutcome $outcomes,
        protected AdvanceOrderDeliveryStatus $advance,
        protected SettleStorefrontProfit $profits,
        protected RecordAuditLog $audit,
    ) {}

    public function handle(RefundRequest $refund): void
    {
        /** @var OrderUndeliveredRefund|null $row */
        $row = OrderUndeliveredRefund::forRequest($refund);

        if ($row === null) {
            return;
        }

        /** @var OrderUndeliveredRefund $row */
        $row = OrderUndeliveredRefund::query()->lockForUpdate()->findOrFail($row->id);

        // Paid in several payments, it has a request for each (D71): the order follows
        // all of them, and is over only when the last one is.
        $requests = $row->allRequests();
        $returned = $requests->filter(fn (RefundRequest $request) => $request->status === RefundStatus::Processed);
        $open = fn (RefundStatus $status) => $requests->contains(fn (RefundRequest $request) => $request->status === $status);

        $status = match (true) {
            $open(RefundStatus::Requested), $open(RefundStatus::Approved) => UndeliveredRefundStatus::Requested,
            $open(RefundStatus::Failed) => UndeliveredRefundStatus::Failed,
            $returned->isNotEmpty() => UndeliveredRefundStatus::Completed,
            default => UndeliveredRefundStatus::Rejected,
        };
        $amount = $returned->reduce(fn (Money $sum, RefundRequest $request) => $sum->plus($request->amount), Money::zero($row->amount->currency));

        if ($row->status === $status) {
            return;
        }

        $before = $row->status;

        $row->forceFill([
            'status' => $status,
            'completed_at' => $status === UndeliveredRefundStatus::Completed ? CarbonImmutable::now() : null,
        ])->save();

        /** @var Order $order */
        $order = Order::query()->lockForUpdate()->findOrFail($row->order_id);
        $actor = $refund->decided_by !== null ? User::query()->find($refund->decided_by) : $row->actor;

        if ($status === UndeliveredRefundStatus::Completed) {
            $reason = __('undelivered.history.refunded', ['amount' => $amount->toDecimal()]);

            // Refunded is where it ends: steps on the way are passed, never a parcel sent (2026-12-18).
            foreach ($this->outcomes->path($order->delivery_status, OrderDeliveryStatus::Refunded) as $step) {
                $this->advance->handle($order->refresh(), $step, $actor, $reason, endingAt: OrderDeliveryStatus::Refunded);
            }
        }

        $this->audit->handle(new AuditEntry(
            action: 'order.undelivered_refund_'.$status->value,
            actorId: $actor?->id,
            auditableType: Order::class,
            auditableId: $order->id,
            before: ['status' => $before->value],
            after: [
                'order' => $order->reference,
                'refund' => $refund->public_id,
                'status' => $status->value,
                'amount' => ($status === UndeliveredRefundStatus::Completed ? $amount : $row->amount)->toDecimal(),
            ],
            module: 'order',
        ));

        $this->profits->syncAfterCommit($order->refresh());
    }
}
