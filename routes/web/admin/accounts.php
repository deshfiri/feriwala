<?php

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AccountProfileController;
use App\Http\Controllers\Admin\ApplicationEditController;
use App\Http\Controllers\Admin\BillingController;
use App\Http\Controllers\Admin\ContactVerificationController;
use App\Http\Controllers\Admin\DashboardAccessController;
use App\Http\Controllers\Admin\FeatureRestrictionController;
use App\Http\Controllers\Admin\KycManageController;
use App\Http\Controllers\Admin\KycReverificationCancellationController;
use App\Http\Controllers\Admin\KycUpdateRequestController;
use App\Http\Controllers\Admin\KycUploadOnBehalfController;
use App\Http\Controllers\Admin\ManagedAccountController;
use App\Http\Controllers\Admin\StaffEnteredDetailController;
use App\Http\Controllers\Admin\SupplierController;
use Illuminate\Support\Facades\Route;

/*
 * Business accounts and the people who sign in to them.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * One trading business, in full (P1-79).
 *
 * Separate from the activation queue, which only ever holds accounts
 * awaiting activation — a trading account is not in it, so this is the
 * only screen from which its KYC can be asked for again.
 */
/*
 * The operations list of every Client/Partner business.
 *
 * Declared before the `{account}` route so "accounts" is never read
 * as a public id. "Partner" is not a second account type — it is a
 * trading business account using wholesale, Partner Selling or both, so
 * this lists `business_accounts` and nothing else. Suppliers have
 * their own module.
 */
Route::get('accounts', [AccountController::class, 'index'])
    ->name('accounts.index');
Route::get('accounts/create', [ManagedAccountController::class, 'create'])
    ->name('accounts.create');
Route::post('accounts', [ManagedAccountController::class, 'store'])
    ->name('accounts.store');
Route::post('accounts/{account}/setup-link', [ManagedAccountController::class, 'sendSetupLink'])
    ->name('accounts.setup-link.store');
Route::delete('accounts/{account}/setup-link', [ManagedAccountController::class, 'revokeSetupLink'])
    ->name('accounts.setup-link.destroy');
Route::put('accounts/{account}/password', [ManagedAccountController::class, 'setPassword'])
    ->name('accounts.password.update');
Route::put('accounts/{account}/details', [ManagedAccountController::class, 'updateDetails'])
    ->name('accounts.details.update');
// The account page's one "Edit details" sidebar (D128): every part in one save.
Route::put('accounts/{account}/profile', [AccountProfileController::class, 'update'])
    ->name('accounts.details.profile');
// A number staff typed in by hand, revealed and recorded like a KYC one (D134).
Route::get('accounts/{account}/entered-details/{field}', [StaffEnteredDetailController::class, 'partner'])
    ->name('accounts.entered-detail');
// Banij correcting a partner's application on their behalf (D117): the same
// records the partner's own forms write, audited with a reason.
Route::put('accounts/{account}/application/personal', [ApplicationEditController::class, 'personal'])
    ->name('accounts.application.personal');
Route::put('accounts/{account}/application/business', [ApplicationEditController::class, 'business'])
    ->name('accounts.application.business');
Route::put('accounts/{account}/application/domain', [ApplicationEditController::class, 'domain'])
    ->name('accounts.application.domain');
Route::post('accounts/{account}/verify-contact', [ManagedAccountController::class, 'verifyContact'])
    ->name('accounts.verify-contact');
Route::post('accounts/{account}/contact/{channel}/code', [ContactVerificationController::class, 'sendForAccount'])
    ->whereIn('channel', ['email', 'mobile'])->middleware('throttle:10,1')->name('accounts.contact.code');
Route::post('accounts/{account}/contact/{channel}/reset', [ContactVerificationController::class, 'resetForAccount'])
    ->whereIn('channel', ['email', 'mobile'])->name('accounts.contact.reset');
Route::get('accounts/{account}/contact/evidence/{event}', [ContactVerificationController::class, 'evidenceForAccount'])
    ->name('accounts.contact.evidence');
Route::post('accounts/{account}/account-type', [ManagedAccountController::class, 'changeAccountType'])
    ->name('accounts.account-type.update');

Route::get('accounts/{account}', [AccountController::class, 'show'])
    ->name('accounts.show');
Route::post('accounts/{account}/complete-manually', [AccountController::class, 'completeManually'])
    ->name('accounts.complete-manually');

// Staff putting KYC documents on a round on the applicant's behalf.
// A partner's or vendor's KYC managed on the same screen they fill in (KycManageController).
Route::get('accounts/{account}/kyc', [KycManageController::class, 'partner'])->name('accounts.kyc.manage');
Route::post('accounts/{account}/kyc/documents', [KycManageController::class, 'partnerDocument'])->name('accounts.kyc.documents.store');
Route::post('accounts/{account}/kyc/evidence/{action}', [KycManageController::class, 'partnerEvidence'])
    ->whereIn('action', ['file', 'value', 'remove', 'choose', 'deselect'])->name('accounts.kyc.evidence');
Route::post('accounts/{account}/kyc/submit', [KycManageController::class, 'partnerSubmit'])->name('accounts.kyc.submit');
Route::put('accounts/{account}/kyc/issuing-country', [KycManageController::class, 'partnerIssuingCountry'])->name('accounts.kyc.issuing-country');
Route::get('vendors/{supplier}/kyc', [KycManageController::class, 'supplier'])->name('suppliers.kyc.manage');
Route::get('vendors/{supplier}/kyc/review', [SupplierController::class, 'kycReview'])->name('suppliers.kyc.review');
Route::post('vendors/{supplier}/kyc/manage/documents', [KycManageController::class, 'supplierDocument'])->name('suppliers.kyc.manage.documents');
Route::post('vendors/{supplier}/kyc/manage/evidence/{action}', [KycManageController::class, 'supplierEvidence'])
    ->whereIn('action', ['file', 'value', 'remove', 'choose', 'deselect'])->name('suppliers.kyc.manage.evidence');
Route::post('vendors/{supplier}/kyc/manage/submit', [KycManageController::class, 'supplierSubmit'])->name('suppliers.kyc.manage.submit');
Route::get('accounts/{account}/kyc-upload/targets', [KycUploadOnBehalfController::class, 'partnerTargets'])
    ->name('accounts.kyc-upload.targets');
Route::post('accounts/{account}/kyc-upload', [KycUploadOnBehalfController::class, 'partnerStore'])
    ->name('accounts.kyc-upload.store');
Route::get('vendors/{supplier}/kyc-upload/targets', [KycUploadOnBehalfController::class, 'supplierTargets'])
    ->name('suppliers.kyc-upload.targets');
Route::post('vendors/{supplier}/kyc-upload', [KycUploadOnBehalfController::class, 'supplierStore'])
    ->name('suppliers.kyc-upload.store');

/*
 * Opening a business's or a Supplier's own dashboard as its holder.
 * Signed, expiring and bound to the administrator it was made for; the
 * way back, `impersonation.stop`, sits outside this group on purpose.
 */
Route::get('accounts/{account}/open-dashboard', [DashboardAccessController::class, 'partner'])
    ->middleware('signed')
    ->name('accounts.open-dashboard');
Route::get('vendors/{supplier}/open-dashboard', [DashboardAccessController::class, 'supplier'])
    ->middleware('signed')
    ->name('suppliers.open-dashboard');

/*
 * Asking a trading business for fresh KYC (§7.2).
 *
 * Keyed on the account, not a submission: there is no round to name
 * until this creates one, and the business being asked is the subject.
 */
Route::post('accounts/{account}/kyc-update', KycUpdateRequestController::class)
    ->name('kyc.request-update');

/*
 * Withdrawing one that nobody answered (§7.2).
 *
 * Keyed on the round, unlike the request above: here there *is* one to
 * name, and naming the account instead would leave the endpoint
 * guessing which round was meant the moment an account had two.
 */
Route::post('kyc/{submission}/withdraw', KycReverificationCancellationController::class)
    ->name('kyc.withdraw');

/*
 * Stopping and restarting a trading business (§5.3).
 *
 * The activation queue's own suspend endpoint is scoped to accounts
 * awaiting activation, which a trading account never is — so before
 * these, an activated business could not be suspended from anywhere,
 * and a suspended one could not be restored at all.
 */
Route::post('accounts/{account}/suspend', [AccountController::class, 'suspend'])
    ->name('accounts.suspend');
// Another end for a suspension in force (D149).
Route::put('accounts/{account}/suspension', [AccountController::class, 'changeSuspension'])
    ->name('accounts.suspension.update');
Route::post('accounts/{account}/reactivate', [AccountController::class, 'reactivate'])
    ->name('accounts.reactivate');

// Closing a partner's account, and opening a closed one again (D148). Nothing is deleted.
Route::post('accounts/{account}/close', [AccountController::class, 'close'])
    ->name('accounts.close');
Route::post('accounts/{account}/reopen', [AccountController::class, 'reopen'])
    ->name('accounts.reopen');

/*
 * Restricting single features without suspending (D137): several at once,
 * a new end for one, or ending several. Each needs a reason.
 */
Route::post('accounts/{account}/restrictions', [FeatureRestrictionController::class, 'storeForPartner'])
    ->name('accounts.restrictions.store');
Route::put('accounts/{account}/restrictions/{restriction}', [FeatureRestrictionController::class, 'updateForPartner'])
    ->name('accounts.restrictions.update');
Route::post('accounts/{account}/restrictions/remove', [FeatureRestrictionController::class, 'removeForPartner'])
    ->name('accounts.restrictions.remove');

/*
 * Locking and unlocking a login (§6, P1-17).
 *
 * Keyed on the **person**, not on the account they belong to: locking an
 * owner takes their access away and leaves the business exactly where it
 * was (D23). Reached from the account dossier only because that is where
 * an administrator is standing when the question comes up.
 */
/*
 * What Banij charges (§9, P1-43).
 *
 * Fee rules and tax rules on one screen: one decision with two
 * shapes, both of which change the amount on somebody's invoice.
 * Behind `payment.manage_settings` — the person who reconciles the money
 * is the person who should be able to price it.
 */
Route::get('billing', [BillingController::class, 'index'])->name('billing.index');
Route::post('billing/fee-rules', [BillingController::class, 'storeFeeRule'])
    ->name('billing.fee-rules.store');
Route::delete('billing/fee-rules/{rule}', [BillingController::class, 'closeFeeRule'])
    ->name('billing.fee-rules.close');
