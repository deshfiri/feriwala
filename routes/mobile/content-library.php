<?php

use App\Http\Controllers\Api\Mobile\V1\ContentLibrary\ContentLibraryController;
use Illuminate\Support\Facades\Route;

/*
 * The Partner's Content Library (D90): the products that have content, newest
 * release first, and one product's releases. Read-only, and closed until the
 * business is activated, as on the web.
 */
Route::middleware('mobile.activated')->prefix('content-library')->name('content-library.')->group(function () {
    Route::get('/', [ContentLibraryController::class, 'index'])->name('index');
    Route::get('{product}', [ContentLibraryController::class, 'show'])->name('show');
});
