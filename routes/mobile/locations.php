<?php

use App\Http\Controllers\Api\Mobile\V1\Locations\LocationController;
use Illuminate\Support\Facades\Route;

// The location directory's lookups. District → Area is open before activation
// too: the activation payment asks for a billing address chosen that way, as
// the web panel's lookups already are.
Route::prefix('locations')->name('locations.')->group(function () {
    Route::get('districts', [LocationController::class, 'districts'])->name('districts');
    Route::get('areas', [LocationController::class, 'areas'])->name('areas');
});

// The older cascade stays behind the same activation gate as the address
// forms it serves.
Route::middleware('mobile.activated')->prefix('locations')->name('locations.')->group(function () {
    Route::get('divisions', [LocationController::class, 'divisions'])->name('divisions');
    Route::get('{type}/{sourceId}/children', [LocationController::class, 'children'])->name('children');
});
