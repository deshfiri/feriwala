<?php

use App\Http\Controllers\Admin\DeletionRequestController;
use App\Http\Controllers\Admin\KycBatchTemplateController;
use App\Http\Controllers\Admin\KycReviewController;
use App\Http\Controllers\Admin\KycSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * KYC batches, submissions and past deletion requests.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * KYC batch templates (D30): the list, the builder, the preview and the acts
 * that take one live. Its own prefix, so "kyc/{submission}" below can never
 * read one of these as a submission.
 */
// Called "KYC batches" until 2026-12-18; an old link still lands on the page.
Route::get('kyc-batches/{rest?}', fn (?string $rest = null) => redirect('/admin/verification-requirements'.($rest === null ? '' : '/'.$rest), 301))
    ->where('rest', '.*');
Route::get('verification-requirements', [KycBatchTemplateController::class, 'index'])->name('kyc.batch-builder.index');
Route::post('verification-requirements', [KycBatchTemplateController::class, 'store'])->name('kyc.batch-builder.store');
Route::get('verification-requirements/{batch}', [KycBatchTemplateController::class, 'edit'])->name('kyc.batch-builder.edit');
Route::patch('verification-requirements/{batch}', [KycBatchTemplateController::class, 'update'])->name('kyc.batch-builder.update');
Route::put('verification-requirements/{batch}/structure', [KycBatchTemplateController::class, 'structure'])->name('kyc.batch-builder.structure');
Route::get('verification-requirements/{batch}/preview', [KycBatchTemplateController::class, 'preview'])->name('kyc.batch-builder.preview');
Route::post('verification-requirements/{batch}/clone', [KycBatchTemplateController::class, 'clone'])->name('kyc.batch-builder.clone');
Route::post('verification-requirements/{batch}/publish', [KycBatchTemplateController::class, 'publish'])->name('kyc.batch-builder.publish');
Route::patch('verification-requirements/{batch}/active', [KycBatchTemplateController::class, 'active'])->name('kyc.batch-builder.active');
Route::patch('verification-requirements/{batch}/default', [KycBatchTemplateController::class, 'default'])->name('kyc.batch-builder.default');
Route::delete('verification-requirements/{batch}', [KycBatchTemplateController::class, 'destroy'])->name('kyc.batch-builder.destroy');

// Before "kyc/{submission}", which would take "settings" for a submission.
Route::get('kyc/settings', [KycSettingsController::class, 'index'])->name('kyc.settings.index');
Route::put('kyc/settings', [KycSettingsController::class, 'update'])->name('kyc.settings.update');
Route::put('kyc/settings/newly-required', [KycSettingsController::class, 'updateNewlyRequired'])->name('kyc.settings.newly-required');
Route::get('kyc', [KycReviewController::class, 'index'])->name('kyc.index');
Route::get('kyc/{submission}', [KycReviewController::class, 'show'])->name('kyc.show');
Route::post('kyc/{submission}/decide', [KycReviewController::class, 'decide'])->name('kyc.decide');
Route::post('kyc/{submission}/section', [KycReviewController::class, 'decideSection'])->name('kyc.section');
Route::post('kyc/{submission}/evidence-review', [KycReviewController::class, 'reviewEvidence'])->name('kyc.evidence-review');
Route::get('kyc/{submission}/evidence-value', [KycReviewController::class, 'revealValue'])->name('kyc.evidence-value');

/*
 * Past requests to have an account erased (§5.3), kept as history only.
 * Banij no longer erases or deletes accounts (config/accounts.php), so
 * there is nothing left to approve or reject here.
 */
Route::get('deletions', [DeletionRequestController::class, 'index'])->name('deletions.index');
Route::get('deletions/{deletionRequest}', [DeletionRequestController::class, 'show'])->name('deletions.show');
