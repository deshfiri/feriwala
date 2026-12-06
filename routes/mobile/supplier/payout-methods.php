<?php

use App\Http\Controllers\Api\Mobile\V1\Supplier\Banks\BankLookupController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\PayoutMethods\PayoutMethodController;
use Illuminate\Support\Facades\Route;

// The Supplier's own payout methods (D25, P13-24) and the bank directory behind
// the bank form. Approved Suppliers only. Archiving wants `current_password`.
Route::middleware('mobile.operational')->group(function () {
    Route::get('payout-methods', [PayoutMethodController::class, 'index'])->name('payout-methods.index');
    Route::post('payout-methods', [PayoutMethodController::class, 'store'])->name('payout-methods.store');
    Route::put('payout-methods/{method}', [PayoutMethodController::class, 'update'])->name('payout-methods.update');
    Route::post('payout-methods/{method}/default', [PayoutMethodController::class, 'setDefault'])->name('payout-methods.default');
    Route::post('payout-methods/{method}/archive', [PayoutMethodController::class, 'archive'])->name('payout-methods.archive');

    Route::get('banks', [BankLookupController::class, 'banks'])->name('banks.index');
    Route::get('banks/{bankCode}/branches', [BankLookupController::class, 'branches'])->name('banks.branches');
});
