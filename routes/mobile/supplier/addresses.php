<?php

use App\Http\Controllers\Api\Mobile\V1\Supplier\Addresses\AddressController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\Locations\LocationLookupController;
use Illuminate\Support\Facades\Route;

// Registered, pickup and return addresses, and the location directory behind
// their forms. Approved Suppliers only, as the web's `supplier.operational` group.
Route::middleware('mobile.operational')->group(function () {
    Route::get('addresses', [AddressController::class, 'index'])->name('addresses.index');
    Route::post('addresses', [AddressController::class, 'store'])->name('addresses.store');
    Route::put('addresses/{address}', [AddressController::class, 'update'])->name('addresses.update');
    Route::post('addresses/{address}/default', [AddressController::class, 'setDefault'])->name('addresses.default');
    Route::post('addresses/{address}/archive', [AddressController::class, 'archive'])->name('addresses.archive');

    Route::get('locations/districts', [LocationLookupController::class, 'districts'])->name('locations.districts');
    Route::get('locations/areas', [LocationLookupController::class, 'areas'])->name('locations.areas');
    Route::get('locations/divisions', [LocationLookupController::class, 'divisions'])->name('locations.divisions');
    Route::get('locations/{type}/{sourceId}/children', [LocationLookupController::class, 'children'])->name('locations.children');
});
