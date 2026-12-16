<?php

use App\Http\Controllers\Admin\CaseController as AdminCaseController;
use App\Http\Controllers\Admin\CourierReturnController;
use App\Http\Controllers\Admin\DamageCaseActionController;
use App\Http\Controllers\Admin\OrderReturnController;
use App\Http\Controllers\Admin\ReturnCaseActionController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
 * Returns, exchanges and damages.
 * Loaded by routes/web.php, inside the admin group.
 */

Route::get('cases', [AdminCaseController::class, 'index'])->name('cases.index');
Route::get('cases/returns/{return}', [AdminCaseController::class, 'showReturn'])->name('cases.returns.show');
Route::get('cases/damages/{damage}', [AdminCaseController::class, 'showDamage'])->name('cases.damages.show');
// A parcel coming back from the courier undelivered: received into stock or damaged stock.
Route::get('cases/courier-returns/{courierReturn}', [CourierReturnController::class, 'show'])->name('cases.courier-returns.show');
Route::post('cases/courier-returns/{courierReturn}/receipt', [CourierReturnController::class, 'receive'])->name('cases.courier-returns.receipt');

Route::prefix('cases/returns/{return}')->name('cases.returns.')->group(function () {
    Route::post('approval', [ReturnCaseActionController::class, 'approve'])->name('approval');
    Route::post('rejection', [ReturnCaseActionController::class, 'reject'])->name('rejection');
    Route::post('parcel', [ReturnCaseActionController::class, 'receiveParcel'])->name('parcel');
    Route::post('inspection-start', [ReturnCaseActionController::class, 'startInspection'])->name('inspection-start');
    Route::post('inspection-approval', [ReturnCaseActionController::class, 'approveInspection'])->name('inspection-approval');
    Route::post('inspection-rejection', [ReturnCaseActionController::class, 'rejectInspection'])->name('inspection-rejection');
    Route::post('responsibility', [ReturnCaseActionController::class, 'changeResponsibility'])->name('responsibility');
    Route::post('delivery-bearer', [ReturnCaseActionController::class, 'changeDeliveryBearer'])->name('delivery-bearer');
    Route::post('exchange-payment-link', [ReturnCaseActionController::class, 'exchangePaymentLink'])
        ->middleware('throttle:20,1')
        ->name('exchange-payment-link');
    Route::post('settlement', [ReturnCaseActionController::class, 'settle'])->name('settlement');
    Route::post('collection', [ReturnCaseActionController::class, 'recordCollection'])->name('collection');
    Route::post('damages', [ReturnCaseActionController::class, 'openDamage'])->name('damages.store');
    Route::post('evidence', [ReturnCaseActionController::class, 'addEvidence'])->middleware('direct-uploads:10,1,file')->name('evidence.store');
});

Route::prefix('cases/damages/{damage}')->name('cases.damages.')->group(function () {
    Route::post('parcel', [DamageCaseActionController::class, 'receiveParcel'])->name('parcel');
    Route::post('inspection-start', [DamageCaseActionController::class, 'startInspection'])->name('inspection-start');
    Route::post('inspection', [DamageCaseActionController::class, 'recordInspection'])->name('inspection');
    Route::post('rejection', [DamageCaseActionController::class, 'reject'])->name('rejection');
    Route::post('liability', [DamageCaseActionController::class, 'assignLiability'])->name('liability');
    Route::post('finalization', [DamageCaseActionController::class, 'finalize'])->name('finalization');
    Route::post('responsibility', [DamageCaseActionController::class, 'changeResponsibility'])->name('responsibility');
    Route::post('dispatch', [DamageCaseActionController::class, 'dispatch'])->name('dispatch');
    Route::post('receipt', [DamageCaseActionController::class, 'confirmReceipt'])->name('receipt');
    Route::post('outstanding/{charge}', [DamageCaseActionController::class, 'settleOutstanding'])->name('outstanding');
    Route::post('evidence', [DamageCaseActionController::class, 'addEvidence'])->middleware('direct-uploads:10,1,file')->name('evidence.store');
});

// The old returns desk: its queue is now the unified one. A return placed
// before the case workflow still opens on the page it always had.
Route::get('returns', fn () => redirect()->route('admin.cases.index', ['type' => 'return']))
    ->name('returns.index');
Route::get('returns/{return}', [OrderReturnController::class, 'show'])
    ->name('returns.show');
Route::post('returns/{return}/approval', [OrderReturnController::class, 'approve'])
    ->name('returns.approval.store');
Route::post('returns/{return}/rejection', [OrderReturnController::class, 'reject'])
    ->name('returns.rejection.store');
Route::post('returns/{return}/receipt', [OrderReturnController::class, 'receive'])
    ->name('returns.receipt.store');
Route::post('returns/{return}/refund', [OrderReturnController::class, 'refund'])
    ->name('returns.refund.store');
Route::post('returns/{return}/refund/decision', [OrderReturnController::class, 'decideRefund'])
    ->name('returns.refund.decision.store');
Route::post('returns/{return}/refund/settlement', [OrderReturnController::class, 'settle'])
    ->middleware(RequirePassword::class)
    ->name('returns.refund.settlement.store');
