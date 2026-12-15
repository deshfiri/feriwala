<?php

use App\Http\Controllers\Admin\CourierBookingController;
use App\Http\Controllers\Admin\ShipmentController;
use App\Http\Controllers\Admin\ShipmentLabelController;
use App\Http\Controllers\Admin\SteadfastBookingController;
use Illuminate\Support\Facades\Route;

/*
 * Shipments, labels and courier bookings.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * The courier-neutral shipment domain (Advanced Order Management
 * batch, Commit 5; §21, D8). Creating one is reached from Order
 * Detail's own "Create shipment" dialog; the index/show pair are
 * their own screens under Shipments/Courier.
 */
Route::get('shipments', [ShipmentController::class, 'index'])
    ->name('shipments.index');
Route::get('shipments/{shipment}', [ShipmentController::class, 'show'])
    ->name('shipments.show');
Route::post('orders/{order}/shipments', [ShipmentController::class, 'store'])
    ->name('orders.shipments.store');
Route::post('shipments/{shipment}/status/advance', [ShipmentController::class, 'advanceStatus'])
    ->name('shipments.status.advance');
// The courier's own references, read from its panel; never calls it.
Route::post('shipments/{shipment}/courier-references', [ShipmentController::class, 'recordReferences'])
    ->name('shipments.courier-references.store');
// Shipping labels: printed from the frozen snapshot; issuing and
// correcting never call the courier.
Route::get('shipments/{shipment}/label', [ShipmentLabelController::class, 'show'])
    ->name('shipments.label.show');
Route::post('shipments/{shipment}/label', [ShipmentLabelController::class, 'store'])
    ->middleware('throttle:30,1')->name('shipments.label.store');
Route::post('shipments/{shipment}/label/corrections', [ShipmentLabelController::class, 'reissue'])
    ->name('shipments.label.reissue');
Route::get('shipment-labels/print', [ShipmentLabelController::class, 'batch'])
    ->name('shipment-labels.batch');

/*
 * Steadfast booking. Every real call creates a live consignment, so the
 * throttle is a second line behind the one-live-attempt-per-order rule.
 * Reconciling settles an uncertain booking without booking again.
 */
Route::post('orders/{order}/steadfast-booking', [SteadfastBookingController::class, 'store'])
    ->middleware('throttle:10,1')->name('orders.steadfast-booking.store');
// "Book courier": the default courier chosen under Settings → Couriers.
Route::post('orders/{order}/courier-booking', [CourierBookingController::class, 'store'])
    ->middleware('throttle:10,1')->name('orders.courier-booking.store');
Route::post('courier/booking-attempts/{attempt}/reconcile', [SteadfastBookingController::class, 'reconcile'])
    ->middleware('throttle:20,1')->name('courier.booking-attempts.reconcile');
Route::post('courier/booking-attempts/{attempt}/not-booked', [SteadfastBookingController::class, 'markNotBooked'])
    ->name('courier.booking-attempts.not-booked');
// "Check courier status now": asks Steadfast about one parcel.
Route::post('shipments/{shipment}/steadfast-sync', [SteadfastBookingController::class, 'sync'])
    ->middleware('throttle:20,1')->name('shipments.steadfast-sync');
