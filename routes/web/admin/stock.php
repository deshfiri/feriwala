<?php

use App\Http\Controllers\Admin\AvailabilityController;
use App\Http\Controllers\Admin\StockAdjustmentController;
use App\Http\Controllers\Admin\StockController;
use Illuminate\Support\Facades\Route;

/*
 * Central stock.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Central stock (§19). Reading is `inventory.view`; holding stock and
 * changing it by hand is `inventory.edit`. A partner holds neither, and
 * the Gate refuses them even if handed one (§19).
 */
Route::get('inventory/stock', [StockController::class, 'index'])
    ->name('inventory.stock.index');
Route::post('inventory/stock', [StockController::class, 'store'])
    ->name('inventory.stock.store');
Route::get('inventory/stock/{item}', [StockController::class, 'show'])
    ->name('inventory.stock.show');
// Only for a row never used; one with a history is part of the ledger.
Route::delete('inventory/stock/{item}', [StockController::class, 'destroy'])
    ->name('inventory.stock.destroy');
Route::post('inventory/stock/{item}/adjustments', [StockAdjustmentController::class, 'store'])
    ->name('inventory.stock.adjustments.store');
// When a SKU in a warehouse counts as running low (P3-29).
Route::patch('inventory/stock/{item}/threshold', [StockController::class, 'threshold'])
    ->name('inventory.stock.threshold');

// What every website is told about stock (§19.1, contract §5.2).
Route::get('inventory/availability', [AvailabilityController::class, 'index'])
    ->name('inventory.availability.index');
