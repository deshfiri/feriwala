<?php

use App\Http\Controllers\Api\Mobile\V1\Supplier\Password\NewSupplierPasswordController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\Password\SupplierPasswordResetLinkController;
use Illuminate\Support\Facades\Route;

// Forgotten passwords, against the `suppliers` broker only. No token yet, so
// each is throttled by address.
Route::post('password/forgot', [SupplierPasswordResetLinkController::class, 'store'])->middleware('throttle:5,1,mobile-supplier-password-forgot')->name('password.forgot');
Route::post('password/reset', [NewSupplierPasswordController::class, 'store'])->middleware('throttle:5,1,mobile-supplier-password-reset')->name('password.reset');
