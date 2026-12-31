<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Actions\RefundPaymentToWallet;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Notification\Enums\StaffQueue;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\RevisionAdjustmentKind;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevisionAdjustment;
use App\Domain\Order\Queries\WholesaleOrderPayments;
use App\Domain\PlatformFee\Data\PlatformFeePart;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Open the refund a partial delivery of an online-paid order owes its
 * customer (D67): what they paid for the goods they did not keep.
 *
 * The existing refund process takes it from there (D17): an administrator
 * decides it, the gateway that took the money sends it back, and only its
 * confirmation completes it. Until then the Partner's profit on the kept
 * goods waits (`refund_open`).
 *
 * **A wholesale order's goes into the business's wallet instead (D159)**, once it is
 * approved and sent, as one never delivered does ({@see RequestUndeliveredRefund}).
 *
 * Only Banij's own gateway payments: a payment on the Partner's own gateway
 * was the Partner's to refund (D36). One refund at a time: while a refund on
 * the payment is still open, a corrected outcome opens no second one.
 */
class RequestPartialDeliveryRefund
{
    public function __construct(
        protected RefundableAmount $refundable,
        protected WholesaleOrderPayments $wholesalePayments,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * The refund opened, or null when there is nothing for Banij to refund here.
     * A wholesale order changed after it was paid for has a payment for each
     * change that added to it (D71): one request for each, the newest undone
     * first, until the amount is covered. The last opened is returned.
     *
     * @param  PlatformFeePart|null  $fee  how much of it is a wholesale order's Platform fee (D140)
     */
    public function handle(User $actor, Order $order, Money $amount, ?PlatformFeePart $fee = null): ?RefundRequest
    {
        $payments = $order->source === OrderSource::ErpWholesale
            ? $this->wholesalePayments->settled($order, lock: true)
            : Payment::query()->whereKey($order->payment_id)->lockForUpdate()->get();
        $payments = $payments->filter(fn (Payment $payment) => $payment->gateway !== null && ! $payment->isPartnerOwned()
            && ($payment->status->isSettled() || $payment->status === PaymentStatus::PartiallyRefunded));

        $open = RefundRequest::query()
            ->whereIn('payment_id', $payments->pluck('id'))
            ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value, RefundStatus::Failed->value])
            ->lockForUpdate()
            ->get();

        // What an edit left to give back (D38) is money of its own, owed besides this.
        $fromEdits = OrderRevisionAdjustment::query()
            ->where('kind', RevisionAdjustmentKind::RefundRequest->value)
            ->where('subject_type', (new RefundRequest)->getMorphClass())
            ->whereIn('subject_id', $open->pluck('id'))
            ->pluck('subject_id');

        if ($open->contains(fn (RefundRequest $refund) => ! $fromEdits->contains($refund->id))) {
            return null;
        }

        // Only one may wait for a decision on a payment, so one nobody has decided yet is
        // joined to this: closed, and its amount asked for here as well (D75).
        foreach ($open->filter(fn (RefundRequest $refund) => $refund->isOpen()) as $edit) {
            $edit->transitionTo(RefundStatus::Rejected);
            $edit->forceFill([
                'decided_by' => $actor->id,
                'decided_at' => CarbonImmutable::now(),
                'decision_note' => __('refunds.joined_instead'),
            ])->save();
            $amount = $amount->plus($edit->amount);
        }

        $left = $amount;
        $parts = [];

        foreach ($payments as $payment) {
            $remaining = $this->refundable->handle($payment);
            $part = $left->greaterThan($remaining) ? $remaining : $left;

            if ($part->isPositive()) {
                $parts[] = [$payment, $part];
                $left = $left->minus($part);
            }
        }

        $fees = $fee?->within($amount->minus($left))?->among(array_column($parts, 1)) ?? [];
        $opened = null;

        foreach ($parts as $position => [$payment, $part]) {
            $opened = $this->open($actor, $order, $payment, $part, $fees[$position] ?? null);
        }

        return $opened;
    }

    protected function open(User $actor, Order $order, Payment $payment, Money $amount, ?PlatformFeePart $fee): RefundRequest
    {
        /** @var RefundRequest $refund */
        $refund = RefundRequest::create([
            'payment_id' => $payment->id,
            'business_account_id' => $payment->business_account_id,
            'allocation_type' => $order->source === OrderSource::ErpWholesale ? AllocationType::WholesaleGoods : AllocationType::WebsiteGoods,
            'amount' => $amount,
            'currency_code' => $amount->currency->value,
            'refundability' => Refundability::Always,
            'status' => RefundStatus::Requested,
            'gateway' => RefundPaymentToWallet::takesUndelivered($order) ? WalletPaymentMethod::NAME : null,
            'reason' => __('delivery_outcome.partial_refund_reason', ['order' => $order->reference]),
            'requested_by' => $actor->id,
            ...($fee?->forRequest() ?? []),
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

        DB::afterCommit(fn () => StaffQueue::RefundRequest->announce($refund));

        return $refund;
    }
}
