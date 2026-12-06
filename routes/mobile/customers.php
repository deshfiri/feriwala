<?php

use App\Http\Controllers\Api\Mobile\V1\Customers\CustomerController;
use Illuminate\Support\Facades\Route;

// The people who bought, store by store; never merged across stores (D29).
// Read-only, behind `order:view`, closed until the business is activated.
Route::middleware('mobile.activated')->prefix('customers')->name('customers.')->group(function () {
    Route::get('/', [CustomerController::class, 'index'])->name('index');
    Route::get('{source}/{customer}', [CustomerController::class, 'show'])
        ->whereIn('source', ['website', 'external'])
        ->name('show');
});
