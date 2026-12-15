<?php

use App\Http\Controllers\Admin\StorefrontProfitController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
 * Partner storefront profit.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Partner Storefront profit. Seen with `order.view`; confirming a COD
 * collection and retrying a technical failure need `order.edit`;
 * deciding an unproven cost needs `wallet.adjust_wallet`, a freshly
 * confirmed password and two-factor.
 */
Route::get('storefront-profits', [StorefrontProfitController::class, 'index'])->name('storefront-profits.index');
// Read-only: exchanges settled before the original sale stood (decided 2026-12-14).
Route::get('storefront-profits/exchange-review', [StorefrontProfitController::class, 'exchangeReview'])->name('storefront-profits.exchange-review');
// Give back what the review shows, once approved (decided 2026-12-14).
Route::post('storefront-profits/exchange-review/give-back', [StorefrontProfitController::class, 'giveBackExchangeProfits'])
    ->middleware(RequirePassword::class)
    ->name('storefront-profits.exchange-review.give-back');
Route::get('storefront-profits/{profit}', [StorefrontProfitController::class, 'show'])->name('storefront-profits.show');
Route::post('storefront-profits/{profit}/retry', [StorefrontProfitController::class, 'retry'])->name('storefront-profits.retry');
Route::post('storefront-profits/{profit}/hold-release', [StorefrontProfitController::class, 'clearHold'])
    ->middleware(RequirePassword::class)
    ->name('storefront-profits.hold-release');
Route::post('storefront-profits/{profit}/correction', [StorefrontProfitController::class, 'correct'])
    ->middleware(RequirePassword::class)
    ->name('storefront-profits.correct');
Route::post('orders/{order}/storefront-cod-collection', [StorefrontProfitController::class, 'confirmCod'])
    ->name('orders.storefront-cod-collection.store');
Route::post('orders/{order}/storefront-cod-collection/preview', [StorefrontProfitController::class, 'previewCod'])
    ->middleware('throttle:60,1')
    ->name('orders.storefront-cod-collection.preview');
