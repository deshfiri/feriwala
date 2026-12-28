<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Courier\Actions\EndCourierBooking;
use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Domain\Order\Queries\PurchaseUnitsInUse;
use App\Domain\Order\Queries\WholesaleOrderPayments;
use App\Domain\Order\WholesalePlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Supplier\Actions\CancelSupplierPayable;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Models\User;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * The business cancels its own paid wholesale order before Banij starts
 * processing it, and the money goes back to its wallet at once (D34, amended
 * 2026-12-13, Project Owner: "the amount will be added to the wallet again").
 *
 * Under a lock on the order and its payment, in one transaction:
 *
 *   - only an ERP wholesale order the business paid in full and Banij has not
 *     started processing: nothing has been processed, packed or sent;
 *   - the units the purchase gave the Partner's own stock are taken back
 *     first, from that purchase's own lot ({@see ReversePartnerPurchase});
 *     when some are already held or sold on the Partner's website, nothing
 *     is cancelled and the business is told why;
 *   - its stock goes back to sale once — a reservation still held is
 *     released, units a paid order moved into processing return to available
 *     through the stock ledger under a key. An order whose stock comes from a
 *     Vendor or another source is not cancelled here; Banij support does it;
 *   - the refund is recorded as a refund request, decided and processed on the
 *     spot, so the payment reads Refunded and nothing else can refund it again;
 *   - the money is credited to the wallet as a new ledger entry the statement
 *     shows. Paid from the wallet, it returns as it was spent — platform credit
 *     as platform credit, withdrawable money as withdrawable
 *     ({@see RefundPaymentToWallet}). Paid online, the whole amount is
 *     credited as withdrawable money;
 *   - the order moves to Refund pending and then Refunded, with the reason.
 *
 * Banij's staff cancel through here too ({@see handleByStaff()}), with the same
 * money and stock rules, for the orders the business is sent to them with.
 *
 * Staff may also close one with nothing left to give back (found 2026-12-16): an
 * order from before D34 whose payment came to nothing, or one whose money has all
 * gone back already. No money moves then, and one nobody paid for ends Cancelled,
 * never Refunded.
 *
 * Idempotent: an order already cancelled or refunded is answered as it is, and
 * every credit and stock movement carries a key, so a repeat moves nothing.
 */
class CancelPaidWholesaleOrder
{
    /**
     * A wholesale order is paid in full before anything happens to it (D34):
     * paid is its confirmed step. One kept at Banij Warehouse is Stored, and may
     * be cancelled too while none of its units are used (2026-12-14) — the take-
     * back below refuses it otherwise.
     *
     * @var list<OrderStatus>
     */
    public const CANCELLABLE = [OrderStatus::Paid, OrderStatus::Stored];

    public function __construct(
        protected DatabaseManager $database,
        protected GiveBackOrderStock $stock,
        protected WholesaleOrderPayments $payments,
        protected RefundWholesaleOrder $refund,
        protected RecordAuditLog $audit,
        protected ReversePartnerPurchase $partnerPurchases,
        protected CancelSupplierPayable $vendorPayables,
        protected CloseWholesaleChange $changes,
        protected WholesalePlatformFee $platformFee,
    ) {}

    /**
     * Whether the business may cancel a wholesale order standing at `$status`.
     */
    public static function cancellable(Order $order): bool
    {
        return $order->source === OrderSource::ErpWholesale
            && in_array($order->status, self::CANCELLABLE, true)
            && self::notStarted($order)
            && $order->payment?->status->isSettled() === true
            // First the parcel, then the order, and only staff cancel a parcel (2026-12-17).
            && ! OrderRevisionEligibility::wasEverBooked($order);
    }

    /**
     * Banij has not started on it: its stage is still Confirmed (paid, nothing
     * processed, packed or sent) or Stored. A wholesale order's own status stays
     * Paid while its fulfilment and delivery tracks move, so the status alone
     * cannot say so (found 2026-12-15: a shipped order could be cancelled).
     */
    public static function notStarted(Order $order): bool
    {
        // "Send my stock to me" may be cancelled until it is packed (2026-12-15).
        $open = $order->shipsPartnerStock()
            ? [OrderStage::Confirmed, OrderStage::Processing]
            : [OrderStage::Confirmed, OrderStage::Stored];

        return in_array(OrderStage::of($order), $open, true);
    }

    /**
     * Whether Banij's staff may cancel it, and refund the business: anything the
     * business may, and an order on hold, in processing or packed, as long as
     * none of it has left the warehouse (found 2026-12-16: a held order could
     * only be let go on, never cancelled). What is in the way, a booked courier
     * for one, is said when they try ({@see handleByStaff()}).
     */
    public static function cancellableByStaff(Order $order): bool
    {
        return $order->source === OrderSource::ErpWholesale
            && self::mayBeRefunded($order)
            && ! OrderRevisionEligibility::everHandedOver($order)
            && $order->payment !== null
            && self::wasPaid($order->payment);
    }

    /**
     * Whether where it stands lets it be cancelled and refunded. One already cancelled is
     * not cancelled again: its money only goes back when it arrives late, and by itself
     * ({@see ReturnLateOrderMoney}).
     */
    protected static function mayBeRefunded(Order $order): bool
    {
        return $order->status !== OrderStatus::Cancelled && $order->canTransitionTo(OrderStatus::RefundPending);
    }

    /** Its payment was completed, whatever has gone back of it since. */
    protected static function wasPaid(Payment $payment): bool
    {
        return $payment->status->isSettled() || $payment->status === PaymentStatus::Refunded;
    }

    /**
     * Why staff cannot cancel this paid order right now, in words, or null when
     * they can. Reads only; {@see handleByStaff()} checks it all again under its
     * locks.
     */
    public function blockerForStaff(Order $order): ?string
    {
        try {
            $this->assertStepAllows($order, byStaff: true);
            $this->settledPayment($order->payment, byStaff: true);
            $this->amountToRefund($order, byStaff: true);
            $this->assertStockIsHere($order, byStaff: true);
        } catch (OrderRefused $refused) {
            return $refused->getMessage();
        }

        foreach ($this->partnerPurchases->lines($order) as $line) {
            if (! $line['reversed'] && $line['unused'] < $line['credited']) {
                return app(PurchaseUnitsInUse::class)->sentence($order);
            }
        }

        return null;
    }

    /**
     * The business cancelling its own order.
     *
     * @return array{0: Order, 1: bool} the order, and whether this call cancelled it
     *
     * @throws OrderRefused
     */
    public function handle(Order $order, User $actor, string $reason): array
    {
        return $this->cancel($order, $actor, $reason, byStaff: false);
    }

    /**
     * Banij's staff cancelling it for the business. The same money and stock
     * rules; three differences, because staff are who the business is sent to
     * when it cannot cancel an order itself:
     *
     *   - an order on hold, in processing or packed may be cancelled too, until
     *     it leaves; never while a courier still holds its parcel, which staff
     *     cancel first ({@see EndCourierBooking});
     *   - a Vendor's or a chosen warehouse's part in it stands down with it;
     *   - where some of the payment was already refunded, the rest goes back.
     *
     * @param  User|null  $actor  null only for the repair command, run on the owner's approval
     * @param  bool  $withCourier  the courier still has the goods: they are counted in when their parcel is back
     * @return array{0: Order, 1: bool} the order, and whether this call cancelled it
     *
     * @throws OrderRefused
     */
    public function handleByStaff(Order $order, ?User $actor, string $reason, bool $withCourier = false): array
    {
        return $this->cancel($order, $actor, $reason, byStaff: true, withCourier: $withCourier);
    }

    /**
     * @return array{0: Order, 1: bool}
     *
     * @throws OrderRefused
     */
    protected function cancel(Order $order, ?User $actor, string $reason, bool $byStaff, bool $withCourier = false): array
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new OrderRefused(__('orders.wholesale_cancel.reason_required'), 'reason');
        }

        return $this->database->transaction(function () use ($order, $actor, $reason, $byStaff, $withCourier) {
            // Its vendor orders before itself, as whatever moves one of them locks them.
            SupplierFulfilmentCommitment::lockOfOrder($order);

            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->source !== OrderSource::ErpWholesale) {
                throw new OrderRefused(__('orders.wholesale_cancel.not_wholesale'), 'order');
            }

            // Already cancelled and refunded: the repeat is answered, nothing moves.
            if (in_array($locked->status, [OrderStatus::Cancelled, OrderStatus::RefundPending, OrderStatus::Refunded], true)) {
                return [$locked, false];
            }

            $this->assertStepAllows($locked, $byStaff);
            $waiting = $this->letWaitingChangeGo($locked);

            /** @var Payment|null $found */
            $found = $locked->payment()->lockForUpdate()->first();
            $payment = $this->settledPayment($found, $byStaff);
            $amount = $this->amountToRefund($locked, $byStaff);

            if (! $byStaff && Wallet::query()->where('business_account_id', $locked->business_account_id)->doesntExist()) {
                throw new OrderRefused(__('orders.wholesale_cancel.needs_support'), 'order');
            }

            $this->assertStockIsHere($locked, $byStaff);

            // The units the purchase gave the Partner go first, all or none: a
            // refunded purchase never leaves them sellable (found 2026-12-14).
            try {
                $this->partnerPurchases->handle($locked, $actor?->id, $locked->reference.': '.$reason);
            } catch (InventoryRefused) {
                throw new OrderRefused($byStaff ? app(PurchaseUnitsInUse::class)->sentence($locked) : __('orders.wholesale_cancel.stock_in_use'), 'order');
            }

            // Back on sale in the warehouse that has them, wherever staff moved them.
            $this->stock->handle($locked, $actor, $reason, $this->partnerPurchases->movedUnits($locked), $withCourier);

            if ($byStaff || $locked->shipsPartnerStock()) {
                $this->stopFulfilment($locked, $actor, $reason, $byStaff);
            }

            // Never earned: the order did not go ahead.
            $this->vendorPayables->handle($locked, $reason);

            $now = CarbonImmutable::now();
            $source = $byStaff ? OrderStatusChangeSource::Staff : OrderStatusChangeSource::Account;

            $locked->forceFill([
                'cancelled_at' => $now,
                'cancellation_reason' => $reason,
            ]);
            $neverPaid = $this->payments->money($locked)->paid->isZero();
            $cancelled = new StatusChange(actorId: $actor?->id, reason: $reason, publicNote: $byStaff ? 'orders.wholesale_cancel.note_cancelled_by_staff' : 'orders.wholesale_cancel.note_cancelled');

            // Nobody paid for it, so it is cancelled and nothing more. From Paid that
            // goes by way of On hold, the one step an order may be ended from.
            if ($neverPaid && ! $locked->canTransitionTo(OrderStatus::Cancelled) && $locked->canTransitionTo(OrderStatus::OnHold)) {
                $locked->forceFill(['held_at' => $now, 'hold_reason' => $reason]);
                $locked->moveTo(OrderStatus::OnHold, new StatusChange(actorId: $actor?->id, reason: $reason), $source);
            }

            $ended = $neverPaid && $locked->canTransitionTo(OrderStatus::Cancelled);
            $locked->moveTo($ended ? OrderStatus::Cancelled : OrderStatus::RefundPending, $cancelled, $source);

            // Ended, so nothing about it still reads as on hold.
            $locked->forceFill(['held_at' => null, 'hold_reason' => null, 'hold_resume' => null])->save();

            foreach ($waiting as $change) {
                $this->changes->releaseClaim($change);
            }

            $refunds = $amount->isZero() ? [] : $this->refund->handle(
                $locked,
                $amount,
                $reason,
                $byStaff
                    ? 'Cancelled by Banij before it left the warehouse; refunded to the business\'s wallet.'
                    : 'Cancelled by the business before processing; refunded to its wallet.',
                'wholesale-cancel:'.$locked->public_id,
                $actor,
                $this->platformFee->whole($locked),
                PlatformFeeEntry::CANCELLED,
            );
            $this->platformFee->cancelled($locked);

            if (! $ended) {
                $locked->refresh()->moveTo(
                    OrderStatus::Refunded,
                    new StatusChange(actorId: $actor?->id, reason: $reason, publicNote: $amount->isZero() ? null : 'orders.wholesale_cancel.note_refunded'),
                    $source,
                );
            }

            $this->audit->handle(new AuditEntry(
                action: $byStaff ? 'order.wholesale_cancelled_by_staff' : 'order.wholesale_cancelled_by_account',
                actorId: $actor?->id,
                auditableType: 'order',
                auditableId: $locked->id,
                after: [
                    'reference' => $locked->reference,
                    'refunds' => array_map(fn (RefundRequest $refund) => $refund->public_id, $refunds),
                    'amount' => $amount->toDecimal(),
                    'paid_with' => WalletPaymentMethod::is($payment->gateway) ? 'wallet' : 'online',
                ],
                reason: $reason,
            ));

            return [$locked->refresh(), true];
        });
    }

    /**
     * @throws OrderRefused
     */
    protected function assertStepAllows(Order $order, bool $byStaff): void
    {
        if (! $byStaff) {
            if (! in_array($order->status, self::CANCELLABLE, true) || ! self::notStarted($order)) {
                throw new OrderRefused(__('orders.wholesale_cancel.too_late'), 'order');
            }

            // Booked while still Confirmed: the courier comes for it all the same.
            if (OrderRevisionEligibility::wasEverBooked($order)) {
                throw new OrderRefused(__('orders.wholesale_cancel.courier_booked_business'), 'order');
            }

            return;
        }

        if (! self::mayBeRefunded($order) || OrderRevisionEligibility::everHandedOver($order)) {
            throw new OrderRefused(__('orders.wholesale_cancel.already_left'), 'order');
        }

        // A parcel the courier holds is not cancelled from here: it could still
        // be collected and delivered after the money went back.
        if (OrderRevisionEligibility::hasLiveCourierBooking($order)) {
            throw new OrderRefused(__('orders.wholesale_cancel.courier_booked'), 'order');
        }
    }

    /**
     * @throws OrderRefused
     */
    protected function settledPayment(?Payment $payment, bool $byStaff): Payment
    {
        if ($payment === null || $payment->isPartnerOwned()
            || ! ($byStaff ? self::wasPaid($payment) : $payment->status->isSettled())) {
            throw new OrderRefused(__('orders.wholesale_cancel.not_paid'), 'order');
        }

        return $payment;
    }

    /**
     * What goes back: everything the order still holds, across its first payment
     * and every later change's (D71). For the business that must be the whole of
     * what it comes to; staff may cancel one some of whose money already went
     * back, or all of it, or whose payment came to nothing: nothing goes back then.
     * Never while a refund of it is not finished: decided, sent, or turned down by
     * the gateway and still payable (D75).
     *
     * @throws OrderRefused
     */
    protected function amountToRefund(Order $order, bool $byStaff): Money
    {
        $money = $this->payments->money($order);
        $waiting = RefundRequest::query()
            ->whereIn('payment_id', $this->payments->settled($order)->pluck('id'))
            ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value, RefundStatus::Failed->value])
            ->exists();

        if ($waiting || (! $byStaff && ! $money->held()->isPositive())) {
            throw new OrderRefused(__($byStaff ? 'orders.wholesale_cancel.refund_open' : 'orders.wholesale_cancel.needs_support'), 'order');
        }

        if (! $money->held()->isPositive()) {
            return Money::zero($order->total->currency);
        }

        if (! $byStaff && ! $money->held()->equals($order->total)) {
            throw new OrderRefused(__('orders.wholesale_cancel.needs_support'), 'order');
        }

        return $money->held();
    }

    /**
     * "Send my stock to me" may be cancelled while Banij is still picking or
     * packing it (2026-12-15): the warehouse's work on it stops, so nothing is
     * packed or handed over for units already given back. Picking and packing
     * cannot be cancelled directly; they are held first, as staff would. An
     * order staff cancel leaves the warehouse's work the same way, held or not.
     */
    protected function stopFulfilment(Order $order, ?User $actor, string $reason, bool $byStaff): void
    {
        $change = new StatusChange(actorId: $actor?->id, reason: $reason);
        $source = $byStaff ? OrderStatusChangeSource::Staff : OrderStatusChangeSource::Account;

        if (! $order->canTransitionTo(OrderFulfillmentStatus::Cancelled, 'fulfillment_status')
            && $order->canTransitionTo(OrderFulfillmentStatus::OnHold, 'fulfillment_status')) {
            $order->moveFulfilmentTo(OrderFulfillmentStatus::OnHold, $change, $source);
        }

        if ($order->canTransitionTo(OrderFulfillmentStatus::Cancelled, 'fulfillment_status')) {
            $order->moveFulfilmentTo(OrderFulfillmentStatus::Cancelled, $change, $source);
        }
    }

    /**
     * A change waiting to be paid for goes with the order, what its wallet set
     * aside given back — unless the gateway is confirming its payment, whose
     * answer comes first (D71). The wallet's part is given back by the caller,
     * after the stock: the wallet is locked last.
     *
     * @return list<WholesaleChangeRequest>
     *
     * @throws OrderRefused
     */
    protected function letWaitingChangeGo(Order $order): array
    {
        $gone = [];

        try {
            foreach (WholesaleChangeRequest::query()->open()->where('order_id', $order->id)->lockForUpdate()->get() as $change) {
                $gone[] = $this->changes->replace($change, 'The order was cancelled.', release: false);
            }

            return $gone;
        } catch (OrderRevisionRefused $refused) {
            throw new OrderRefused($refused->getMessage(), 'order');
        }
    }

    protected function say(string $key): string
    {
        $line = __($key);

        return is_string($line) ? $line : $key;
    }

    /**
     * The business's own cancellation refuses what is Banij support's to
     * undo: a line held at a Vendor, through a source staff chose, or from
     * anywhere but Banij's own stock. "Send my stock to me" holds the Partner's
     * own units, which go back to them, until they are handed over.
     *
     * @throws OrderRefused
     */
    protected function assertStockIsHere(Order $order, bool $byStaff): void
    {
        foreach ($order->items()->with(['stockReservation', 'activeAllocations'])->get() as $item) {
            /** @var OrderItem $item */
            $reservation = $item->stockReservation;

            if ($reservation?->isPartnerSourced() === true && $reservation->status === StockReservationStatus::Committed) {
                throw new OrderRefused(__($byStaff ? 'orders.wholesale_cancel.already_left' : 'orders.wholesale_cancel.too_late'), 'order');
            }

            if ($byStaff) {
                continue;
            }

            $elsewhere = $reservation !== null && $reservation->stock_item_id === null
                && ! ($reservation->isPartnerSourced() && $order->shipsPartnerStock());

            if ($item->activeAllocations->isNotEmpty() || $elsewhere) {
                throw new OrderRefused(__('orders.wholesale_cancel.needs_support'), 'order');
            }
        }
    }
}
