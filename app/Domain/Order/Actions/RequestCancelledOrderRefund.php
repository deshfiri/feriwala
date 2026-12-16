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
use App\Domain\Notification\Enums\StaffQueue;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;

/**
 * Open the refund a cancelled storefront order owes its customer (D75): everything
 * they paid that has not gone back yet. The order waits at Refund pending until the
 * money is back ({@see SyncCancelledOrderRefund}).
 *
 * Found 2026-12-16: the customer was told their payment would be refunded, and
 * nothing was ever opened for anybody to do it.
 *
 * Not for a payment on the Partner's own gateway: that is the Partner's to refund
 * (D36). Asked twice, it opens one.
 */
class RequestCancelledOrderRefund
{
    public function __construct(
        protected RefundableAmount $refundable,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function handle(Order $order, ?User $actor, string $reason): ?RefundRequest
    {
        return $this->database->transaction(function () use ($order, $actor, $reason): ?RefundRequest {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->source !== OrderSource::Website || $locked->cancelled_at === null || $locked->status !== OrderStatus::RefundPending) {
                return null;
            }

            /** @var Payment|null $payment */
            $payment = Payment::query()->whereKey($locked->payment_id)->lockForUpdate()->first();

            if ($payment === null || $payment->gateway === null || $payment->isPartnerOwned()
                || (! $payment->status->isSettled() && $payment->status !== PaymentStatus::PartiallyRefunded)) {
                return null;
            }

            if ($this->opened($locked) !== null) {
                return null;
            }

            // A refund of part of it that nobody has given back, as after an edit: all of
            // it goes back now, so that one is closed rather than paid as well.
            RefundRequest::query()
                ->where('payment_id', $payment->id)
                ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value, RefundStatus::Failed->value])
                ->lockForUpdate()
                ->get()
                ->filter(fn (RefundRequest $smaller) => $smaller->canBeRejected())
                ->each(function (RefundRequest $smaller) use ($actor): void {
                    $smaller->transitionTo(RefundStatus::Rejected);
                    $smaller->forceFill([
                        'decided_by' => $actor?->id,
                        'decided_at' => CarbonImmutable::now(),
                        'decision_note' => __('refunds.cancelled_instead'),
                    ])->save();
                });

            $amount = $this->refundable->handle($payment);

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
                'reason' => __('refunds.cancelled_reason', ['order' => $locked->reference, 'reason' => $reason]),
                'requested_by' => $actor?->id,
            ]);

            $this->audit->handle(new AuditEntry(
                action: 'order.cancellation_refund_requested',
                actorId: $actor?->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                after: ['order' => $locked->reference, 'refund' => $refund->public_id, 'amount' => $amount->toDecimal()],
                module: 'order',
            ));

            DB::afterCommit(fn () => StaffQueue::RefundRequest->announce($refund));

            return $refund;
        });
    }

    /** The refund of the cancellation that is not finished. One refused may be asked for again. */
    public function opened(Order $order): ?RefundRequest
    {
        return RefundRequest::query()
            ->where('payment_id', $order->payment_id)
            ->where('created_at', '>=', $order->cancelled_at)
            ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value, RefundStatus::Failed->value])
            ->orderBy('id')
            ->first();
    }
}
