<?php

namespace App\Domain\Inventory\Queries;

use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\PartnerStockItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Where each Partner's stored units are, by Banij warehouse, and whether the
 * counts agree (step 6 of the My Products plan) -- for staff only.
 *
 * A Partner's figures say how many units are free and how many are held for
 * orders; the cost lots say which warehouse holds the free ones, and which
 * warehouse each hold took its units from. Three things are checked per row:
 *
 *  - **free units**: `available` equals what the lots hold;
 *  - **known warehouse**: no free unit sits in a lot whose warehouse was never
 *    proven;
 *  - **held units**: `reserved` equals what the active holds add up to.
 *
 * Read-only. Nothing here changes a figure: a row that disagrees is shown for
 * staff to look into, never put right by guessing.
 */
class PartnerStockCheck
{
    public const ISSUE_FREE_UNITS = 'free_units';

    public const ISSUE_UNKNOWN_WAREHOUSE = 'unknown_warehouse';

    public const ISSUE_HELD_UNITS = 'held_units';

    /**
     * Only the rows the check flags.
     *
     * @param  Builder<PartnerStockItem>  $query
     * @return Builder<PartnerStockItem>
     */
    public static function needingAttention(Builder $query): Builder
    {
        $active = StockReservationStatus::Active->value;

        return $query->where(fn (Builder $flagged) => $flagged
            ->whereRaw('partner_stock_items.available <> (SELECT COALESCE(SUM(lot.remaining_quantity), 0) FROM partner_stock_cost_lots lot WHERE lot.partner_stock_item_id = partner_stock_items.id)')
            ->orWhereRaw('EXISTS (SELECT 1 FROM partner_stock_cost_lots lot WHERE lot.partner_stock_item_id = partner_stock_items.id AND lot.warehouse_id IS NULL AND lot.remaining_quantity > 0)')
            ->orWhereRaw('partner_stock_items.reserved <> (SELECT COALESCE(SUM(hold.quantity), 0) FROM stock_reservations hold WHERE hold.partner_stock_item_id = partner_stock_items.id AND hold.status = ?)', [$active]));
    }

    /**
     * Only the rows with free or held units in one warehouse.
     *
     * @param  Builder<PartnerStockItem>  $query
     * @return Builder<PartnerStockItem>
     */
    public static function inWarehouse(Builder $query, int $warehouseId): Builder
    {
        return $query->whereExists(fn ($lots) => $lots
            ->selectRaw('1')
            ->from('partner_stock_cost_lots as lot')
            ->whereColumn('lot.partner_stock_item_id', 'partner_stock_items.id')
            ->where('lot.warehouse_id', $warehouseId)
            ->where(fn ($units) => $units
                ->where('lot.remaining_quantity', '>', 0)
                ->orWhereExists(fn ($held) => $held
                    ->selectRaw('1')
                    ->from('partner_stock_lot_movements as movement')
                    ->join('stock_reservations as hold', 'hold.id', '=', 'movement.stock_reservation_id')
                    ->whereColumn('movement.partner_stock_cost_lot_id', 'lot.id')
                    ->where('hold.status', StockReservationStatus::Active->value))));
    }

    /**
     * Each row's units by warehouse, and what disagrees.
     *
     * `warehouses` is keyed by warehouse id, with `0` for units whose warehouse
     * is not known: free units in a lot never proven, and held units taken
     * from one or from no lot at all.
     *
     * @param  iterable<int, PartnerStockItem>  $items
     * @return array<int, array{warehouses: array<int, array{free: int, held: int}>, issues: list<array{code: string, message: string}>}>
     */
    public function forItems(iterable $items): array
    {
        $rows = collect($items)->keyBy('id');

        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->keys()->all();

        $free = DB::table('partner_stock_cost_lots')
            ->whereIn('partner_stock_item_id', $ids)
            ->where('remaining_quantity', '>', 0)
            ->groupBy('partner_stock_item_id', 'warehouse_id')
            ->get(['partner_stock_item_id', 'warehouse_id', DB::raw('SUM(remaining_quantity) AS units')]);

        $holds = DB::table('stock_reservations')
            ->whereIn('partner_stock_item_id', $ids)
            ->where('status', StockReservationStatus::Active->value)
            ->groupBy('partner_stock_item_id')
            ->selectRaw('partner_stock_item_id, SUM(quantity) AS units')
            ->pluck('units', 'partner_stock_item_id');

        // What each active hold took, lot by lot, net of anything given back.
        $heldFromLots = DB::table('partner_stock_lot_movements as movement')
            ->join('stock_reservations as hold', 'hold.id', '=', 'movement.stock_reservation_id')
            ->join('partner_stock_cost_lots as lot', 'lot.id', '=', 'movement.partner_stock_cost_lot_id')
            ->whereIn('hold.partner_stock_item_id', $ids)
            ->where('hold.status', StockReservationStatus::Active->value)
            ->whereIn('movement.type', ['allocated', 'released'])
            ->groupBy('hold.partner_stock_item_id', 'lot.warehouse_id')
            ->get(['hold.partner_stock_item_id', 'lot.warehouse_id', DB::raw('-SUM(movement.quantity) AS units')]);

        $answers = [];

        foreach ($rows as $id => $item) {
            /** @var PartnerStockItem $item */
            $warehouses = [];

            foreach ($free->where('partner_stock_item_id', $id) as $row) {
                $key = (int) ($row->warehouse_id ?? 0);
                $warehouses[$key] = ['free' => (int) $row->units, 'held' => 0];
            }

            $heldByLot = 0;

            foreach ($heldFromLots->where('partner_stock_item_id', $id) as $row) {
                if ((int) $row->units <= 0) {
                    continue;
                }

                $key = (int) ($row->warehouse_id ?? 0);
                $warehouses[$key] ??= ['free' => 0, 'held' => 0];
                $warehouses[$key]['held'] += (int) $row->units;
                $heldByLot += (int) $row->units;
            }

            $held = (int) ($holds[$id] ?? 0);

            // Units held before lots existed were taken from no lot at all.
            if ($held > $heldByLot) {
                $warehouses[0] ??= ['free' => 0, 'held' => 0];
                $warehouses[0]['held'] += $held - $heldByLot;
            }

            ksort($warehouses);

            $answers[$id] = [
                'warehouses' => $warehouses,
                'issues' => $this->issues($item, $warehouses, $held),
            ];
        }

        return $answers;
    }

    /**
     * Across every Partner: how many rows there are, how many disagree, and the
     * units free, held and in no known warehouse.
     *
     * @return array{rows: int, needing_attention: int, free_units: int, held_units: int, unknown_warehouse_units: int}
     */
    public function summary(): array
    {
        $totals = DB::table('partner_stock_items')
            ->first([DB::raw('COUNT(*) AS row_count'), DB::raw('COALESCE(SUM(available), 0) AS free'), DB::raw('COALESCE(SUM(reserved), 0) AS held')]);

        return [
            'rows' => (int) ($totals->row_count ?? 0),
            'needing_attention' => self::needingAttention(PartnerStockItem::query())->count(),
            'free_units' => (int) ($totals->free ?? 0),
            'held_units' => (int) ($totals->held ?? 0),
            'unknown_warehouse_units' => (int) DB::table('partner_stock_cost_lots')->whereNull('warehouse_id')->sum('remaining_quantity'),
        ];
    }

    /**
     * @param  array<int, array{free: int, held: int}>  $warehouses
     * @return list<array{code: string, message: string}>
     */
    protected function issues(PartnerStockItem $item, array $warehouses, int $held): array
    {
        $issues = [];
        $inLots = array_sum(array_column($warehouses, 'free'));
        $unknown = $warehouses[0]['free'] ?? 0;

        if ($inLots !== $item->available) {
            $issues[] = ['code' => self::ISSUE_FREE_UNITS, 'message' => __('inventory.partner_stock.issues.free_units', [
                'available' => $item->available,
                'lots' => $inLots,
            ])];
        }

        if ($unknown > 0) {
            $issues[] = ['code' => self::ISSUE_UNKNOWN_WAREHOUSE, 'message' => trans_choice('inventory.partner_stock.issues.unknown_warehouse', $unknown, [
                'count' => $unknown,
            ])];
        }

        if ($held !== $item->reserved) {
            $issues[] = ['code' => self::ISSUE_HELD_UNITS, 'message' => __('inventory.partner_stock.issues.held_units', [
                'reserved' => $item->reserved,
                'holds' => $held,
            ])];
        }

        return $issues;
    }
}
