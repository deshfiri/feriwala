<?php

use App\Http\Controllers\Api\Mobile\V1\Supplier\Offers\OfferController;
use Illuminate\Support\Facades\Route;

// Approved Products and their offers (D25, P13-13); since D131 the vendor sets its own price, availability and stock.
Route::middleware('mobile.operational')->group(function () {
    Route::get('offers', [OfferController::class, 'index'])->name('offers.index');
    Route::get('offers/{offer}', [OfferController::class, 'show'])->name('offers.show');
    Route::post('offers/{offer}/rate', [OfferController::class, 'rate'])->middleware('restricted:price_modification')->name('offers.rate');
    Route::post('offers/{offer}/availability', [OfferController::class, 'availability'])->middleware('restricted:stock_management')->name('offers.availability');
    Route::post('offers/{offer}/stock', [OfferController::class, 'stock'])->middleware('restricted:stock_management')->name('offers.stock');
});
