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
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Supplier\Actions\CancelSupplierPayable;
use App\Domain\Supplier\Actions\WithdrawSupplierCommitment;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierStockMovement;
use App\Domain\Supplier\SupplierStockLedger;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Everything a cancelled order still holds goes back, once — or what one line
 * holds, when a change to the order replaces it (D71).
 *
 * Runs inside the caller's transaction, with the order locked, before the order
 * leaves the warehouse. For each line:
 *
 *   - a source staff assigned to it stands down, and its hold is released;
 *   - what a Vendor was to supply for it is withdrawn, checkout's as well as staff's,
 *     and its unpaid payable with it. Goods that are with Banij by then stand, and so does
 *     their source: its check of them pays the Vendor ({@see WithdrawSupplierCommitment});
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
 * **Once, whichever way they come back.** A parcel the courier cancelled is
 * expected back in Returns, where receiving it puts the same units back
 * ({@see ReceiveCourierReturn}). So a return already received leaves nothing to
 * give back here; one still waiting is closed, as the units are put back now; or,
 * when staff say the courier still has the goods, it stays open and they are put
 * back when the parcel is counted in (found 2026-12-17: both could happen).
 *
 * A committed reservation stays committed on the record — it ends once — so
 * {@see wasReturned()} is how anything later knows its units are back on sale. Where a
 * vendor's goods left in place of some of them, those are back already
 * ({@see ReleaseUnitsVendorReplaced}), and only the rest is given back here.
 */
class GiveBackOrderStock
{
    public function __construct(
        protected StockReservations $reservations,
        protected StockLedger $ledger,
        protected SupplierStockLedger $vendorLedger,
        protected WithdrawSupplierCommitment $vendorOrders,
        protected CancelSupplierPayable $payables,
        protected MoveReturnedStock $elsewhere,
    ) {}

    /**
     * @param  array<int, list<array{from: int, to: int, units: int}>>  $moved  the units of each line staff had moved
     *                                                                          to another warehouse while they were a
     *                                                                          Partner's
     * @param  bool  $withCourier  the courier still has the goods: they go back when their parcel is received
     */
    public function handle(Order $order, ?User $actor, string $reason, array $moved = [], bool $withCourier = false): void
    {
        $items = $order->items()->with(['stockReservation', 'activeAllocations.reservation'])->get();
        $throughReturns = $this->settleParcel($order, $withCourier);
        $returning = [];

        foreach ($items as $item) {
            if (isset($moved[$item->id]) && ! isset($throughReturns[$item->id])) {
                $returning[$item->id] = ['returned' => $this->returningToBanij($item), 'moved' => $moved[$item->id]];
            }
        }

        $this->elsewhere->lock(array_values($returning));

        foreach ($items as $item) {
            $this->line($order, $item, $actor, $reason, isset($throughReturns[$item->id]), $withCourier);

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

    /**
     * One line's, for a change to the order that replaces or removes it (D71).
     *
     * @param  bool  $throughReturn  the units the line took come back, or came back, with its parcel
     * @param  bool  $withCourier  its goods are with the courier, whether or not a return counts them
     */
    public function line(Order $order, OrderItem $item, ?User $actor, string $reason, bool $throughReturn = false, bool $withCourier = false): void
    {
        foreach ($item->activeAllocations as $allocation) {
            $this->standDown($allocation, $order, $actor, $reason, $throughReturn, $withCourier);
        }

        foreach ($this->reservationsOf($item) as $reservation) {
            if (! $this->comesThroughReturn($reservation, $throughReturn)) {
                $this->giveBack($reservation, $order, $order->reference.': '.$reason);
            }
        }

        $this->withdrawCheckoutVendor($order, $item, $actor, $reason, $throughReturn || $withCourier);
    }

    /**
     * Only what vendors were given for an order, and nothing else it holds: for one that ends
     * without its stock going back here.
     *
     * @param  bool  $goodsAway  what Banij bought for it stays with the order for now: it left with
     *                           the parcel, or is still set aside for it
     */
    public function fromVendors(Order $order, ?User $actor, string $reason, bool $goodsAway = false): void
    {
        foreach (SupplierFulfilmentCommitment::query()->ofOrder($order)->orderBy('id')->get() as $vendorOrder) {
            $this->fromVendor($vendorOrder, $order, $actor, $reason, $goodsAway);
        }
    }

    /** One vendor order, checkout's or staff's: withdrawn, and the units held for it are the vendor's to sell again. */
    public function fromVendor(SupplierFulfilmentCommitment $vendorOrder, Order $order, ?User $actor, string $reason, bool $goodsAway = false): void
    {
        $allocation = $vendorOrder->allocation;

        if ($allocation?->status === AllocationStatus::Active) {
            $this->standDown($allocation, $order, $actor, $reason, withCourier: $goodsAway);

            return;
        }

        if ($vendorOrder->isWithVendor()) {
            $held = match (true) {
                $allocation !== null => $allocation->reservation,
                $vendorOrder->orderItem !== null => OrderLineReservation::current($vendorOrder->orderItem),
                default => null,
            };

            if ($held?->isSupplierSourced() === true) {
                $this->giveBack($held, $order, $order->reference.': '.$reason);
            }
        }

        $this->vendorOrders->handle($vendorOrder, $actor, $order->reference.': '.$reason, $goodsAway);
    }

    /** The vendor checkout gave the line to, if it gave it to one. */
    protected function withdrawCheckoutVendor(Order $order, OrderItem $item, ?User $actor, string $reason, bool $goodsAway = false): void
    {
        $vendorOrder = $item->isSupplierBacked() ? SupplierFulfilmentCommitment::fromCheckout($item) : null;

        if ($vendorOrder !== null) {
            $this->vendorOrders->handle($vendorOrder, $actor, $order->reference.': '.$reason, $goodsAway);
        }
    }

    /**
     * Units already taken for the line are what its parcel carried, whichever of its
     * holds took them: the first, or one taken again after a cancellation was undone.
     * Units only held never left the shelf, and are let go here.
     */
    protected function comesThroughReturn(StockReservation $reservation, bool $throughReturn): bool
    {
        return $throughReturn && $reservation->status === StockReservationStatus::Committed;
    }

    /**
     * The lines whose units come back, or came back, with the order's parcel. One
     * still expected is closed unless the courier has the goods -- or they are a
     * Partner's own, gone with it: those only ever come back through a return.
     *
     * @return array<int, true> by order line
     */
    protected function settleParcel(Order $order, bool $withCourier): array
    {
        $withCourier = $withCourier || $this->partnerUnitsWent($order);
        $lastSent = OrderRedelivery::query()->where('order_id', $order->id)->max('created_at');
        $returns = CourierReturn::query()
            ->with('items')
            ->where('order_id', $order->id)
            ->whereIn('status', [CourierReturnStatus::WaitingForParcel->value, CourierReturnStatus::Received->value])
            ->when($lastSent !== null, fn ($query) => $query->where('opened_at', '>=', $lastSent))
            ->lockForUpdate()
            ->get();
        $lines = [];

        foreach ($returns as $return) {
            if ($return->isWaiting() && ! $withCourier) {
                $return->forceFill([
                    'status' => CourierReturnStatus::Cancelled,
                    'cancelled_at' => CarbonImmutable::now(),
                    'cancel_reason' => CourierReturn::CANCELLED_WITH_ORDER,
                ])->save();

                continue;
            }

            foreach ($return->items as $line) {
                $lines[$line->order_item_id] = true;
            }
        }

        return $lines;
    }

    protected function partnerUnitsWent(Order $order): bool
    {
        foreach ($order->items()->with('stockReservation')->get() as $item) {
            foreach ($this->reservationsOf($item) as $reservation) {
                if ($reservation->isPartnerSourced() && $reservation->status === StockReservationStatus::Committed) {
                    return true;
                }
            }
        }

        return false;
    }

    /** How many units a cancellation would put back, across the order's lines. Reads only. */
    public function unitsHeld(Order $order): int
    {
        $held = [];

        foreach ($order->items()->with(['stockReservation', 'activeAllocations.reservation'])->get() as $item) {
            foreach ([...$this->reservationsOf($item), ...$item->activeAllocations->map->reservation->filter()] as $reservation) {
                $counts = $reservation->status === StockReservationStatus::Active
                    || ($reservation->status === StockReservationStatus::Committed && ! $reservation->isPartnerSourced() && ! self::wasReturned($reservation));
                $held[$reservation->id] = $counts ? $reservation->quantity - self::replacedUnits($reservation) : 0;
            }
        }

        return array_sum($held);
    }

    /**
     * Whether a committed reservation's units were already put back on sale: by a
     * cancellation, or all of them because a vendor's left in their place.
     */
    public static function wasReturned(StockReservation $reservation): bool
    {
        // Each ledger keeps its own movements: a Vendor's units went back in the Vendor's.
        if ($reservation->isSupplierSourced()) {
            return SupplierStockMovement::query()->where('idempotency_key', self::key($reservation))->exists();
        }

        return StockMovement::query()
            ->whereIn('idempotency_key', [self::key($reservation), self::replacedKey($reservation)])
            ->get(['idempotency_key', 'quantity'])
            ->contains(fn (StockMovement $movement) => $movement->idempotency_key === self::key($reservation) || $movement->quantity >= $reservation->quantity);
    }

    /** How many of a hold's units went back on sale because a vendor's left in their place ({@see ReleaseUnitsVendorReplaced}). */
    public static function replacedUnits(StockReservation $reservation): int
    {
        return (int) StockMovement::query()->where('idempotency_key', self::replacedKey($reservation))->value('quantity');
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

    protected function standDown(OrderItemAllocation $allocation, Order $order, ?User $actor, string $reason, bool $throughReturn = false, bool $withCourier = false): void
    {
        if ($allocation->reservation !== null && ! $this->comesThroughReturn($allocation->reservation, $throughReturn)) {
            $this->giveBack($allocation->reservation, $order, $order->reference.': '.$reason);
        }

        $vendorOrder = $allocation->fulfilmentCommitment;

        // Banij has the vendor's goods: they are still to be checked or paid for, or were, so
        // the source they came from stays on the line for staff to do it (2026-12-29: the
        // order could not be cancelled at all while they were being checked).
        if ($vendorOrder !== null && $this->vendorOrders->handle($vendorOrder, $actor, $order->reference.': '.$reason, $throughReturn || $withCourier)) {
            return;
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
            // Handed over to Banij already (D131): the units are Banij's now
            // and never go back to the vendor's stock.
            if (SupplierStockMovement::query()->where('stock_reservation_id', $reservation->id)->where('source', 'handed_over')->exists()) {
                return;
            }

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
     *
     * @param  int|null  $units  all the hold still has, unless said
     */
    public function toItsOwner(StockReservation $reservation, StockBucket $from, MovementContext $context, ?int $units = null): void
    {
        $units ??= $reservation->quantity - self::replacedUnits($reservation);

        if ($units < 1) {
            return;
        }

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
            $units,
            StockMovementType::Adjustment,
            $context,
        );

        if ($setAside !== null && ! $already) {
            $setAside->forceFill(['quantity' => $setAside->quantity + $units])->save();
        }
    }

    protected static function key(StockReservation $reservation): string
    {
        // The name it was first released with; a change's line uses it too.
        return 'order-cancelled:returned:'.$reservation->id;
    }

    public static function replacedKey(StockReservation $reservation): string
    {
        return 'vendor-supplied:returned:'.$reservation->id;
    }
}
