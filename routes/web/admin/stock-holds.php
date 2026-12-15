<?php

use App\Http\Controllers\Admin\PartnerStockController;
use App\Http\Controllers\Admin\PartnerStockTransferController;
use App\Http\Controllers\Admin\ReservationController;
use App\Http\Controllers\Admin\StockAllocationController;
use App\Http\Controllers\Admin\WarehouseController;
use Illuminate\Support\Facades\Route;

/*
 * Reservations, allocated stock and partner stock.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Stock reservations (contract §6.1.2). Reading is `inventory.view`;
 * overriding one and changing how long they last is `inventory.approve`.
 */
Route::get('inventory/reservations', [ReservationController::class, 'index'])
    ->name('inventory.reservations.index');
Route::put('inventory/reservations/windows', [ReservationController::class, 'windows'])
    ->name('inventory.reservations.windows');
Route::put('inventory/reservations/enforcement', [ReservationController::class, 'enforcement'])
    ->name('inventory.reservations.enforcement');
Route::post('inventory/reservations/{reservation}/release', [ReservationController::class, 'release'])
    ->name('inventory.reservations.release');
Route::patch('inventory/reservations/{reservation}/expiry', [ReservationController::class, 'extend'])
    ->name('inventory.reservations.extend');

/*
 * Stock set aside for business accounts (§19, P3-30). Reading is
 * `inventory.view`; allocating and releasing are `inventory.approve`.
 */
Route::get('inventory/allocations', [StockAllocationController::class, 'index'])
    ->name('inventory.allocations.index');
Route::post('inventory/stock/{item}/allocations', [StockAllocationController::class, 'store'])
    ->name('inventory.stock.allocations.store');
Route::post('inventory/allocations/bulk-release', [StockAllocationController::class, 'bulkRelease'])
    ->name('inventory.allocations.bulk-release');
Route::post('inventory/allocations/{allocation}/release', [StockAllocationController::class, 'release'])
    ->name('inventory.allocations.release');

Route::get('inventory/warehouses', [WarehouseController::class, 'index'])
    ->name('inventory.warehouses.index');
Route::post('inventory/warehouses', [WarehouseController::class, 'store'])
    ->name('inventory.warehouses.store');
Route::patch('inventory/warehouses/{warehouse}', [WarehouseController::class, 'update'])
    ->name('inventory.warehouses.update');
Route::patch('inventory/warehouses/{warehouse}/default', [WarehouseController::class, 'makeDefault'])
    ->name('inventory.warehouses.default');

/*
 * Partners' stored units by Banij warehouse, with the stock check
 * (My Products plan, step 6). Reading is `inventory.view`; moving units
 * between warehouses is `inventory.edit`. Never a Partner's.
 */
Route::get('inventory/partner-stock', [PartnerStockController::class, 'index'])
    ->name('inventory.partner-stock.index');
Route::get('inventory/partner-stock/{item}', [PartnerStockController::class, 'show'])
    ->name('inventory.partner-stock.show');
Route::post('inventory/partner-stock/{item}/transfers', [PartnerStockTransferController::class, 'store'])
    ->name('inventory.partner-stock.transfers.store');
