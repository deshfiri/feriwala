<?php

use App\Http\Controllers\Erp\NewStoreOrderController as ErpNewStoreOrderController;
use App\Http\Controllers\Erp\StoreOrderController as ErpStoreOrderController;
use App\Http\Controllers\Erp\StoreOrderLabelController;
use App\Http\Controllers\Erp\StoreOrderPaymentLinkController as ErpStoreOrderPaymentLinkController;
use App\Http\Controllers\Erp\StoreOrderSettlementController as ErpStoreOrderSettlementController;
use App\Http\Controllers\Erp\UnfinishedOrderController as ErpUnfinishedOrderController;
use Illuminate\Support\Facades\Route;

/*
 * Orders customers placed on the partner's storefronts.
 * Loaded by routes/web.php, inside the partner group.
 */

/*
 * Every order the business has, from every source, in one list (D29) —
 * its websites, its connected stores, its wholesale purchases. Each
 * opens on the detail screen of its own kind.
 */
// A Partner's Store Orders: their storefronts' orders, read-only apart from cancelling a Pending one.
Route::get('store-orders', [ErpStoreOrderController::class, 'index'])->name('store-orders.index');
// Taking an order for the Partner's own customer: the picker, the ERP's price, then the order itself.
Route::get('store-orders/products', [ErpStoreOrderController::class, 'products'])->middleware('restricted:manual_order_creation')->name('store-orders.products');
Route::post('store-orders/quote', [ErpStoreOrderController::class, 'quote'])->middleware('restricted:manual_order_creation')->name('store-orders.quote');
Route::post('store-orders', [ErpStoreOrderController::class, 'store'])->middleware('restricted:manual_order_creation')->name('store-orders.store');
// The New order page (D68): earlier customers to reuse, and an earlier order to repeat.
Route::get('store-orders/create', [ErpNewStoreOrderController::class, 'create'])->middleware('restricted:manual_order_creation,store-orders/create')->name('store-orders.create');
Route::get('store-orders/customers', [ErpNewStoreOrderController::class, 'customers'])->middleware('restricted:manual_order_creation')->name('store-orders.customers');
// Orders shoppers began and did not place (D99): ahead of the address that takes any order.
Route::get('store-orders/unfinished', [ErpUnfinishedOrderController::class, 'index'])->name('store-orders.unfinished.index');
Route::put('store-orders/unfinished/settings', [ErpUnfinishedOrderController::class, 'settings'])->name('store-orders.unfinished.settings');
Route::post('store-orders/unfinished/{unfinished}/reminder', [ErpUnfinishedOrderController::class, 'remind'])->middleware('throttle:30,1')->name('store-orders.unfinished.remind');
Route::patch('store-orders/unfinished/{unfinished}', [ErpUnfinishedOrderController::class, 'follow'])->name('store-orders.unfinished.follow');
// A storefront order opens under Orders (D68); its old address still leads there.
Route::get('orders/storefront/{order}', [ErpStoreOrderController::class, 'show'])->name('store-orders.show');
Route::get('store-orders/{order}', fn (string $order) => redirect()->route('store-orders.show', $order, 301));
// A delivered order's settlement statement: on screen, as a PDF and to print.
Route::get('store-orders/{order}/settlement', [ErpStoreOrderSettlementController::class, 'show'])->name('store-orders.settlement');
Route::get('store-orders/{order}/settlement/pdf', [ErpStoreOrderSettlementController::class, 'download'])->name('store-orders.settlement.pdf');
Route::get('store-orders/{order}/settlement/print', [ErpStoreOrderSettlementController::class, 'print'])->name('store-orders.settlement.print');
// An online order's payment link: a fresh one to copy, or sent again to the customer (D68).
Route::post('store-orders/{order}/payment-link', ErpStoreOrderPaymentLinkController::class)->middleware('throttle:30,1')->name('store-orders.payment-link');
// The printable label for a parcel of the Partner's own order; self-scoped in the query.
Route::get('store-orders/{order}/shipments/{shipment}/label', [StoreOrderLabelController::class, 'show'])->name('store-orders.shipments.label');
Route::post('store-orders/{order}/confirmation', [ErpStoreOrderController::class, 'confirm'])->name('store-orders.confirm');
Route::post('store-orders/{order}/confirmation-code', [ErpStoreOrderController::class, 'resendCode'])->name('store-orders.resend-code');
Route::post('store-orders/{order}/cancellation', [ErpStoreOrderController::class, 'cancel'])->middleware('restricted:order_modification')->name('store-orders.cancel');
// Correct the customer's details or address before processing (never items or money).
Route::post('store-orders/{order}/details', [ErpStoreOrderController::class, 'revise'])->middleware('restricted:order_modification')->name('store-orders.details');
// Changing the products of a cash-on-delivery order before processing (D68).
Route::post('store-orders/{order}/lines/preview', [ErpStoreOrderController::class, 'previewLines'])->middleware('throttle:60,1')->middleware('restricted:order_modification')->name('store-orders.lines.preview');
Route::post('store-orders/{order}/lines', [ErpStoreOrderController::class, 'amendLines'])->middleware('restricted:order_modification')->name('store-orders.lines');
