<?php

namespace App\Domain\Order\Queries;

use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItem;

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

        if ($own !== null && in_array($own->status, [StockReservationStatus::Active, StockReservationStatus::Committed], true)) {
            return $own;
        }

        return self::again($item) ?? $own;
    }

    /** The latest hold taken again for the line, for one purpose or any, that still holds or is committed. */
    protected static function again(OrderItem $item, ?string $purpose = null): ?StockReservation
    {
        return StockReservation::query()
            ->whereIn('id', OrderHoldReservation::query()
                ->where('order_item_id', $item->id)
                ->when($purpose !== null, fn ($query) => $query->where('purpose', $purpose))
                ->select('stock_reservation_id'))
            ->whereIn('status', [StockReservationStatus::Active->value, StockReservationStatus::Committed->value])
            ->latest('id')
            ->first();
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
