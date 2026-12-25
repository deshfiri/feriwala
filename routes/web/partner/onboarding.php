<?php

use App\Http\Controllers\Erp\CheckoutController;
use App\Http\Controllers\Erp\KycController;
use App\Http\Controllers\Erp\KycDocumentController;
use App\Http\Controllers\Erp\KycEvidenceController;
use App\Http\Controllers\Erp\MobileVerificationController;
use App\Http\Controllers\Erp\OnboardingApplicationController;
use App\Http\Controllers\Erp\OnboardingController;
use App\Http\Controllers\Erp\PackageSelectionController;
use App\Http\Controllers\Erp\PaymentReturnController;
use Illuminate\Support\Facades\Route;

/*
 * Onboarding, KYC, package choice and the activation checkout.
 * Loaded by routes/web.php, inside the partner group.
 */

Route::get('onboarding', [OnboardingController::class, 'status'])
    ->name('onboarding.status');

// The application, steps 5 to 7 (D39): personal details, business
// setup, and the review the partner submits for verification. Each
// step saves as it is completed; the owner may go back until submitting.
// No personal details step (D121): an old link goes on to the next step.
Route::get('onboarding/details', [OnboardingApplicationController::class, 'details'])
    ->name('onboarding.details.edit');
// The owner's own mobile, changed with a code to the new number (D113).
Route::post('onboarding/details/mobile/code', [OnboardingApplicationController::class, 'sendOwnerMobileCode'])
    ->middleware('throttle:6,1')
    ->name('onboarding.details.mobile.code');
Route::put('onboarding/details/mobile', [OnboardingApplicationController::class, 'confirmOwnerMobile'])
    ->middleware('throttle:10,1')
    ->name('onboarding.details.mobile.update');
Route::get('onboarding/business', [OnboardingApplicationController::class, 'business'])
    ->name('onboarding.business.edit');
Route::put('onboarding/business', [OnboardingApplicationController::class, 'updateBusiness'])
    ->name('onboarding.business.update');
// What Banij can say about a preferred domain — never "available" (D39).
Route::get('onboarding/business/domain-check', [OnboardingApplicationController::class, 'checkDomain'])
    ->middleware('throttle:30,1')
    ->name('onboarding.business.domain-check');
// A mobile or email of the business's own is proved before it counts (D113).
Route::post('onboarding/business/mobile/code', [OnboardingApplicationController::class, 'sendBusinessMobileCode'])
    ->middleware('throttle:6,1')
    ->name('onboarding.business.mobile.code');
Route::post('onboarding/business/mobile', [OnboardingApplicationController::class, 'confirmBusinessMobile'])
    ->middleware('throttle:10,1')
    ->name('onboarding.business.mobile.confirm');
Route::post('onboarding/business/email/link', [OnboardingApplicationController::class, 'sendBusinessEmailLink'])
    ->middleware('throttle:6,1')
    ->name('onboarding.business.email.link');
Route::get('onboarding/business/contact', [OnboardingApplicationController::class, 'businessContactState'])
    ->middleware('throttle:60,1')
    ->name('onboarding.business.contact');
Route::get('onboarding/review', [OnboardingApplicationController::class, 'review'])
    ->name('onboarding.review.show');
Route::post('onboarding/review', [OnboardingApplicationController::class, 'submit'])
    ->middleware('throttle:10,1')
    ->name('onboarding.review.submit');

/*
 * Confirming the registered mobile number (§5.1, P1-9). Opening the
 * page sends nothing; a code goes out only when it is asked for.
 * Outside `verified`, because the mobile can be confirmed first.
 */
Route::get('verification/mobile', [MobileVerificationController::class, 'show'])
    ->name('verification.mobile');
Route::post('verification/mobile/code', [MobileVerificationController::class, 'send'])
    ->middleware('throttle:3,1,sms-code')
    ->name('verification.mobile.send');
Route::post('verification/mobile', [MobileVerificationController::class, 'verify'])
    ->middleware('throttle:10,1,sms-verify')
    ->name('verification.mobile.verify');

// KYC (§7). Documents save one at a time so a rejected upload never
// costs the applicant the ones that were fine. Shut until the package is
// paid for, or Banij waived it (D109); the history and the documents
// already sent stay readable.
Route::middleware('onboarding.step:kyc')->group(function () {
    Route::get('kyc', [KycController::class, 'create'])->name('kyc.create');
    Route::post('kyc/documents', [KycController::class, 'storeDocument'])->name('kyc.documents.store');

    // A round on a KYC batch (D30): evidence goes into slots, and options are
    // chosen within groups. Saved one item at a time, like the rest of the form.
    Route::post('kyc/evidence/file', [KycEvidenceController::class, 'file'])->name('kyc.evidence.file');
    Route::post('kyc/evidence/value', [KycEvidenceController::class, 'value'])->name('kyc.evidence.value');
    Route::post('kyc/evidence/remove', [KycEvidenceController::class, 'remove'])->name('kyc.evidence.remove');
    Route::post('kyc/evidence/choose', [KycEvidenceController::class, 'choose'])->name('kyc.evidence.choose');
    Route::post('kyc/evidence/deselect', [KycEvidenceController::class, 'deselect'])->name('kyc.evidence.deselect');
    Route::post('kyc/submit', [KycController::class, 'submit'])->name('kyc.submit');
    // The country that issued the identity document (D39).
    Route::put('kyc/issuing-country', [KycController::class, 'issuingCountry'])->name('kyc.issuing-country');
});

// The applicant's own history (§7.3). Self-scoped from their
// membership; there is no account identifier in the URL to change.
Route::get('kyc/history', [KycController::class, 'history'])->name('kyc.history');

// Package selection and the combined activation checkout (§8.2, §9).
// The package is shut once it is paid for or Banij assigned it, and the
// checkout once nothing is left to pay (D109).
Route::middleware('onboarding.step:package')->group(function () {
    Route::get('packages', [PackageSelectionController::class, 'index'])->name('packages.index');
    Route::post('packages/{package}/select', [PackageSelectionController::class, 'select'])->name('packages.select');
});

Route::middleware('onboarding.step:payment')->group(function () {
    Route::get('checkout', [CheckoutController::class, 'show'])->name('checkout.show');
    Route::post('checkout', [CheckoutController::class, 'pay'])->name('checkout.pay');

    // Holding a coupon code against this checkout (§9). Nothing is spent
    // here — the code is revalidated on every render and again at payment.
    Route::post('checkout/coupon', [CheckoutController::class, 'applyCoupon'])
        ->middleware('throttle:coupon-codes')
        ->name('checkout.coupon');
});

/*
 * Where a gateway sends the person back to (§26.4).
 *
 * Three endpoints, because a gateway is told three URLs and uses them
 * to say which of the three happened. One shared URL would throw that
 * away and leave us reading a status field out of the browser.
 *
 * None of them settles anything on its own: the IPN is the reliable
 * half, and these exist for the person watching the screen. GET only,
 * inside the session: a gateway that posts the person back reaches the
 * stateless receiver at the same address first (see the end of this file).
 */
Route::get('checkout/return', [PaymentReturnController::class, 'success'])
    ->name('checkout.return');
Route::get('checkout/cancelled', [PaymentReturnController::class, 'cancelled'])
    ->name('checkout.cancelled');
Route::get('checkout/failed', [PaymentReturnController::class, 'failed'])
    ->name('checkout.failed');

/*
 * The only route that serves a KYC document (§7.5). Authorisation and
 * access recording both happen in the controller; there is no other way
 * to reach these files.
 */
Route::get('kyc/documents/{document}', [KycDocumentController::class, 'show'])
    ->name('kyc.documents.show');
Route::get('kyc/documents/{document}/download', [KycDocumentController::class, 'download'])
    ->name('kyc.documents.download');
