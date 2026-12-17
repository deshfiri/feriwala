<?php

namespace App\Domain\Order\Actions;

use App\Domain\Inventory\Actions\MoveReturnedStock;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockAllocation;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Supplier\Actions\AdvanceSupplierFulfilmentCommitment;
use App\Domain\Supplier\Actions\CancelSupplierPayable;
use App\Domain\Supplier\SupplierStockLedger;
use App\Models\User;

/**
 * Everything a cancelled order still holds goes back, once — or what one line
 * holds, when a change to the order replaces it (D71).
 *
 * Runs inside the caller's transaction, with the order locked, before the order
 * leaves the warehouse. For each line:
 *
 *   - a source staff assigned to it stands down: its hold is released, a
 *     Vendor's capacity and unpaid payable for it are cancelled;
 *   - units still reserved are released to where they came from;
 *   - units a paid or confirmed order had moved into processing return to
 *     available, through the stock ledger that moved them, under a key. A
 *     purchase kept at Banij Warehouse had recorded them as sold to the Partner,
 *     and staff may have moved them since: they are then counted at the warehouse
 *     that has them ({@see MoveReturnedStock}).
 *
 * The line's own reservation and any set aside for it since (a hold let go on,
 * a cancellation taken back) are both looked at, so none is left behind. A
 * Partner's own units already committed have left the warehouse: they are never
 * touched here, and come back through a return.
 *
 * A committed reservation stays committed on the record — it ends once — so
 * {@see wasReturned()} is how anything later knows its units are back on sale.
 */
class GiveBackOrderStock
{
    public function __construct(
        protected StockReservations $reservations,
        protected StockLedger $ledger,
        protected SupplierStockLedger $vendorLedger,
        protected AdvanceSupplierFulfilmentCommitment $commitments,
        protected CancelSupplierPayable $payables,
        protected MoveReturnedStock $elsewhere,
    ) {}

    /**
     * @param  array<int, list<array{from: int, to: int, units: int}>>  $moved  the units of each line staff had moved
     *                                                                          to another warehouse while they were a
     *                                                                          Partner's
     */
    public function handle(Order $order, ?User $actor, string $reason, array $moved = []): void
    {
        $items = $order->items()->with(['stockReservation', 'activeAllocations.reservation'])->get();
        $returning = [];

        foreach ($items as $item) {
            if (isset($moved[$item->id])) {
                $returning[$item->id] = ['returned' => $this->returningToBanij($item), 'moved' => $moved[$item->id]];
            }
        }

        $this->elsewhere->lock(array_values($returning));

        foreach ($items as $item) {
            $this->line($order, $item, $actor, $reason);

            if (isset($returning[$item->id])) {
                $this->elsewhere->handle($returning[$item->id]['returned'], $returning[$item->id]['moved'], $order->reference.': '.$reason, $actor?->id);
            }
        }
    }

    /**
     * The holds on Banij's own stock this line still has, whose units go back.
     *
     * @return list<StockReservation>
     */
    protected function returningToBanij(OrderItem $item): array
    {
        $returning = [];

        foreach ([...$this->reservationsOf($item), ...$item->activeAllocations->map->reservation->filter()] as $reservation) {
            if ($reservation->stock_item_id !== null && $reservation->status === StockReservationStatus::Committed && ! self::wasReturned($reservation)) {
                $returning[$reservation->id] = $reservation;
            }
        }

        return array_values($returning);
    }

    /** One line's, for a change to the order that replaces or removes it (D71). */
    public function line(Order $order, OrderItem $item, ?User $actor, string $reason): void
    {
        foreach ($item->activeAllocations as $allocation) {
            $this->standDown($allocation, $order, $actor, $reason);
        }

        foreach ($this->reservationsOf($item) as $reservation) {
            $this->giveBack($reservation, $order, $order->reference.': '.$reason);
        }
    }

    /** How many units a cancellation would put back, across the order's lines. Reads only. */
    public function unitsHeld(Order $order): int
    {
        $held = [];

        foreach ($order->items()->with(['stockReservation', 'activeAllocations.reservation'])->get() as $item) {
            foreach ([...$this->reservationsOf($item), ...$item->activeAllocations->map->reservation->filter()] as $reservation) {
                $counts = $reservation->status === StockReservationStatus::Active
                    || ($reservation->status === StockReservationStatus::Committed && ! $reservation->isPartnerSourced() && ! self::wasReturned($reservation));
                $held[$reservation->id] = $counts ? $reservation->quantity : 0;
            }
        }

        return array_sum($held);
    }

    /** Whether a committed reservation's units were already put back on sale by a cancellation. */
    public static function wasReturned(StockReservation $reservation): bool
    {
        return StockMovement::query()->where('idempotency_key', self::key($reservation))->exists();
    }

    /**
     * @return iterable<StockReservation>
     */
    protected function reservationsOf(OrderItem $item): iterable
    {
        if ($item->stockReservation !== null) {
            yield $item->stockReservation;
        }

        yield from StockReservation::query()
            ->whereIn('id', OrderHoldReservation::query()->where('order_item_id', $item->id)->select('stock_reservation_id'))
            ->whereIn('status', [StockReservationStatus::Active->value, StockReservationStatus::Committed->value])
            ->orderBy('id')
            ->get();
    }

    protected function standDown(OrderItemAllocation $allocation, Order $order, ?User $actor, string $reason): void
    {
        if ($allocation->reservation !== null) {
            $this->giveBack($allocation->reservation, $order, $order->reference.': '.$reason);
        }

        $commitment = $allocation->fulfilmentCommitment;

        if ($commitment !== null && ! $commitment->status->isTerminal()) {
            $this->commitments->cancel($commitment, $actor, 'The order changed: '.$reason);
        }

        if ($allocation->payable !== null) {
            $this->payables->cancelOne($allocation->payable, 'The order changed: '.$reason, $actor?->id);
        }

        $allocation->forceFill([
            'status' => AllocationStatus::Cancelled,
            'released_by' => $actor?->id,
            'released_at' => now(),
            'release_reason' => $reason,
        ])->save();
    }

    /** What one hold took goes back, once: for a cancelled line, or one whose hold moves to a picked warehouse. */
    public function giveBack(StockReservation $reservation, Order $order, string $why): void
    {
        if ($reservation->status === StockReservationStatus::Active) {
            try {
                $this->reservations->release($reservation, $why);
            } catch (InventoryRefused) {
                // Ended another way under its own lock since it was read — the
                // expiry sweep got there first. Its units are already back.
            }

            return;
        }

        if ($reservation->status !== StockReservationStatus::Committed || $reservation->isPartnerSourced()) {
            return;
        }

        if ($reservation->supplierStock !== null) {
            $this->vendorLedger->move(
                $reservation->supplierStock,
                StockBucket::Processing,
                StockBucket::Available,
                $reservation->quantity,
                'reservation_released',
                reservationId: $reservation->id,
                idempotencyKey: self::key($reservation),
                reason: $why,
            );

            return;
        }

        if ($reservation->stock_item_id === null) {
            return;
        }

        $this->toItsOwner($reservation, $order->status === OrderStatus::Stored ? StockBucket::Sold : StockBucket::Processing, new MovementContext(
            reason: $why,
            sourceType: 'stock_reservation',
            sourceId: $reservation->id,
            idempotencyKey: self::key($reservation),
        ));
    }

    /**
     * Banij's own units a committed hold took go back on sale — or, where the hold
     * drew on what staff set aside for this business, back to what is set aside:
     * never to everyone. Once, under the movement's key. The stock is locked
     * before what is set aside of it, as when a hold is let go.
     */
    public function toItsOwner(StockReservation $reservation, StockBucket $from, MovementContext $context): void
    {
        /** @var StockItem $stock */
        $stock = StockItem::query()->lockForUpdate()->findOrFail($reservation->stock_item_id);
        $already = $context->idempotencyKey !== null && StockMovement::query()->where('idempotency_key', $context->idempotencyKey)->exists();
        $setAside = $reservation->stock_allocation_id === null
            ? null
            : StockAllocation::query()->lockForUpdate()->findOrFail($reservation->stock_allocation_id);

        $this->ledger->move(
            $stock,
            $from,
            $setAside === null ? StockBucket::Available : StockBucket::Allocated,
            $reservation->quantity,
            StockMovementType::Adjustment,
            $context,
        );

        if ($setAside !== null && ! $already) {
            $setAside->forceFill(['quantity' => $setAside->quantity + $reservation->quantity])->save();
        }
    }

    protected static function key(StockReservation $reservation): string
    {
        // The name it was first released with; a change's line uses it too.
        return 'order-cancelled:returned:'.$reservation->id;
    }
}
