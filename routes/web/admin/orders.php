<?php

use App\Http\Controllers\Admin\OrderBulkController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\OrderDeliveryOutcomeController;
use App\Http\Controllers\Admin\OrderHoldController;
use App\Http\Controllers\Admin\OrderLookupController;
use App\Http\Controllers\Admin\OrderNoteController;
use App\Http\Controllers\Admin\OrderRevisionController;
use App\Http\Controllers\Admin\OrderUndeliveredController;
use App\Http\Controllers\Admin\StoreOrderController as AdminStoreOrderController;
use App\Http\Controllers\Admin\UndeliveredOrderController;
use Illuminate\Support\Facades\Route;

/*
 * Orders and store orders.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Orders (§18.4, §18.5). Reading every order is `order.view`; cancelling
 * one nobody has paid for is `order.edit`, with a reason, audited.
 */
// Every order that did not reach its customer (D56). Before `orders/{order}`.
Route::get('orders/undelivered', [UndeliveredOrderController::class, 'index'])
    ->name('orders.undelivered.index');
// Store Orders, platform-wide: one named action per step, never a chosen status.
Route::get('store-orders', [AdminStoreOrderController::class, 'index'])->name('store-orders.index');
Route::get('store-orders/{order}', [AdminStoreOrderController::class, 'show'])->name('store-orders.show');
Route::post('store-orders/{order}/actions/{action}', [AdminStoreOrderController::class, 'advance'])->name('store-orders.advance');
Route::post('store-orders/{order}/cancellation', [AdminStoreOrderController::class, 'cancel'])->name('store-orders.cancel');
Route::get('orders', [OrderController::class, 'index'])
    ->name('orders.index');
// Each list at its own address (D68); the older ?section= moves there.
Route::get('orders/storefront', [OrderController::class, 'index'])->defaults('section', 'store')->name('orders.storefront');
Route::get('orders/wholesale', [OrderController::class, 'index'])->defaults('section', 'wholesale')->name('orders.wholesale');
/*
 * Many orders at once (§18.4): the same named step for each, checked
 * one by one; their invoices and shipping labels, printed and noted.
 */
Route::post('orders/bulk/steps', [OrderBulkController::class, 'advance'])
    ->middleware('throttle:20,1')
    ->name('orders.bulk.steps');
// Orders left in Processing or Packed with no parcel: booked with the default courier.
Route::post('orders/bulk/booking', [OrderBulkController::class, 'book'])
    ->middleware('throttle:20,1')
    ->name('orders.bulk.book');
// One delivery outcome for many orders at once (D60).
Route::post('orders/bulk/delivery', [OrderBulkController::class, 'delivery'])
    ->middleware('throttle:20,1')
    ->name('orders.bulk.delivery');
Route::get('orders/print/invoices', [OrderBulkController::class, 'invoices'])
    ->name('orders.invoices.print');
Route::post('orders/bulk/labels', [OrderBulkController::class, 'prepareLabels'])
    ->middleware('throttle:20,1')
    ->name('orders.bulk.labels');
Route::get('orders/print/labels', [OrderBulkController::class, 'labels'])
    ->name('orders.labels.print');
// The list's search box as a scanner: an exact code opens its order.
Route::get('orders/lookup', OrderLookupController::class)
    ->middleware('throttle:240,1')
    ->name('orders.lookup');
Route::get('orders/{order}', [OrderController::class, 'show'])
    ->name('orders.show');
// The list's side drawer: one order, as JSON, without leaving the list.
Route::get('orders/{order}/quick-view', [OrderController::class, 'quickView'])
    ->name('orders.quick-view');
// Staff notes on an order (P6-7): append-only.
Route::post('orders/{order}/notes', [OrderNoteController::class, 'store'])
    ->middleware('throttle:30,1')
    ->name('orders.notes.store');
Route::post('orders/{order}/cancellation', [OrderController::class, 'cancel'])
    ->name('orders.cancellation.store');
// Stop an order and let it go on, or take back a cancellation: back to the step it was at (D50).
Route::post('orders/{order}/hold', [OrderHoldController::class, 'hold'])
    ->middleware('throttle:30,1')
    ->name('orders.hold');
Route::post('orders/{order}/hold/release', [OrderHoldController::class, 'release'])
    ->middleware('throttle:30,1')
    ->name('orders.hold.release');
Route::post('orders/{order}/warehoused', [OrderHoldController::class, 'keep'])
    ->name('orders.keep-warehoused');
Route::post('orders/{order}/reinstatement', [OrderHoldController::class, 'reinstate'])
    ->middleware('throttle:30,1')
    ->name('orders.reinstate');

/*
 * Order revisions (D38): correcting an order only through an applied,
 * append-only revision. Each part answers to its own `order.*`
 * permission, checked in the action; a reason is always required
 * (config/reasons.php).
 */
Route::post('orders/{order}/revisions/details', [OrderRevisionController::class, 'details'])
    ->middleware('throttle:20,1')
    ->name('orders.revisions.details');
// The Order Details editor: one save for every tab, and its preview —
// named outside `revisions.*`, which demands a reason a preview need not have.
Route::post('orders/{order}/revisions/amendment', [OrderRevisionController::class, 'amend'])
    ->middleware('throttle:20,1')
    ->name('orders.revisions.amend');
Route::post('orders/{order}/amendment-preview', [OrderRevisionController::class, 'preview'])
    ->middleware('throttle:120,1')
    ->name('orders.amendment-preview');
// The Edit order product picker: what the order's storefront sells, with photos.
Route::get('orders/{order}/amendment-products', [OrderRevisionController::class, 'products'])
    ->middleware('throttle:120,1')
    ->name('orders.amendment-products');

/*
 * Staff source allocation (§5-§8 of the allocation batch, D25).
 * Reading candidates and confirming one both answer to `order.edit`
 * (OrderPolicy::transition) — the same ability cancellation already
 * requires, and the same Gate::before that keeps a business identity
 * out of every `order.*` ability keeps this staff-only.
 */
Route::get('orders/{order}/lines/{item}/sources', [OrderController::class, 'allocationCandidates'])
    ->name('orders.lines.sources');
Route::get('orders/{order}/lines/{item}/sources/search', [OrderController::class, 'searchAllocationSources'])
    ->name('orders.lines.sources.search');
Route::post('orders/{order}/lines/{item}/allocation', [OrderController::class, 'allocate'])
    ->name('orders.lines.allocation.store');
Route::post('orders/{order}/lines/{item}/fulfilment-commitments/{commitment}/advance', [OrderController::class, 'advanceFulfilmentCommitment'])
    ->name('orders.lines.fulfilment-commitments.advance');
// Banij collecting and checking a vendor's goods, and telling it how (D131).
Route::post('orders/{order}/lines/{item}/fulfilment-commitments/{commitment}/check', [OrderController::class, 'checkVendorGoods'])
    ->name('orders.lines.fulfilment-commitments.check');
Route::post('orders/{order}/lines/{item}/fulfilment-commitments/{commitment}/pickup', [OrderController::class, 'setVendorPickup'])
    ->name('orders.lines.fulfilment-commitments.pickup');

/*
 * The cash actually collected for a Non-Conditional line's COD
 * delivery (D-new) — the authoritative event the reseller-earning
 * eligibility gate waits on, alongside `Delivered`. `order.edit`,
 * the same ability every other staff mutation on an order requires.
 */
Route::post('orders/{order}/lines/{item}/cod-collection', [OrderController::class, 'recordCodCollection'])
    ->name('orders.lines.cod-collection.store');

/*
 * The order's own fulfilment/delivery/courier lifecycle (§18, §20,
 * §21) — three independent axes beside the order's own status, each
 * its own guarded transition map.
 */
// One named step at a time, for every order that is not a storefront order (D48).
Route::post('orders/{order}/steps/{action}', [OrderController::class, 'advanceStep'])
    ->name('orders.steps.advance');
Route::post('orders/{order}/fulfilment-status/advance', [OrderController::class, 'advanceFulfilmentStatus'])
    ->name('orders.fulfilment-status.advance');
Route::post('orders/{order}/delivery-status/advance', [OrderController::class, 'advanceDeliveryStatus'])
    ->name('orders.delivery-status.advance');
Route::post('orders/{order}/courier-status/advance', [OrderController::class, 'advanceCourierStatus'])
    ->name('orders.courier-status.advance');

// What actually happened to the parcel, confirmed by staff (D55): the
// settlement preview, then the recorded outcome and the charges it raises.
Route::post('orders/{order}/delivery-outcome/preview', [OrderDeliveryOutcomeController::class, 'preview'])
    ->name('orders.delivery-outcome.preview');
Route::post('orders/{order}/delivery-outcome', [OrderDeliveryOutcomeController::class, 'store'])
    ->middleware('direct-uploads:10,1,evidence')
    ->name('orders.delivery-outcome.store');
// An undelivered order (D56): send it again, or refund the customer who asked.
Route::post('orders/{order}/undelivered/resend', [OrderUndeliveredController::class, 'resend'])
    ->name('orders.undelivered.resend');
Route::post('orders/{order}/undelivered/refund', [OrderUndeliveredController::class, 'refund'])
    ->name('orders.undelivered.refund');
