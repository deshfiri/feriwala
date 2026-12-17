<?php

use App\Http\Controllers\Admin\DeletionRequestController;
use App\Http\Controllers\Admin\KycBatchController;
use App\Http\Controllers\Admin\KycBatchTemplateController;
use App\Http\Controllers\Admin\KycDocumentTypeController;
use App\Http\Controllers\Admin\KycReviewController;
use Illuminate\Support\Facades\Route;

/*
 * KYC requirements, batches, submissions and past deletion requests.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * The requirement catalogue (§7.2).
 *
 * Platform configuration, with no account in any of it: scoping is
 * expressed as rules about packages and countries, so nothing here can
 * reveal what one particular business was asked for.
 */
Route::get('kyc/document-types', [KycDocumentTypeController::class, 'index'])
    ->name('kyc.document-types.index');
Route::post('kyc/document-types', [KycDocumentTypeController::class, 'store'])
    ->name('kyc.document-types.store');
Route::post('kyc/document-types/reorder', [KycDocumentTypeController::class, 'reorder'])
    ->name('kyc.document-types.reorder');
Route::patch('kyc/document-types/{documentType}', [KycDocumentTypeController::class, 'update'])
    ->name('kyc.document-types.update');
Route::patch('kyc/document-types/{documentType}/active', [KycDocumentTypeController::class, 'setActive'])
    ->name('kyc.document-types.active');
Route::post('kyc/document-types/{documentType}/archive', [KycDocumentTypeController::class, 'archive'])
    ->name('kyc.document-types.archive');
Route::delete('kyc/document-types/{documentType}', [KycDocumentTypeController::class, 'destroy'])
    ->name('kyc.document-types.destroy');

/*
 * Verification batches: the groups of criteria an applicant completes in
 * one submission, and the package and country rules saying who is asked
 * for each. They live on the criteria screen; these are only its actions.
 */
Route::post('kyc/batches', [KycBatchController::class, 'store'])->name('kyc.batches.store');
Route::post('kyc/batches/reorder', [KycBatchController::class, 'reorder'])->name('kyc.batches.reorder');
Route::patch('kyc/batches/{batch}', [KycBatchController::class, 'update'])->name('kyc.batches.update');
Route::patch('kyc/batches/{batch}/active', [KycBatchController::class, 'setActive'])->name('kyc.batches.active');
Route::post('kyc/batches/{batch}/archive', [KycBatchController::class, 'archive'])->name('kyc.batches.archive');
Route::delete('kyc/batches/{batch}', [KycBatchController::class, 'destroy'])->name('kyc.batches.destroy');

/*
 * KYC batch templates (D30): the list, the builder, the preview and the acts
 * that take one live. Its own prefix, so "kyc/{submission}" below can never
 * read one of these as a submission.
 */
Route::get('kyc-batches', [KycBatchTemplateController::class, 'index'])->name('kyc.batch-builder.index');
Route::post('kyc-batches', [KycBatchTemplateController::class, 'store'])->name('kyc.batch-builder.store');
Route::get('kyc-batches/{batch}', [KycBatchTemplateController::class, 'edit'])->name('kyc.batch-builder.edit');
Route::patch('kyc-batches/{batch}', [KycBatchTemplateController::class, 'update'])->name('kyc.batch-builder.update');
Route::put('kyc-batches/{batch}/structure', [KycBatchTemplateController::class, 'structure'])->name('kyc.batch-builder.structure');
Route::get('kyc-batches/{batch}/preview', [KycBatchTemplateController::class, 'preview'])->name('kyc.batch-builder.preview');
Route::post('kyc-batches/{batch}/clone', [KycBatchTemplateController::class, 'clone'])->name('kyc.batch-builder.clone');
Route::post('kyc-batches/{batch}/publish', [KycBatchTemplateController::class, 'publish'])->name('kyc.batch-builder.publish');
Route::patch('kyc-batches/{batch}/active', [KycBatchTemplateController::class, 'active'])->name('kyc.batch-builder.active');
Route::patch('kyc-batches/{batch}/default', [KycBatchTemplateController::class, 'default'])->name('kyc.batch-builder.default');
Route::delete('kyc-batches/{batch}', [KycBatchTemplateController::class, 'destroy'])->name('kyc.batch-builder.destroy');

Route::get('kyc', [KycReviewController::class, 'index'])->name('kyc.index');
Route::get('kyc/{submission}', [KycReviewController::class, 'show'])->name('kyc.show');
Route::post('kyc/{submission}/decide', [KycReviewController::class, 'decide'])->name('kyc.decide');
Route::post('kyc/{submission}/evidence-review', [KycReviewController::class, 'reviewEvidence'])->name('kyc.evidence-review');
Route::get('kyc/{submission}/evidence-value', [KycReviewController::class, 'revealValue'])->name('kyc.evidence-value');

/*
 * Past requests to have an account erased (§5.3), kept as history only.
 * Banij no longer erases or deletes accounts (config/accounts.php), so
 * there is nothing left to approve or reject here.
 */
Route::get('deletions', [DeletionRequestController::class, 'index'])->name('deletions.index');
Route::get('deletions/{deletionRequest}', [DeletionRequestController::class, 'show'])->name('deletions.show');
