<?php

use App\Http\Controllers\Api\Mobile\V1\Websites\WebsiteCouponController;
use Illuminate\Support\Facades\Route;

/*
 * The coupons a partner makes for their own website (D44), the same ones the
 * web panel manages. Self-scoped like every website route: another account's
 * website or coupon is a 404. Closed until the business is activated.
 */
Route::middleware('mobile.activated')->prefix('websites/{website}/coupons')->name('websites.coupons.')->group(function () {
    Route::get('/', [WebsiteCouponController::class, 'index'])->name('index');
    Route::post('/', [WebsiteCouponController::class, 'store'])->middleware('restricted:coupon_management')->name('store');
    Route::get('{coupon}', [WebsiteCouponController::class, 'show'])->name('show');
    Route::put('{coupon}', [WebsiteCouponController::class, 'update'])->middleware('restricted:coupon_management')->name('update');
    Route::delete('{coupon}', [WebsiteCouponController::class, 'destroy'])->middleware('restricted:coupon_management')->name('destroy');
});
