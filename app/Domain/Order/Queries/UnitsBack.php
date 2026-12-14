<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\OrderReturnItem;

/**
 * Units of order lines that no longer stay with the customer because they came
 * back (D35, amended 2027-01-16 and 2026-12-14, Project Owner):
 *
 *   - received on a case that undoes the sale ({@see OrderReturn::scopeUndoesTheSale()}):
 *     a return, or an exchange whose replacement was called off;
 *   - swapped on an exchange whose replacement itself came back on such a case
 *     later — "like a normal return": the original sale is undone for exactly
 *     the replacement units that came back, followed down a chain of exchanges.
 *
 * An exchange whose replacement the customer kept is not here: the goods were
 * swapped, not refunded, so the original sale stands.
 */
class UnitsBack
{
    /** A replacement of a replacement of a replacement: deeper than any real chain. */
    protected const MAX_DEPTH = 5;

    /**
     * @param  iterable<int>  $itemIds
     * @return array<int, int> units back, by order line id
     */
    public static function forItems(iterable $itemIds, int $depth = 0): array
    {
        $ids = collect($itemIds)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $back = OrderReturnItem::query()
            ->whereIn('order_item_id', $ids)
            ->whereIn('order_return_id', OrderReturn::query()->undoesTheSale()->select('id'))
            ->get(['order_item_id', 'received_quantity'])
            ->groupBy('order_item_id')
            ->map(fn ($rows) => (int) $rows->sum('received_quantity'))
            ->all();

        if ($depth >= self::MAX_DEPTH) {
            return $back;
        }

        // The replacement lines these lines were swapped for, on replacements still standing.
        $swaps = OrderItem::query()
            ->whereIn('replaces_order_item_id', $ids)
            ->whereHas('order', fn ($order) => $order
                ->where('source', OrderSource::Exchange->value)
                ->where('status', '!=', OrderStatus::Cancelled->value))
            ->get(['id', 'replaces_order_item_id']);

        if ($swaps->isEmpty()) {
            return $back;
        }

        $replacementsBack = self::forItems($swaps->pluck('id'), $depth + 1);

        foreach ($swaps as $swap) {
            $units = $replacementsBack[$swap->id] ?? 0;

            if ($units > 0) {
                $back[(int) $swap->replaces_order_item_id] = ($back[(int) $swap->replaces_order_item_id] ?? 0) + $units;
            }
        }

        return $back;
    }
}
