<?php

namespace App\Domain\Order\Queries;

use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockLotMovement;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Order\Actions\KeepLegacyPurchaseStored;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItem;
use Illuminate\Support\Collection;

/**
 * Why a paid wholesale purchase cannot be cancelled: its units became the
 * business's own stock, and some of them are set aside for, or sold to, its
 * customers. Says how many, for which orders, and what staff can do instead
 * (found 2026-12-16: the refusal named none of it, and told them to "finish"
 * orders that would keep the units all the same). Reads only.
 */
class PurchaseUnitsInUse
{
    /** Orders named in the sentence; the rest are counted. */
    private const NAMED = 5;

    public function __construct(
        protected ReversePartnerPurchase $purchases,
        protected KeepLegacyPurchaseStored $keep,
    ) {}

    /** The refusal, for Banij's staff. */
    public function sentence(Order $order): string
    {
        $lines = array_filter($this->purchases->lines($order), fn (array $line) => ! $line['reversed']);
        $references = $this->orders($lines);
        $bought = array_sum(array_column($lines, 'credited'));
        $unused = array_sum(array_column($lines, 'unused'));
        $short = array_filter($lines, fn (array $line) => $line['unused'] < $line['credited']);

        // Bought before lots existed, and no order is known to have taken them:
        // say what can be shown, rather than that customers have them.
        $unproven = $references->isEmpty() && array_filter($short, fn (array $line) => $line['before_lots']) !== [];

        return implode(' ', array_filter([
            $unproven
                ? (string) __('orders.wholesale_cancel.stock_in_use_unproven', ['unused' => $unused, 'bought' => $bought])
                : (string) __('orders.wholesale_cancel.stock_in_use_staff', ['used' => $bought - $unused, 'bought' => $bought]),
            $references->isEmpty() ? null : (string) trans_choice('orders.wholesale_cancel.stock_in_use_by', $references->count() > self::NAMED ? 2 : 1, [
                'orders' => $references->take(self::NAMED)->implode(', '),
                'more' => $references->count() - self::NAMED,
            ]),
            $this->keep->may($order) ? (string) __('orders.wholesale_cancel.stock_in_use_keep') : null,
        ]));
    }

    /**
     * The orders whose units came out of these purchases' own lots; for units from
     * before lots were kept, the ones holding units of the same stock.
     *
     * @param  array<array-key, array{item: OrderItem, row: int, credited: int, unused: int, before_lots: bool, reversed: bool}>  $lines
     * @return Collection<int, string>
     */
    protected function orders(array $lines): Collection
    {
        $reservations = collect();

        foreach ($lines as $line) {
            $origins = PartnerStockCostLot::query()->where('source_order_item_id', $line['item']->id)->pluck('id');
            $lots = PartnerStockCostLot::query()->whereIn('id', $origins)->orWhereIn('origin_lot_id', $origins)->pluck('id');

            $reservations = $reservations->merge($lots->isEmpty()
                ? StockReservation::query()
                    ->where('partner_stock_item_id', $line['row'])
                    ->whereIn('status', [StockReservationStatus::Active->value, StockReservationStatus::Committed->value])
                    ->pluck('id')
                : PartnerStockLotMovement::query()
                    ->whereIn('partner_stock_cost_lot_id', $lots)
                    ->whereNotNull('stock_reservation_id')
                    ->groupBy('stock_reservation_id')
                    ->havingRaw('SUM(quantity) < 0')
                    ->pluck('stock_reservation_id'));
        }

        $reservations = $reservations->unique()->values();

        return Order::query()
            ->whereHas('items', fn ($items) => $items->where(fn ($line) => $line
                ->whereIn('stock_reservation_id', $reservations)
                // Set aside again since, as when its order's cancellation was taken back.
                ->orWhereIn('order_items.id', OrderHoldReservation::query()->whereIn('stock_reservation_id', $reservations)->select('order_item_id'))))
            ->orderBy('id')
            ->pluck('reference');
    }
}
