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
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierPayable;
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
 *     stock, the vendor's or Banij's) under a new reference, linked to the line;
 *     refused, with nothing changed, when it cannot be found;
 *   - a line vendors supply takes nothing from Banij's own stock (found 2026-12-28:
 *     it did, or was refused where Banij has none, while the vendor's order stood);
 *   - Banij's stock and the vendor's are committed; the Partner's own stays held
 *     until dispatch;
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

        if ($current?->status === StockReservationStatus::Committed) {
            return;
        }

        try {
            if ($current?->status === StockReservationStatus::Active) {
                $this->keep($current);

                return;
            }

            // Nothing of its own holds the line any more, if it ever did. What staff picked for
            // it since: parts still held in Banij warehouses, and what vendors now supply.
            $picked = (int) OrderLineReservation::waitingPartPicks($item)->sum('quantity')
                + (int) $item->activeAllocations()->where('source_type', AllocationSourceType::SupplierOffer->value)->sum('quantity');
            $vendor = $this->vendorFromCheckout($item);

            if ($vendor !== null) {
                try {
                    $this->setAsideAtVendor($order, $item, $vendor, $current->kind ?? ReservationKind::OnlinePayment);
                    $this->letPartsGo($item);

                    return;
                } catch (InventoryRefused $tooFewLeft) {
                    if ($picked < $item->quantity) {
                        throw $tooFewLeft;
                    }
                }
            }

            // The whole line was picked: that is what it goes on with (2026-12-17, 2026-12-28).
            // With stock not blocking orders, so does one nothing was ever set aside for.
            if (($picked >= $item->quantity && $current?->isPartnerSourced() !== true)
                || ($current === null && ! $this->enforcement->enforced())) {
                $this->commitParts($item);

                return;
            }

            if ($current === null) {
                throw new StoreOrderRefused(__('orders.hold.stock_gone', ['sku' => $item->sku]));
            }

            // The whole line is set aside again: a part picked before would hold its units twice.
            $this->letPartsGo($item);
            $this->keep($this->setAsideAgain($order, $item, $current->kind, fromPartner: $current->isPartnerSourced()));
        } catch (InventoryRefused|LockTimeout) {
            throw new StoreOrderRefused(__('orders.hold.stock_gone', ['sku' => $item->sku]));
        }
    }

    /**
     * The Partner's own units stay held until dispatch consumes them; Banij's and a vendor's are committed.
     *
     * @throws InventoryRefused
     * @throws LockTimeout
     */
    protected function keep(StockReservation $hold): void
    {
        $hold->isPartnerSourced() ? $this->reservations->holdUntilDispatch($hold) : $this->reservations->commit($hold);
    }

    /**
     * What Banij owes the vendor checkout gave the line to, while the vendor still supplies
     * it: neither turned down nor taken back. Locked, so it stays so.
     */
    protected function vendorFromCheckout(OrderItem $item): ?SupplierPayable
    {
        $payable = SupplierPayable::query()
            ->where('order_item_id', $item->id)
            ->whereNull('order_item_allocation_id')
            ->latest('id')
            ->lockForUpdate()
            ->first();

        return $payable?->status->isOwed() === true ? $payable : null;
    }

    /**
     * The vendor's units are set aside for the line again, unless its goods are with Banij already.
     *
     * @throws InventoryRefused when the vendor has too few left
     * @throws LockTimeout
     * @throws StoreOrderRefused
     */
    protected function setAsideAtVendor(Order $order, OrderItem $item, SupplierPayable $payable, ReservationKind $kind): void
    {
        $vendorOrder = SupplierFulfilmentCommitment::query()
            ->where('order_item_id', $item->id)
            ->whereNull('order_item_allocation_id')
            ->latest('id')
            ->first();

        if ($vendorOrder?->status->isHandedOver() !== true) {
            $this->keep($this->setAsideAgain($order, $item, $kind, vendor: $payable->offer));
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
     * The whole line, set aside under a new reference: at a vendor, in the Partner's own
     * stock, or else in Banij's.
     *
     * @throws InventoryRefused
     * @throws LockTimeout
     * @throws StoreOrderRefused
     */
    protected function setAsideAgain(Order $order, OrderItem $item, ReservationKind $kind, bool $fromPartner = false, ?SupplierOffer $vendor = null): StockReservation
    {
        if ($item->product === null) {
            throw new StoreOrderRefused(__('orders.hold.stock_gone', ['sku' => $item->sku]));
        }

        $sequence = OrderHoldReservation::query()->where('order_item_id', $item->id)->count() + 1;
        $reference = $order->reference.'-L'.$item->line_number.'-R'.$sequence;

        $reservation = match (true) {
            $vendor !== null => $this->reservations->reserveFromSupplier($vendor, $item->quantity, $kind, $reference, $order->businessAccount),
            $fromPartner => $this->reservations->reserveFromPartner($order->businessAccount, $item->product, $item->variant, $item->quantity, $kind, $reference),
            default => $this->reservations->reserve($item->product, $item->variant, $item->quantity, $kind, $reference, $order->businessAccount, $this->pickedWarehouse($item)),
        };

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
