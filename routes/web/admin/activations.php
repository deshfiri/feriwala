<?php

use App\Http\Controllers\Admin\ActivationReviewController;
use Illuminate\Support\Facades\Route;

/*
 * The activation queue.
 * Loaded by routes/web.php, inside the admin group.
 */

// The last gate before an account can trade (§5.1, §44).
Route::get('activations', [ActivationReviewController::class, 'index'])->name('activations.index');
Route::get('activations/{account}', [ActivationReviewController::class, 'show'])->name('activations.show');
// Three outcomes, three routes. §5.3 gives approval-pending no generic
// "reject", and a shared decline endpoint would invite one.
Route::post('activations/{account}/approve', [ActivationReviewController::class, 'approve'])
    ->name('activations.approve');
Route::post('activations/{account}/request-resubmission', [ActivationReviewController::class, 'requestResubmission'])
    ->name('activations.request-resubmission');
// Part of a submitted application back to the partner (D39).
Route::post('activations/{account}/request-correction', [ActivationReviewController::class, 'requestCorrection'])
    ->name('activations.request-correction');
// This partner's own KYC selfie setting (D39).
Route::put('activations/{account}/selfie', [ActivationReviewController::class, 'selfie'])
    ->name('activations.selfie');
// Staff's manual check of the preferred domain (D39); buys nothing.
Route::put('activations/{account}/domain-check', [ActivationReviewController::class, 'domainCheck'])
    ->name('activations.domain-check');
Route::post('activations/{account}/suspend', [ActivationReviewController::class, 'suspend'])
    ->name('activations.suspend');
// Not a fourth outcome: a hold decides nothing about the account, it
// only takes it off the automatic path so a person decides instead
// (D27). Release is the same route with `release`.
Route::post('activations/{account}/hold', [ActivationReviewController::class, 'hold'])
    ->name('activations.hold');
