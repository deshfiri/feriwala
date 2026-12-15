<?php

use App\Http\Controllers\Erp\CaseController as ErpCaseController;
use App\Http\Controllers\Erp\DamageController as ErpDamageController;
use App\Http\Controllers\Erp\OrderController as BusinessOrderController;
use Illuminate\Support\Facades\Route;

/*
 * Returns, exchanges and damages.
 * Loaded by routes/web.php, inside the partner group.
 */

/*
 * Returns & Exchanges, and My Damages (D35). Self-scoped from the account:
 * another Partner's order, case or damaged item is a 404.
 */
Route::get('cases', [ErpCaseController::class, 'index'])->name('cases.index');
Route::get('cases/request/{order}', [ErpCaseController::class, 'create'])->name('cases.create');
// The storefront's products, searched, for an exchange's "Replace with".
Route::get('cases/request/{order}/products', [ErpCaseController::class, 'replacementProducts'])
    ->middleware('throttle:60,1')
    ->name('cases.replacement-products');
Route::post('cases/request/{order}/estimate', [ErpCaseController::class, 'estimate'])
    ->middleware('throttle:store-actions')
    ->name('cases.estimate');
Route::post('cases/request/{order}', [ErpCaseController::class, 'store'])
    ->middleware('throttle:store-actions')
    ->name('cases.store');
Route::get('cases/{case}', [ErpCaseController::class, 'show'])->name('cases.show');
Route::post('cases/{case}/cancellation', [ErpCaseController::class, 'cancel'])->name('cases.cancel');
// The payment link for what the customer owes on an exchange paid online.
Route::post('cases/{case}/exchange-payment-link', [ErpCaseController::class, 'exchangePaymentLink'])
    ->middleware('throttle:20,1')
    ->name('cases.exchange-payment-link');

Route::get('my-damages', [ErpDamageController::class, 'index'])->name('damages.index');
Route::get('my-damages/report/{order}', [ErpDamageController::class, 'create'])->name('damages.create');
Route::post('my-damages/report/{order}', [ErpDamageController::class, 'store'])
    ->middleware('throttle:store-actions')
    ->name('damages.store');
Route::get('my-damages/{damage}', [ErpDamageController::class, 'show'])->name('damages.show');
Route::post('my-damages/{damage}/delivery', [ErpDamageController::class, 'requestDelivery'])
    ->middleware('throttle:store-actions')
    ->name('damages.delivery.store');
Route::post('my-damages/{damage}/receipt', [ErpDamageController::class, 'confirmReceipt'])->name('damages.receipt.store');

Route::get('orders', [BusinessOrderController::class, 'index'])->name('orders.index');
