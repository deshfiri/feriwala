<?php

use App\Http\Controllers\Erp\WholesaleCartController;
use App\Http\Controllers\Erp\WholesaleCheckoutController;
use App\Http\Controllers\Erp\WholesaleOrderController;
use Illuminate\Support\Facades\Route;

/*
 * The wholesale cart, checkout and orders.
 * Loaded by routes/web.php, inside the partner group.
 */

/*
 * The ERP wholesale cart (§14, P4-4, P4-5). Self-scoped through the
 * signed-in person: no cart identifier in any URL, and a line is found
 * only inside the requester's own cart. Every figure is priced again on
 * the server; nothing the browser sends is charged.
 */
Route::get('wholesale/cart', [WholesaleCartController::class, 'show'])
    ->middleware('restricted:wholesale_ordering,wholesale/cart')
    ->name('wholesale.cart.show');
Route::post('wholesale/cart/items', [WholesaleCartController::class, 'store'])
    ->middleware('restricted:wholesale_ordering')
    ->name('wholesale.cart.items.store');
Route::patch('wholesale/cart/items/{item}', [WholesaleCartController::class, 'update'])
    ->middleware('restricted:wholesale_ordering')
    ->name('wholesale.cart.items.update');
Route::delete('wholesale/cart/items/{item}', [WholesaleCartController::class, 'destroy'])
    ->name('wholesale.cart.items.destroy');
Route::post('wholesale/cart/prices', [WholesaleCartController::class, 'acceptPrices'])
    ->middleware('restricted:wholesale_ordering')
    ->name('wholesale.cart.prices.accept');

// Wholesale checkout (§14, P4-6), over the person's own cart.
Route::get('wholesale/checkout', [WholesaleCheckoutController::class, 'show'])
    ->middleware('restricted:wholesale_ordering,wholesale/checkout')
    ->name('wholesale.checkout.show');
Route::put('wholesale/checkout/coupon', [WholesaleCheckoutController::class, 'applyCoupon'])
    ->middleware('throttle:coupon-codes')
    ->middleware('restricted:wholesale_ordering')
    ->name('wholesale.checkout.coupon.apply');
Route::delete('wholesale/checkout/coupon', [WholesaleCheckoutController::class, 'removeCoupon'])
    ->name('wholesale.checkout.coupon.remove');
Route::put('wholesale/checkout/destination', [WholesaleCheckoutController::class, 'chooseDestination'])
    ->middleware('restricted:wholesale_ordering')
    ->name('wholesale.checkout.destination.update');
Route::put('wholesale/checkout/address', [WholesaleCheckoutController::class, 'useAddress'])
    ->middleware('restricted:wholesale_ordering')
    ->name('wholesale.checkout.address.use');
Route::put('wholesale/checkout/addresses/{type}', [WholesaleCheckoutController::class, 'updateAddress'])
    ->whereIn('type', ['billing', 'shipping'])
    ->middleware('restricted:wholesale_ordering')
    ->name('wholesale.checkout.addresses.update');
Route::post('wholesale/checkout/confirmation', [WholesaleCheckoutController::class, 'confirm'])
    ->middleware('restricted:wholesale_ordering')
    ->name('wholesale.checkout.confirmation.store');
Route::delete('wholesale/checkout/confirmation', [WholesaleCheckoutController::class, 'withdrawConfirmation'])
    ->name('wholesale.checkout.confirmation.destroy');

// The account's own wholesale orders (§10.2, P4-9–P4-12).
Route::get('wholesale/orders', [WholesaleOrderController::class, 'index'])
    ->name('wholesale.orders.index');
Route::post('wholesale/orders', [WholesaleOrderController::class, 'store'])
    ->middleware('restricted:wholesale_ordering')
    ->name('wholesale.orders.store');
// A wholesale order opens under Orders (D68); its old address still leads there.
Route::get('orders/wholesale/{order}', [WholesaleOrderController::class, 'show'])
    ->name('wholesale.orders.show');
Route::get('wholesale/orders/{order}', fn (string $order) => redirect()->route('wholesale.orders.show', $order, 301));
Route::post('wholesale/orders/{order}/payment', [WholesaleOrderController::class, 'pay'])
    ->name('wholesale.orders.payment.store');
Route::post('wholesale/orders/{order}/cancellation', [WholesaleOrderController::class, 'cancel'])
    ->middleware('restricted:order_modification')
    ->name('wholesale.orders.cancellation.store');
// Correcting where it goes and the note before packing (D68).
Route::post('wholesale/orders/{order}/details', [WholesaleOrderController::class, 'revise'])
    ->middleware('restricted:order_modification')
    ->name('wholesale.orders.details');
// Changing a paid order's products until Banij starts on it (D71).
Route::get('wholesale/orders/{order}/products', [WholesaleOrderController::class, 'products'])
    ->middleware('restricted:order_modification')
    ->name('wholesale.orders.products');
Route::post('wholesale/orders/{order}/lines/preview', [WholesaleOrderController::class, 'previewLines'])
    ->middleware('throttle:60,1')
    ->middleware('restricted:order_modification')
    ->name('wholesale.orders.lines.preview');
Route::post('wholesale/orders/{order}/lines', [WholesaleOrderController::class, 'amendLines'])
    ->middleware('restricted:order_modification')
    ->name('wholesale.orders.lines');
// A change the wallet cannot cover yet: kept, paid online, finished or let go (D71).
Route::post('wholesale/orders/{order}/changes', [WholesaleOrderController::class, 'storeChange'])
    ->middleware('throttle:20,1')
    ->middleware('restricted:order_modification')
    ->name('wholesale.orders.changes.store');
Route::post('wholesale/orders/{order}/changes/{change}/finish', [WholesaleOrderController::class, 'finishChange'])
    ->name('wholesale.orders.changes.finish');
Route::post('wholesale/orders/{order}/changes/{change}/payment', [WholesaleOrderController::class, 'payChange'])
    ->middleware('throttle:20,1')
    ->name('wholesale.orders.changes.pay');
Route::post('wholesale/orders/{order}/changes/{change}/cancellation', [WholesaleOrderController::class, 'cancelChange'])
    ->name('wholesale.orders.changes.cancel');
