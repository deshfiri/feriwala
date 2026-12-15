<?php

use App\Http\Controllers\Admin\OrderCaseRequestController;
use Illuminate\Support\Facades\Route;

/*
 * Returns and cases opened on an order.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * The returns desk (§18.2, §19.1, §26.3, P6-12). Each step asks for its
 * own permission — see OrderReturnController — and recording a refund
 * settled by hand sits behind a freshly confirmed password, as sending
 * one does.
 */
/*
 * Returns, exchanges and damages in one workspace (D35). Each step is one
 * route, which runs one action; the action checks the permission and the
 * stage again, so the buttons the screen offers are never the boundary.
 */
// Staff opening a return or an exchange on a Partner's order (D35, spec §6).
Route::get('orders/{order}/cases/create', [OrderCaseRequestController::class, 'create'])->name('orders.cases.create');
Route::get('orders/{order}/cases/products', [OrderCaseRequestController::class, 'replacementProducts'])
    ->middleware('throttle:60,1')
    ->name('orders.cases.products');
Route::post('orders/{order}/cases/estimate', [OrderCaseRequestController::class, 'estimate'])
    ->middleware('throttle:60,1')
    ->name('orders.cases.estimate');
Route::post('orders/{order}/cases', [OrderCaseRequestController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('orders.cases.store');
