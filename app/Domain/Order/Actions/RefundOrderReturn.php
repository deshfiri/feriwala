<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Exceptions\RefundRefused;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Notification\Enums\StaffQueue;
use App\Domain\Order\Enums\ReturnRefundState;
use App\Domain\Order\Enums\ReturnStatus;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\OrderReturnItem;
use App\Domain\Order\Queries\ReturnRefundAmount;
use App\Domain\Order\WholesalePlatformFee;
use App\Domain\PlatformFee\Data\PlatformFeePart;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Start the money going back for goods that have come back (§26.3, §28, D17,
 * P6-12, D35).
 *
 * **Never moves money itself, and never touches a wallet or the ledger.** A
 * return's refund is a refund like any other: this opens the request, for the
 * goods that actually arrived and nothing more, and the existing refund
 * machinery takes it from there — an administrator decides it (D17: every
 * refund is a decision), then it is sent to the gateway that took the money,
 * claimed before it is sent, idempotent on its own key, reversed in the ledger
 * only once the provider confirms. What happens to that request comes back to
 * the return through {@see SyncReturnRefund}.
 *
 * Two doors lead here. A return placed before the case workflow is refunded by
 * calling {@see handle()} once it is received. A case is refunded by
 * {@see StartReturnSettlement}, which opens it inside its own transaction —
 * after inspection has approved the goods — through {@see openFor()}, with any
 * adjustments staff approved added to what the goods are worth.
 *
 * **Cash on delivery is never refunded to a gateway.** The money was handed to
 * whoever delivered the parcel; it never came through a gateway and cannot go
 * back through one. Where it should go instead — cash, a wallet credit, a
 * mobile transfer — is not something the specification decides, and inventing
 * it would be deciding where a customer's money goes. So such a refund is
 * marked for **manual review**, with its amount worked out and recorded, and a
 * person settles it and says so ({@see SettleReturnRefundManually}). The same
 * applies to an online payment that never actually settled.
 *
 * Asked twice, it answers once: a return whose refund is already under way is
 * returned as it stands.
 */
class RefundOrderReturn
{
    public function __construct(
        protected ReturnRefundAmount $amounts,
        protected AnnounceReturnStatus $announcements,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected WholesalePlatformFee $platformFee,
    ) {}

    /**
     * @throws ReturnRefused
     * @throws AuthorizationException
     */
    public function handle(User $actor, OrderReturn $return): OrderReturn
    {
        if (! $actor->can(PermissionCatalogue::name(PermissionModule::Order, PermissionAction::Approve))) {
            throw new AuthorizationException('This account may not start a refund for a return.');
        }

        $started = false;

        try {
            // A full closure, not an arrow one: `$started` has to come back out.
            $refunded = $this->database->transaction(function () use ($actor, $return, &$started) {
                return $this->start($actor, $return, $started);
            });
        } catch (UniqueConstraintViolationException) {
            // The open-request index on the payment: another refund of these
            // goods is already waiting for its decision.
            throw ReturnRefused::refundAlreadyOpen();
        }

        $return->setRawAttributes($refunded->getAttributes(), sync: true);

        // Only the call that started it says so; a repeat changed nothing.
        if (! $started) {
            return $refunded;
        }

        $this->auditStarted($actor, $refunded);

        return $refunded;
    }

    /**
     * Open the refund for a case, inside the caller's transaction and under the
     * caller's lock on it.
     *
     * The caller has already decided the case may be settled; this works out
     * what the goods that arrived are worth, adds the adjustments staff
     * approved, and opens the request — or marks it for a person to settle.
     *
     * @param  bool  $started  set when this call is the one that opened the refund
     * @param  Money|null  $extra  an adjustment staff approved, added to what the goods are worth
     * @param  Money|null  $exact  the whole refund, for an exchange: the goods were replaced, not refunded, so only the difference in price goes back
     *
     * @throws ReturnRefused
     */
    public function openFor(User $actor, OrderReturn $locked, bool &$started, ?Money $extra = null, ?Money $exact = null): OrderReturn
    {
        $locked->loadMissing(['items.orderItem', 'order.payment']);

        // Already under way, or already settled: the first call's answer stands.
        if (in_array($locked->refund_state, [ReturnRefundState::Pending, ReturnRefundState::Completed, ReturnRefundState::ManualReview], true)) {
            return $locked;
        }

        return $this->open($actor, $locked, $started, $extra, $exact);
    }

    /**
     * The audit entry for a refund this call opened.
     */
    public function auditStarted(User $actor, OrderReturn $refunded): void
    {
        $this->audit->handle(new AuditEntry(
            action: 'order_return.refund_started',
            actorId: $actor->id,
            auditableType: OrderReturn::class,
            auditableId: $refunded->id,
            after: [
                'reference' => $refunded->reference,
                'refund_state' => $refunded->refund_state->value,
                'amount' => $refunded->refund_amount?->toDecimal(),
                'currency' => $refunded->currency_code,
                'refund_request' => $refunded->refundRequest?->public_id,
            ],
            accountId: $refunded->business_account_id,
            module: PermissionModule::Order->value,
        ));
    }

    /**
     * @param  bool  $started  set when this call is the one that started the refund
     *
     * @throws ReturnRefused
     */
    protected function start(User $actor, OrderReturn $return, bool &$started): OrderReturn
    {
        /** @var OrderReturn $locked */
        $locked = OrderReturn::query()->lockForUpdate()->findOrFail($return->id);
        $locked->load(['items.orderItem', 'order.payment']);

        // Already under way, or already settled: the first call's answer stands.
        if (in_array($locked->refund_state, [ReturnRefundState::Pending, ReturnRefundState::Completed, ReturnRefundState::ManualReview], true)) {
            return $locked;
        }

        // A case is refunded when it is settled, after inspection — not from here.
        if ($locked->usesCaseWorkflow() || $locked->status !== ReturnStatus::Received) {
            throw ReturnRefused::notInThatState();
        }

        return $this->open($actor, $locked, $started);
    }

    /**
     * @throws ReturnRefused
     */
    protected function open(User $actor, OrderReturn $locked, bool &$started, ?Money $extra = null, ?Money $exact = null): OrderReturn
    {
        $started = true;

        $amounts = $this->amounts->for($locked);

        // An exchange refunds no goods, so no line carries a refund of its own.
        if ($exact === null) {
            foreach ($locked->items as $item) {
                $line = $amounts['lines'][$item->id];
                $item->forceFill([
                    'refund_amount' => $line,
                    'currency_code' => $line->currency->value,
                ])->save();
            }
        }

        $total = $exact ?? $amounts['total'];

        // A wholesale order's Platform fee on these goods was paid with them (D140).
        $fee = $exact === null ? $this->platformFee->without($locked->order, $this->amounts->products($locked)) : null;

        if ($fee !== null) {
            $total = $total->plus($fee->amount);
        }

        if ($extra !== null) {
            $total = $total->plus($extra);
        }

        $locked->forceFill([
            'refund_amount' => $total,
            'currency_code' => $total->currency->value,
        ]);

        $payment = $locked->order->payment;

        // Paid part from the wallet, the rest online (D138): the refund comes out of
        // whichever of the two can carry it, the online payment first.
        $walletPart = $payment?->walletPart;

        if ($payment !== null && $total->greaterThan($payment->amount) && $walletPart !== null
            && $this->settled($walletPart) && ! $total->greaterThan($walletPart->amount)) {
            $payment = $walletPart;
        }

        if ($payment !== null && $total->greaterThan($payment->amount)) {
            throw ReturnRefused::refundExceedsPayment();
        }

        // Paid through the Partner's own gateway (D36): the Partner was paid, not Banij,
        // so Banij has no refund to open; the Partner gives the money back and a person
        // records it — and the case settles rather than stopping at an error.
        $partnerOwned = $payment !== null && $payment->isPartnerOwned();

        if ($locked->isCashOnDelivery() || $payment === null || $partnerOwned || ! $this->settled($payment)) {
            // Kept as a translation key, so staff read why in their own language.
            $locked->forceFill([
                'refund_state' => ReturnRefundState::ManualReview,
                'refund_note' => match (true) {
                    $locked->isCashOnDelivery() => 'returns.refund_notes.cash_on_delivery',
                    $partnerOwned => 'returns.refund_notes.partner_owned',
                    default => 'returns.refund_notes.never_settled',
                },
            ])->save();
        } elseif ($total->isZero()) {
            // Nothing was paid for these goods, so nothing goes back.
            $locked->forceFill([
                'refund_state' => ReturnRefundState::Completed,
                'refunded_at' => CarbonImmutable::now(),
            ])->save();
        } else {
            $refund = $this->openRefund($actor, $locked, $payment, $fee);

            $locked->forceFill([
                'refund_state' => ReturnRefundState::Pending,
                'refund_request_id' => $refund->id,
                'refund_note' => null,
            ])->save();
        }

        $this->announcements->handle($locked->refresh()->load('items'));

        return $locked;
    }

    /**
     * The refund request, for the goods, waiting for its decision (D17).
     *
     * Opened directly rather than through the charge-refund policy, because
     * that policy answers whether a *fee* may ever be refunded. Whether these
     * goods are owed money back was answered when the return was approved and
     * the goods were counted in; what is left is the money decision, which
     * stays an administrator's.
     */
    protected function openRefund(User $actor, OrderReturn $return, Payment $payment, ?PlatformFeePart $fee): RefundRequest
    {
        // The Partner was paid, not Banij, so Banij has no refund to open (D36).
        if ($payment->isPartnerOwned()) {
            throw RefundRefused::partnerOwnedPayment();
        }

        /** @var RefundRequest $refund */
        $refund = RefundRequest::create([
            'payment_id' => $payment->id,
            'business_account_id' => $payment->business_account_id,
            'allocation_type' => $payment->purpose === PaymentPurpose::WholesaleOrder
                ? AllocationType::WholesaleGoods
                : AllocationType::WebsiteGoods,
            // RefundRequest::amount is Billing domain (D26); this call site is
            // written against its post-migration column name.
            'amount' => $return->refund_amount,
            'currency_code' => $return->currency_code,
            'refundability' => Refundability::Always,
            'status' => RefundStatus::Requested,
            'reason' => sprintf(
                'Goods returned on %s (%s): %s.',
                $return->reference,
                $return->order->reference,
                $return->items->map(fn (OrderReturnItem $item) => $item->received_quantity.' × '.$item->orderItem->sku)->implode(', '),
            ),
            'requested_by' => $actor->id,
            ...($fee?->within($return->refund_amount ?? $fee->amount)?->forRequest() ?? []),
        ]);

        DB::afterCommit(fn () => StaffQueue::RefundRequest->announce($refund));

        return $refund;
    }

    protected function settled(Payment $payment): bool
    {
        return $payment->status->isSettled() || $payment->status === PaymentStatus::PartiallyRefunded;
    }
}
