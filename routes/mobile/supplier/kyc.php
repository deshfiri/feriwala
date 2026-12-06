<?php

use App\Http\Controllers\Api\Mobile\V1\Supplier\Kyc\KycController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\Kyc\KycDocumentController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\Kyc\KycEvidenceController;
use Illuminate\Support\Facades\Route;

/*
 * The Supplier's own KYC (D25, P13-7). Open in every status, as on the web: a
 * Draft or correction-required supplier is exactly who needs it. The round is
 * always the signed-in supplier's own; no round id appears in any URL.
 */
Route::get('kyc', [KycController::class, 'show'])->name('kyc.show');
Route::post('kyc/documents', [KycController::class, 'storeDocument'])->name('kyc.documents.store');
Route::post('kyc/submit', [KycController::class, 'submit'])->name('kyc.submit');
Route::get('kyc/documents/{document}', [KycDocumentController::class, 'show'])->name('kyc.documents.show');

// A round on a KYC batch (D30): evidence goes into slots, options are chosen within groups.
Route::post('kyc/evidence/file', [KycEvidenceController::class, 'file'])->name('kyc.evidence.file');
Route::post('kyc/evidence/value', [KycEvidenceController::class, 'value'])->name('kyc.evidence.value');
Route::post('kyc/evidence/remove', [KycEvidenceController::class, 'remove'])->name('kyc.evidence.remove');
Route::post('kyc/evidence/choose', [KycEvidenceController::class, 'choose'])->name('kyc.evidence.choose');
Route::post('kyc/evidence/deselect', [KycEvidenceController::class, 'deselect'])->name('kyc.evidence.deselect');
