<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Actions\IssueInvoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Inventory\Actions\ReceivePartnerPurchase;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\StockEnforcement;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Supplier\Actions\QualifySupplierPayablePayment;
use App\Models\User;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;

/**
 * Let a paid wholesale order go on that was held because its stock could not
 * be committed when the payment settled (P4-10; found 2026-12-15).
 *
 * {@see ConfirmOrderPayment} holds such an order for a person: the money is
 * real and the stock has to be found or the payment refunded. Releasing that
 * hold used to send the order to Confirmed, where a purchase kept at Banij
 * Warehouse had no next step: no units in My Products, no invoice, never
 * Stored. Now it finishes what the payment would have done:
 *
 *   - every line's stock is held again: a hold still standing is kept, and one
 *     that ended is set aside again from the same place (the Partner's own
 *     stock or Banij's) under a new reference, linked to the line; refused,
 *     with nothing changed, when it cannot be found;
 *   - Banij's stock is committed; the Partner's own stays held until dispatch;
 *   - the order is Paid, a purchase kept at Banij Warehouse credits the
 *     Partner's stock and ends Stored, and the invoice is issued.
 *
 * Runs inside the caller's transaction, with the order locked.
 */
class ResumeHeldPaidOrder
{
    public function __construct(
        protected StockReservations $reservations,
        protected StockEnforcement $enforcement,
        protected ReceivePartnerPurchase $partnerPurchases,
        protected StoreWholesalePurchase $stored,
        protected IssueInvoice $invoices,
        protected QualifySupplierPayablePayment $supplierPayment,
    ) {}

    /**
     * A wholesale order on hold whose payment settled but which was never
     * marked paid: the hold the payment put on it.
     */
    public static function applies(Order $order): bool
    {
        return $order->source === OrderSource::ErpWholesale
            && $order->status === OrderStatus::OnHold
            && $order->paid_at === null
            && $order->payment?->status->isSettled() === true;
    }

    /**
     * @throws StoreOrderRefused
     */
    public function handle(Order $locked, User $actor, string $reason): void
    {
        /** @var Payment $payment */
        $payment = Payment::query()->lockForUpdate()->findOrFail($locked->payment_id);

        foreach ($locked->items()->with(['stockReservation', 'product', 'variant'])->get() as $item) {
            $this->holdLine($locked, $item);
        }

        $paidAt = $payment->completed_at ?? CarbonImmutable::now();

        $locked->forceFill(['paid_at' => $paidAt, 'held_at' => null, 'hold_reason' => null, 'hold_resume' => null]);
        $locked->moveTo(
            OrderStatus::Paid,
            new StatusChange(actorId: $actor->id, reason: $reason, publicNote: 'orders.notes.paid'),
            OrderStatusChangeSource::Staff,
        );

        $this->partnerPurchases->handle($locked);
        $this->stored->handle($locked);
        $this->invoices->handle($payment);
        $this->supplierPayment->handle($locked, $paidAt);
    }

    /**
     * @throws StoreOrderRefused
     */
    protected function holdLine(Order $order, OrderItem $item): void
    {
        $current = OrderLineReservation::current($item);

        // A line nothing of its own was set aside for goes on with the parts staff
        // picked for it from warehouses (2026-12-17): with stock blocking orders, only
        // where they hold the whole line; otherwise as it is.
        if ($current === null) {
            $parts = OrderLineReservation::waitingPartPicks($item);

            if ($this->enforcement->enforced() && (int) $parts->sum('quantity') < (int) $item->quantity) {
                throw new StoreOrderRefused(__('orders.hold.stock_gone', ['sku' => $item->sku]));
            }

            $this->commitParts($item);

            return;
        }

        try {
            if ($current->status === StockReservationStatus::Committed) {
                return;
            }

            if ($current->status !== StockReservationStatus::Active) {
                // The whole line is set aside again: a part picked before would hold its units twice.
                $this->letPartsGo($item);
                $current = $this->setAsideAgain($order, $item, $current->isPartnerSourced(), $current->kind);
            }

            // The Partner's own units stay held until dispatch consumes them; Banij's are committed.
            $current->isPartnerSourced()
                ? $this->reservations->holdUntilDispatch($current)
                : $this->reservations->commit($current);
        } catch (InventoryRefused|LockTimeout) {
            throw new StoreOrderRefused(__('orders.hold.stock_gone', ['sku' => $item->sku]));
        }
    }

    /** Parts picked before payment, for a line nothing else holds: worked on now it is paid. */
    protected function commitParts(OrderItem $item): void
    {
        foreach (OrderLineReservation::waitingPartPicks($item) as $part) {
            try {
                $this->reservations->commit($part);
            } catch (InventoryRefused) {
            }
        }
    }

    /**
     * The parts stand down with what they held: the line ships from where the whole
     * of it is set aside now, never from a warehouse that no longer holds its part.
     */
    protected function letPartsGo(OrderItem $item): void
    {
        $why = 'The whole line was set aside again when its order was let go on.';

        foreach (OrderLineReservation::waitingPartPicks($item) as $part) {
            try {
                $this->reservations->release($part, $why);
            } catch (InventoryRefused) {
            }

            OrderItemAllocation::query()
                ->where('stock_reservation_id', $part->id)
                ->where('status', AllocationStatus::Active->value)
                ->update(['status' => AllocationStatus::Released->value, 'released_at' => now(), 'release_reason' => $why]);
        }
    }

    /** The Banij warehouse staff picked for the whole line, which its parcel leaves from: nowhere else will do. */
    protected function pickedWarehouse(OrderItem $item): ?int
    {
        return $item->activeAllocations()
            ->where('source_type', AllocationSourceType::Warehouse->value)
            ->where('quantity', $item->quantity)
            ->value('warehouse_id');
    }

    /**
     * @throws InventoryRefused
     * @throws StoreOrderRefused
     */
    protected function setAsideAgain(Order $order, OrderItem $item, bool $fromPartner, ReservationKind $kind): StockReservation
    {
        if ($item->product === null) {
            throw new StoreOrderRefused(__('orders.hold.stock_gone', ['sku' => $item->sku]));
        }

        $sequence = OrderHoldReservation::query()->where('order_item_id', $item->id)->count() + 1;
        $reference = $order->reference.'-L'.$item->line_number.'-R'.$sequence;

        $reservation = $fromPartner
            ? $this->reservations->reserveFromPartner($order->businessAccount, $item->product, $item->variant, $item->quantity, $kind, $reference)
            : $this->reservations->reserve($item->product, $item->variant, $item->quantity, $kind, $reference, $order->businessAccount, $this->pickedWarehouse($item));

        OrderHoldReservation::query()->create([
            'order_receivable_collection_id' => null,
            'order_item_id' => $item->id,
            'stock_reservation_id' => $reservation->id,
            'purpose' => OrderHoldReservation::PAYMENT_HELD,
            'sequence' => $sequence,
        ]);

        return $reservation;
    }
}
