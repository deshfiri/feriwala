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
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Domain\Order\Queries\DeliveryOutcomeSettlement;
use App\Domain\Order\Queries\WholesaleOrderPayments;
use App\Domain\Order\WholesalePlatformFee;
use App\Domain\PlatformFee\Data\PlatformFeePart;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Models\User;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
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
 * **A wholesale order's goes into the business's wallet instead (D159)**, once it is
 * approved and sent: what was paid online as withdrawable money, what was paid from
 * the wallet as the kind it was, as when a paid one is cancelled (D34).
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
        protected WholesaleOrderPayments $wholesalePayments,
        protected RecordAuditLog $audit,
        protected WholesalePlatformFee $platformFee,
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

            $parts = $this->parts($locked, lock: true);

            if ($parts === []) {
                throw new InvalidArgumentException(__('undelivered.refused.nothing_to_refund'));
            }

            $amount = $this->sum($locked, $parts);

            // One request per payment, each decided on its own. The order follows
            // the last: the payment it was placed with, unless nothing is left of it.
            // A wholesale order's Platform fee is in what it came to, and goes back with it (D140).
            $fees = $this->platformFee->whole($locked)?->within($amount)?->among(array_column($parts, 1)) ?? [];
            $refunds = array_map(fn (array $part, int $position): RefundRequest => $this->open($actor, $locked, $part[0], $part[1], $reason, $fees[$position] ?? null), $parts, array_keys($parts));
            $refund = $refunds[array_key_last($refunds)];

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
            $row->requests()->attach(array_map(fn (RefundRequest $opened): int => $opened->id, $refunds));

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

        if (OrderUndeliveredRefund::liveFor($order) !== null || $this->anotherIsOpen($order)) {
            return __('undelivered.refused.refund_open');
        }

        return null;
    }

    /** A refund of any of the order's payments that is not finished: this one would count its money twice. */
    protected function anotherIsOpen(Order $order): bool
    {
        $payments = $order->source === OrderSource::ErpWholesale
            ? $this->wholesalePayments->settled($order)->pluck('id')->all()
            : [$order->payment_id];

        return RefundRequest::query()
            ->whereIn('payment_id', $payments)
            ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value, RefundStatus::Failed->value])
            ->exists();
    }

    protected function open(User $actor, Order $order, Payment $payment, Money $amount, string $reason, ?PlatformFeePart $fee): RefundRequest
    {
        $refund = RefundRequest::create([
            'payment_id' => $payment->id,
            'business_account_id' => $payment->business_account_id,
            // "Send my stock to me" paid only its delivery charge (2026-12-15).
            'allocation_type' => match (true) {
                $order->shipsPartnerStock() => AllocationType::DeliveryCharge,
                $order->source === OrderSource::ErpWholesale => AllocationType::WholesaleGoods,
                default => AllocationType::WebsiteGoods,
            },
            'amount' => $amount,
            'currency_code' => $amount->currency->value,
            'refundability' => Refundability::Always,
            'status' => RefundStatus::Requested,
            'gateway' => RefundPaymentToWallet::takesUndelivered($order) ? WalletPaymentMethod::NAME : null,
            'reason' => __('undelivered.refund_reason', ['order' => $order->reference, 'reason' => $reason]),
            'requested_by' => $actor->id,
            ...($fee?->forRequest() ?? []),
        ]);

        DB::afterCommit(fn () => StaffQueue::RefundRequest->announce($refund));

        return $refund;
    }

    /**
     * Everything the customer paid for the order — goods and delivery — and never
     * more than is still refundable on what they paid it with.
     */
    public function amount(Order $order): Money
    {
        return $this->sum($order, $this->parts($order));
    }

    /**
     * What comes out of each payment. A wholesale order changed after it was paid
     * for has one for each change that added to it (D71), undone before the first.
     *
     * @return list<array{0: Payment, 1: Money}>
     */
    protected function parts(Order $order, bool $lock = false): array
    {
        $payments = $order->source === OrderSource::ErpWholesale
            ? $this->wholesalePayments->settled($order, $lock)
            : Payment::query()->whereKey($order->payment_id)->when($lock, fn ($query) => $query->lockForUpdate())->get();
        $left = $order->total;
        $parts = [];

        foreach ($payments as $payment) {
            $refundable = $this->refundable->handle($payment);
            $part = $refundable->greaterThan($left) ? $left : $refundable;

            if ($part->isPositive()) {
                $parts[] = [$payment, $part];
                $left = $left->minus($part);
            }
        }

        return $parts;
    }

    /**
     * @param  list<array{0: Payment, 1: Money}>  $parts
     */
    protected function sum(Order $order, array $parts): Money
    {
        return array_reduce($parts, fn (Money $sum, array $part) => $sum->plus($part[1]), Money::zero($order->total->currency));
    }
}
