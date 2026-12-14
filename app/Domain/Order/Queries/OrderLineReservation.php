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
 * holding or committed speaks for the line instead.
 */
class OrderLineReservation
{
    public static function current(OrderItem $item): ?StockReservation
    {
        $own = $item->stockReservation;

        if ($own !== null && in_array($own->status, [StockReservationStatus::Active, StockReservationStatus::Committed], true)) {
            return $own;
        }

        $replacement = StockReservation::query()
            ->whereIn('id', OrderHoldReservation::query()->where('order_item_id', $item->id)->select('stock_reservation_id'))
            ->whereIn('status', [StockReservationStatus::Active->value, StockReservationStatus::Committed->value])
            ->latest('id')
            ->first();

        return $replacement ?? $own;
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
