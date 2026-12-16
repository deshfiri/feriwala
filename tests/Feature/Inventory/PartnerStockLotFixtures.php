<?php

use App\Domain\Inventory\Actions\OpenPartnerStockCostLots;
use Illuminate\Support\Facades\DB;

/**
 * Every Partner purchase so far stands as one from before cost lots existed
 * (2026-11-25): the lots it was given are gone, and the ones the migration wrote
 * afterwards are in their place.
 */
function partnerStockFromBeforeLots(): void
{
    $pdo = DB::connection()->getPdo();
    $pdo->exec('ALTER TABLE partner_stock_lot_movements DISABLE TRIGGER partner_stock_lot_movements_no_delete');
    $pdo->exec('ALTER TABLE partner_stock_cost_lots DISABLE TRIGGER partner_stock_cost_lots_no_delete');
    DB::table('partner_stock_lot_movements')->delete();
    DB::table('partner_stock_cost_lots')->delete();
    $pdo->exec('ALTER TABLE partner_stock_lot_movements ENABLE TRIGGER partner_stock_lot_movements_no_delete');
    $pdo->exec('ALTER TABLE partner_stock_cost_lots ENABLE TRIGGER partner_stock_cost_lots_no_delete');

    app(OpenPartnerStockCostLots::class)->handle(true);
}
