<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\ReservationWindows;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderStatusChange;
use App\Domain\Order\PartnerPaymentWindows;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Models\User;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Take back the cancellation of a Storefront order nobody paid for: it goes
 * back to exactly the step it was cancelled at (Project Owner, 2026-12-04).
 *
 * - **Unpaid only.** An order that had been paid went to Refund pending, where
 *   the money has its own course; it is never reinstated here.
 * - **Its payment opens again**, as it was. The payment record cancelled with it is
 *   re-opened — no money ever moved — because an order never points at a
 *   different payment.
 * - **Its customer gets a new time to pay or confirm**, if it was still waiting for
 *   that. The first one is over, or nearly: on it the order would be cancelled again
 *   within the minute (found 2026-12-27).
 * - **Its stock is set aside again**, under a new reference linked to each
 *   line (the released reservation is never revived). If any line's stock is
 *   gone, nothing changes and staff are told which.
 * - **One step back, on the record**: the step it was cancelled at comes from
 *   its own history, with who took the cancellation back and why.
 * - **The Partner earns on it again.** Its profit is opened in the same step, and
 *   worked out once it commits.
 */
class ReinstateCancelledOrder
{
    public function __construct(
        protected StockReservations $reservations,
        protected ReservationWindows $windows,
        protected SettleStorefrontProfit $storefrontProfit,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws StoreOrderRefused
     */
    public function handle(Order $order, User $actor, string $reason): Order
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw StoreOrderRefused::reasonRequired();
        }

        return $this->database->transaction(function () use ($order, $actor, $reason): Order {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->source !== OrderSource::Website) {
                throw new StoreOrderRefused(__('orders.reinstate.only_store'));
            }

            if ($locked->status !== OrderStatus::Cancelled) {
                throw new StoreOrderRefused(__('orders.reinstate.not_cancelled'));
            }

            $payment = $locked->payment()->lockForUpdate()->first();

            // A paid order went to Refund pending, not here; a payment in any other state than
            // closed-unpaid or still waiting means money may have moved.
            if ($payment !== null && ! in_array($payment->status, [PaymentStatus::Cancelled, PaymentStatus::Pending], true)) {
                throw new StoreOrderRefused(__('orders.reinstate.paid'));
            }

            // A parcel cancelled with the courier ends the order's delivery for good, and no
            // other can be booked for it: it would come back unable to go on.
            if ($locked->delivery_status === OrderDeliveryStatus::Cancelled) {
                throw new StoreOrderRefused(__('orders.reinstate.parcel_cancelled'));
            }

            $back = $this->stepBefore($locked);

            if ($back === null || ! $locked->canTransitionTo($back)) {
                throw new StoreOrderRefused(__('orders.reinstate.no_step'));
            }

            $until = $this->customerHasUntil($back, $payment);

            foreach ($locked->items()->with(['stockReservation', 'product', 'variant'])->get() as $item) {
                $this->setStockAsideAgain($locked, $item, $back, $until);
            }

            if ($payment !== null && $payment->status === PaymentStatus::Cancelled) {
                $payment->reopen();

                if ($until !== null) {
                    // Closed the same margin before the stock is let go as a new order's.
                    $payment->forceFill(['expires_at' => $until->subSeconds(PlaceWebsiteOrder::SETTLEMENT_MARGIN_SECONDS)]);
                }

                $payment->save();
            }

            $locked->forceFill(['cancelled_at' => null, 'cancellation_reason' => null]);
            $locked->moveTo(
                $back,
                new StatusChange(actorId: $actor->id, reason: $reason, publicNote: 'store_orders.notes.reinstated'),
                OrderStatusChangeSource::Staff,
            );

            // It earns again: open from here on, and worked out once this commits.
            $this->storefrontProfit->reopen($locked);
            $this->storefrontProfit->syncAfterCommit($locked);

            $this->audit->handle(new AuditEntry(
                action: 'order.cancellation_reversed',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                before: ['status' => OrderStatus::Cancelled->value],
                after: ['status' => $back->value],
                reason: $reason,
                module: PermissionModule::Order->value,
            ));

            return $locked->refresh();
        });
    }

    /**
     * The step the order was at when it was cancelled, from its own history.
     */
    protected function stepBefore(Order $order): ?OrderStatus
    {
        /** @var OrderStatusChange|null $cancelled */
        $cancelled = $order->statusHistory()
            ->where('new_status', OrderStatus::Cancelled->value)
            ->latest('id')
            ->first();

        return $cancelled?->previous_status;
    }

    /**
     * How long an order that goes back to waiting for its customer waits: to confirm it,
     * as long as a new order; to pay, at least what a Partner gives a customer who is not
     * at a checkout (D68), as this one is not. Never less than they had: a Partner may
     * have given them a day. Null for an order past that.
     */
    protected function customerHasUntil(OrderStatus $back, ?Payment $payment): ?CarbonImmutable
    {
        $new = match ($back) {
            OrderStatus::CustomerVerificationPending => $this->windows->expiryFor(ReservationKind::CashOnDelivery),
            OrderStatus::PaymentPending => CarbonImmutable::now()->addMinutes(max(PartnerPaymentWindows::DEFAULT, $this->windows->onlineMinutes())),
            default => null,
        };
        $had = $payment?->expires_at?->addSeconds(PlaceWebsiteOrder::SETTLEMENT_MARGIN_SECONDS);

        return $new !== null && $had?->greaterThan($new) === true ? $had : $new;
    }

    /**
     * A line whose stock was released gets it set aside again, linked to the
     * line under a new reference.
     *
     * @param  CarbonImmutable|null  $until  while the order waits for its customer: held at least this long
     *
     * @throws StoreOrderRefused
     */
    protected function setStockAsideAgain(Order $order, OrderItem $item, OrderStatus $back, ?CarbonImmutable $until): void
    {
        $current = OrderLineReservation::current($item);

        // A line placed with nothing set aside, or one still holding stock: nothing to do.
        // A committed one whose units the cancellation put back on sale holds nothing.
        if ($current === null
            || $current->status === StockReservationStatus::Active
            || ($current->status === StockReservationStatus::Committed && ! GiveBackOrderStock::wasReturned($current))) {
            return;
        }

        $released = $current;

        if ($item->product === null) {
            throw new StoreOrderRefused(__('orders.reinstate.stock_gone', ['sku' => $item->sku]));
        }

        $sequence = OrderHoldReservation::query()->where('order_item_id', $item->id)->count() + 1;

        $reference = $order->reference.'-L'.$item->line_number.'-R'.$sequence;

        // From the same place as before: the Partner's own stock, or Banij's central stock.
        try {
            $reservation = $released->isPartnerSourced()
                ? $this->reservations->reserveFromPartner($order->businessAccount, $item->product, $item->variant, $item->quantity, $released->kind, $reference)
                : $this->reservations->reserve($item->product, $item->variant, $item->quantity, $released->kind, $reference, $order->businessAccount);
        } catch (InventoryRefused|LockTimeout) {
            throw new StoreOrderRefused(__('orders.reinstate.stock_gone', ['sku' => $item->sku]));
        }

        OrderHoldReservation::query()->create([
            'order_receivable_collection_id' => null,
            'order_item_id' => $item->id,
            'stock_reservation_id' => $reservation->id,
            'purpose' => OrderHoldReservation::REINSTATED,
            'sequence' => $sequence,
        ]);

        // Cancelled while on hold: it goes back to being held, so what matters is
        // the step that hold stopped it at.
        $step = $back === OrderStatus::OnHold
            ? OrderStatus::tryFrom((string) ($order->hold_resume['value'] ?? '')) ?? OrderStatus::Confirmed
            : $back;

        // Back at a confirmed step or later: held as confirming holds it, not on the
        // short window a new order waits on, so the hold does not lapse before
        // dispatch (2026-12-14). The Partner's own units stay held until dispatch
        // consumes them; Banij's are committed.
        if (in_array($step, self::CONFIRMED_OR_LATER, true)) {
            try {
                $reservation->isPartnerSourced()
                    ? $this->reservations->holdUntilDispatch($reservation)
                    : $this->reservations->commit($reservation);
            } catch (InventoryRefused) {
                throw new StoreOrderRefused(__('orders.reinstate.stock_gone', ['sku' => $item->sku]));
            }
        } elseif ($back === OrderStatus::OnHold) {
            // What a held order sets aside waits with it (D50).
            $this->reservations->extend($reservation, CarbonImmutable::now()->addYear());
        } elseif ($until !== null) {
            $this->reservations->extend($reservation, $until);
        }
    }

    /** @var list<OrderStatus> the steps an order is confirmed at, or past */
    private const CONFIRMED_OR_LATER = [
        OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::StockReserved, OrderStatus::ReadyForFulfillment,
        OrderStatus::Picking, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::CourierAssigned,
    ];
}
