<?php

use App\Http\Controllers\Erp\CustomerController as BusinessCustomerController;
use App\Http\Controllers\Erp\CustomerHistoryController as ErpCustomerHistoryController;
use App\Http\Controllers\Erp\OrderController as BusinessOrderController;
use App\Http\Controllers\Erp\WholesaleChangePaymentReturnController;
use App\Http\Controllers\Erp\WholesaleOrderPaymentReturnController;
use Illuminate\Support\Facades\Route;

/*
 * Every order in one list, customers, and wholesale payment returns.
 * Loaded by routes/web.php, inside the partner group.
 */

// Each list at its own address (D68): /orders is every order.
Route::get('orders/storefront', [BusinessOrderController::class, 'index'])->defaults('section', 'store')->name('orders.storefront');
Route::get('orders/wholesale', [BusinessOrderController::class, 'index'])->defaults('section', 'wholesale')->name('orders.wholesale');
Route::get('orders/export', [BusinessOrderController::class, 'export'])
    ->middleware('throttle:store-actions')
    ->name('orders.export');
Route::get('orders/external/{order}', [BusinessOrderController::class, 'showExternal'])->name('orders.external.show');
// One order for the list's "View" drawer, of any kind, from the reader's own account.
Route::get('orders/{kind}/{order}/quick-view', [BusinessOrderController::class, 'quickView'])
    ->whereIn('kind', ['website', 'wholesale', 'external'])
    ->name('orders.quick-view');

// A customer's history in this business's own shops, opened from their order (D47).
Route::prefix('orders/{kind}/{order}/customer-history')->whereIn('kind', ['website', 'external'])->name('orders.customer-history.')->group(function () {
    Route::get('/', [ErpCustomerHistoryController::class, 'show'])->name('show');
    Route::post('check', [ErpCustomerHistoryController::class, 'check'])->name('check');
    Route::post('list', [ErpCustomerHistoryController::class, 'list'])->name('list');
    Route::post('release', [ErpCustomerHistoryController::class, 'release'])->name('release');
    Route::post('reject', [ErpCustomerHistoryController::class, 'reject'])->name('reject');
});

// The people who bought, store by store; never merged across stores (D29).
Route::get('customers', [BusinessCustomerController::class, 'index'])->name('customers.index');
Route::get('customers/{source}/{customer}', [BusinessCustomerController::class, 'show'])
    ->whereIn('source', ['website', 'external'])
    ->name('customers.show');

// Where the gateway sends the person back to, naming the order (§26.4).
// None of them settles anything on the browser's word. GET only; a
// posted return reaches the stateless receiver first.
Route::get('wholesale/orders/{order}/payment/return', [WholesaleOrderPaymentReturnController::class, 'success'])
    ->name('wholesale.orders.payment.return');
Route::get('wholesale/orders/{order}/payment/cancelled', [WholesaleOrderPaymentReturnController::class, 'cancelled'])
    ->name('wholesale.orders.payment.cancelled');
Route::get('wholesale/orders/{order}/payment/failed', [WholesaleOrderPaymentReturnController::class, 'failed'])
    ->name('wholesale.orders.payment.failed');
// The same, for the payment of a change to a paid order (D70).
Route::get('wholesale/orders/{order}/changes/{change}/payment/return', [WholesaleChangePaymentReturnController::class, 'success'])
    ->name('wholesale.orders.changes.payment.return');
Route::get('wholesale/orders/{order}/changes/{change}/payment/cancelled', [WholesaleChangePaymentReturnController::class, 'cancelled'])
    ->name('wholesale.orders.changes.payment.cancelled');
Route::get('wholesale/orders/{order}/changes/{change}/payment/failed', [WholesaleChangePaymentReturnController::class, 'failed'])
    ->name('wholesale.orders.changes.payment.failed');
