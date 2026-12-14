<?php

use App\Http\Controllers\Api\Mobile\V1\Receipts\ReceiptController;
use Illuminate\Support\Facades\Route;

/*
 * The business's own payment receipts (§26.4). Outside `mobile.activated`, as on
 * the web (`subscription.receipts.*` is on the §5.4 allow-list): an account needs
 * proof of what it has paid whatever state it is in.
 */
Route::prefix('receipts')->name('receipts.')->group(function () {
    Route::get('/', [ReceiptController::class, 'index'])->name('index');
    Route::get('{receipt}', [ReceiptController::class, 'show'])->name('show');
});
