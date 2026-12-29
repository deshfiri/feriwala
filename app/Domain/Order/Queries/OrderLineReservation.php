<?php

namespace App\Domain\Order\Queries;

use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Order\Actions\GiveBackOrderStock;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use Illuminate\Support\Collection;

/**
 * The stock reservation that stands for an order line now.
 *
 * Usually the one the line was placed with. A line is a snapshot and cannot be
 * repointed, so when that reservation ended and stock was set aside again — a
 * lapsed hold (D36) or a cancellation taken back — the latest replacement still
 * holding or committed speaks for the line instead. So does the hold taken in the
 * Banij warehouse staff picked for the line, whatever became of the first one:
 * its units were given back when the hold moved there (2026-12-17).
 */
class OrderLineReservation
{
    public static function current(OrderItem $item): ?StockReservation
    {
        $own = $item->stockReservation;
        $picked = self::again($item, OrderHoldReservation::SOURCE_PICKED);

        if ($picked !== null) {
            return $picked;
        }

        if ($own !== null && self::stands($own)) {
            return $own;
        }

        return self::again($item) ?? $own;
    }

    /**
     * Whether the line's units were already put back on sale, by its order being
     * cancelled, and nothing was set aside for it since. They are not out with a
     * parcel then, whatever the courier says of it afterwards.
     */
    public static function wasGivenBack(OrderItem $item): bool
    {
        $current = self::current($item);

        if (($current !== null && self::stands($current)) || self::partPicks($item)->isNotEmpty()) {
            return false;
        }

        return StockReservation::query()
            ->where(fn ($query) => $query
                ->whereKey($item->stock_reservation_id)
                ->orWhereIn('id', OrderHoldReservation::query()->where('order_item_id', $item->id)->select('stock_reservation_id'))
                ->orWhereIn('id', OrderItemAllocation::query()->where('order_item_id', $item->id)->whereNotNull('stock_reservation_id')->select('stock_reservation_id')))
            ->where('status', StockReservationStatus::Committed->value)
            ->get()
            ->contains(fn (StockReservation $hold) => GiveBackOrderStock::wasReturned($hold));
    }

    /**
     * The committed holds on Banij's own units that parts of the line picked from a
     * warehouse stand on, where nothing of the line's own stands (2026-12-17): a
     * paid line nothing held is committed part by part, so its units went out on
     * these. Empty for every other line. Oldest first.
     *
     * @return Collection<int, StockReservation>
     */
    public static function partPicks(OrderItem $item): Collection
    {
        $own = self::current($item);

        if ($own !== null && self::stands($own)) {
            return collect();
        }

        return StockReservation::query()
            ->whereIn('id', OrderItemAllocation::query()
                ->where('order_item_id', $item->id)
                ->where('source_type', AllocationSourceType::Warehouse->value)
                ->whereNotNull('stock_reservation_id')
                ->select('stock_reservation_id'))
            ->where('status', StockReservationStatus::Committed->value)
            ->whereNotNull('stock_item_id')
            ->orderBy('id')
            ->get()
            ->reject(fn (StockReservation $hold) => GiveBackOrderStock::wasReturned($hold))
            ->values();
    }

    /**
     * The holds still waiting for payment that parts of the line picked from a
     * warehouse took, where nothing of the line's own stands: what the line's
     * payment commits (2026-12-17). Oldest first.
     *
     * @return Collection<int, StockReservation>
     */
    public static function waitingPartPicks(OrderItem $item): Collection
    {
        $own = self::current($item);

        if ($own !== null && self::stands($own)) {
            return collect();
        }

        return StockReservation::query()
            ->whereIn('id', OrderItemAllocation::query()
                ->where('order_item_id', $item->id)
                ->where('status', AllocationStatus::Active->value)
                ->where('source_type', AllocationSourceType::Warehouse->value)
                ->whereNotNull('stock_reservation_id')
                ->select('stock_reservation_id'))
            ->where('status', StockReservationStatus::Active->value)
            ->whereNotNull('stock_item_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * The holds still active for a line: the one that stands for it, or, where nothing of
     * its own does, those of the parts staff picked for it. What a hold on the order
     * keeps, and letting it go on gives an end again (2026-12-27).
     *
     * @return Collection<int, StockReservation>
     */
    public static function active(OrderItem $item): Collection
    {
        $own = self::current($item);

        return $own?->status === StockReservationStatus::Active ? collect([$own]) : self::waitingPartPicks($item);
    }

    /**
     * How many of the line's units are out with its parcel: all of them on its own hold, else
     * what its part picks hold and what Banij bought from vendors for it (D131). A vendor's
     * own hold counts only what Banij approved of it.
     */
    public static function unitsOut(OrderItem $item): int
    {
        $bought = BoughtVendorGoods::unitsWithParcel($item);
        $parts = self::partPicks($item);

        if ($parts->isNotEmpty()) {
            return min((int) $item->quantity, (int) $parts->sum('quantity') + $bought);
        }

        $own = self::current($item);

        if ($own?->status !== StockReservationStatus::Committed || self::wasGivenBack($item) || ($bought > 0 && $own->isSupplierSourced())) {
            return $bought;
        }

        return (int) $item->quantity;
    }

    /**
     * Whether a hold still holds, or is committed with its units not given back: a
     * committed hold stays so on the record after they are.
     */
    protected static function stands(StockReservation $hold): bool
    {
        return $hold->status === StockReservationStatus::Active
            || ($hold->status === StockReservationStatus::Committed && ! GiveBackOrderStock::wasReturned($hold));
    }

    /** The latest hold taken again for the line, for one purpose or any, that still stands. */
    protected static function again(OrderItem $item, ?string $purpose = null): ?StockReservation
    {
        return StockReservation::query()
            ->whereIn('id', OrderHoldReservation::query()
                ->where('order_item_id', $item->id)
                ->when($purpose !== null, fn ($query) => $query->where('purpose', $purpose))
                ->select('stock_reservation_id'))
            ->whereIn('status', [StockReservationStatus::Active->value, StockReservationStatus::Committed->value])
            ->latest('id')
            ->get()
            ->first(fn (StockReservation $hold) => self::stands($hold));
    }

    /**
     * Where the line's stock comes from: the Partner's own (`my_products`) or
     * Banij's (`banij`), read from the reservation that stands for it, which
     * holds exactly one of them. Null for a line nothing was set aside for.
     */
    public static function source(OrderItem $item): ?string
    {
        $reservation = self::current($item);

        if ($reservation === null) {
            return null;
        }

        return $reservation->isPartnerSourced() ? 'my_products' : 'banij';
    }
}
