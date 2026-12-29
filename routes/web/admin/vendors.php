<?php

use App\Http\Controllers\Admin\ContactVerificationController;
use App\Http\Controllers\Admin\FeatureRestrictionController;
use App\Http\Controllers\Admin\ManagedSupplierController;
use App\Http\Controllers\Admin\StaffEnteredDetailController;
use App\Http\Controllers\Admin\SupplierAllocationController;
use App\Http\Controllers\Admin\SupplierCompletionController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\SupplierKycPreviewController;
use App\Http\Controllers\Admin\SupplierKycUpdateRequestController;
use App\Http\Controllers\Admin\SupplierListingController;
use App\Http\Controllers\Admin\SupplierListingLotReviewController;
use App\Http\Controllers\Admin\SupplierOfferController;
use App\Http\Controllers\Admin\SupplierPayableController;
use App\Http\Controllers\Admin\SupplierPurchaseInvoiceController;
use App\Http\Controllers\Admin\SupplierStockController;
use App\Http\Controllers\Admin\SupplierStockOrderController;
use App\Http\Controllers\Admin\SupplierWalletController;
use App\Http\Controllers\Admin\SupplierWithdrawalController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
 * Vendors: their accounts, listings, offers, stock, payables and withdrawals.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * The Supplier account domain (D25, P13-1, P13-7, P13-9, P13-13). A
 * wholly separate queue from the Client/Partner KYC above — see
 * app/Domain/Supplier/Policies for who may reach each action.
 */
// Declared before `{supplier}` so "create" is never read as an id.
Route::get('vendors/create', [ManagedSupplierController::class, 'create'])->name('suppliers.create');
Route::get('vendors/kyc-preview', SupplierKycPreviewController::class)->name('suppliers.kyc-preview');
Route::post('vendors', [ManagedSupplierController::class, 'store'])->name('suppliers.store');
Route::delete('vendor-drafts/{draft}', [ManagedSupplierController::class, 'destroyDraft'])->name('suppliers.drafts.destroy');
Route::put('vendors/{supplier}/details', [ManagedSupplierController::class, 'updateDetails'])->name('suppliers.details.update');
Route::put('vendors/{supplier}/password', [ManagedSupplierController::class, 'setPassword'])->name('suppliers.password.update');
Route::post('vendors/{supplier}/deactivation', [ManagedSupplierController::class, 'deactivate'])->name('suppliers.deactivation.store');
Route::post('vendors/{supplier}/reopening', [ManagedSupplierController::class, 'reopen'])->name('suppliers.reopening.store');
Route::post('vendors/{supplier}/notes', [ManagedSupplierController::class, 'storeNote'])->name('suppliers.notes.store');
Route::post('vendors/{supplier}/setup-link', [ManagedSupplierController::class, 'sendSetupLink'])->name('suppliers.setup-link.store');
Route::delete('vendors/{supplier}/setup-link', [ManagedSupplierController::class, 'revokeSetupLink'])->name('suppliers.setup-link.destroy');
Route::post('vendors/{supplier}/verify-contact', [ManagedSupplierController::class, 'verifyContact'])->name('suppliers.verify-contact');
Route::post('vendors/{supplier}/complete', SupplierCompletionController::class)->name('suppliers.complete');
Route::post('vendors/{supplier}/contact/{channel}/code', [ContactVerificationController::class, 'sendForSupplier'])
    ->whereIn('channel', ['email', 'mobile'])->middleware('throttle:10,1')->name('suppliers.contact.code');
Route::post('vendors/{supplier}/contact/{channel}/reset', [ContactVerificationController::class, 'resetForSupplier'])
    ->whereIn('channel', ['email', 'mobile'])->name('suppliers.contact.reset');
Route::get('vendors/{supplier}/contact/evidence/{event}', [ContactVerificationController::class, 'evidenceForSupplier'])
    ->name('suppliers.contact.evidence');
Route::get('vendors', [SupplierController::class, 'index'])->name('suppliers.index');
Route::get('vendors/{supplier}', [SupplierController::class, 'show'])->name('suppliers.show');
Route::get('vendors/{supplier}/kyc/documents/{document}', [SupplierController::class, 'showDocument'])
    ->name('suppliers.kyc.documents.show');
Route::post('vendors/{supplier}/kyc/correction', [SupplierController::class, 'requestCorrection'])
    ->name('suppliers.kyc.correction.store');
Route::post('vendors/{supplier}/kyc/evidence-review', [SupplierController::class, 'reviewEvidence'])
    ->name('suppliers.kyc.evidence-review');
Route::post('vendors/{supplier}/kyc/section', [SupplierController::class, 'decideSection'])
    ->name('suppliers.kyc.section');
// Asking an active Vendor to verify part of it again, as a Partner is asked (D114).
Route::post('vendors/{supplier}/kyc-update', SupplierKycUpdateRequestController::class)
    ->name('suppliers.kyc-update');
Route::get('vendors/{supplier}/kyc/evidence-value', [SupplierController::class, 'revealValue'])
    ->name('suppliers.kyc.evidence-value');
Route::get('vendors/{supplier}/entered-details/{field}', [StaffEnteredDetailController::class, 'vendor'])
    ->name('suppliers.entered-detail');
Route::post('vendors/{supplier}/approval', [SupplierController::class, 'approve'])->name('suppliers.approval.store');
Route::post('vendors/{supplier}/rejection', [SupplierController::class, 'reject'])->name('suppliers.rejection.store');
Route::post('vendors/{supplier}/suspension', [SupplierController::class, 'suspend'])->name('suppliers.suspension.store');
Route::put('vendors/{supplier}/suspension', [SupplierController::class, 'changeSuspension'])->name('suppliers.suspension.update');
Route::post('vendors/{supplier}/reactivation', [SupplierController::class, 'reactivate'])->name('suppliers.reactivation.store');
// Restricting single features without suspending (D137).
Route::post('vendors/{supplier}/restrictions', [FeatureRestrictionController::class, 'storeForVendor'])->name('suppliers.restrictions.store');
Route::put('vendors/{supplier}/restrictions/{restriction}', [FeatureRestrictionController::class, 'updateForVendor'])->name('suppliers.restrictions.update');
Route::post('vendors/{supplier}/restrictions/remove', [FeatureRestrictionController::class, 'removeForVendor'])->name('suppliers.restrictions.remove');

// The Product Listing Request queue (P13-9, P13-11).
Route::get('vendor-listings', [SupplierListingController::class, 'index'])->name('supplier-listings.index');
Route::get('vendor-listings/{listing}', [SupplierListingController::class, 'show'])->name('supplier-listings.show');
Route::post('vendor-listings/{listing}/correction', [SupplierListingController::class, 'requestCorrection'])
    ->name('supplier-listings.correction.store');
Route::post('vendor-listings/{listing}/decision', [SupplierListingController::class, 'decide'])
    ->name('supplier-listings.decision.store');

// The listing-lot review queue (Supplier Bulk Product Listing batch).
Route::get('vendor-listing-lots', [SupplierListingLotReviewController::class, 'index'])->name('supplier-listing-lots.index');
Route::get('vendor-listing-lots/pictures/{media}', [SupplierListingLotReviewController::class, 'picture'])->name('supplier-listing-lots.picture');
Route::get('vendor-listing-lots/{lot}', [SupplierListingLotReviewController::class, 'show'])->name('supplier-listing-lots.show');
Route::post('vendor-listing-lots/{lot}/decision', [SupplierListingLotReviewController::class, 'decide'])
    ->name('supplier-listing-lots.decision.store');

// Supplier offers, pricing, and catalogue connection (P13-13, D25 pricing rules).
Route::get('vendor-offers', [SupplierOfferController::class, 'index'])->name('supplier-offers.index');
Route::get('vendor-offers/{offer}', [SupplierOfferController::class, 'show'])->name('supplier-offers.show');
Route::post('vendor-offers/{offer}/rates', [SupplierOfferController::class, 'setRates'])->name('supplier-offers.rates.store');
Route::post('vendor-offers/{offer}/availability', [SupplierOfferController::class, 'decideAvailability'])->name('supplier-offers.availability.decide');
Route::post('vendor-offers/{offer}/activation', [SupplierOfferController::class, 'activate'])->name('supplier-offers.activation.store');
Route::post('vendor-offers/{offer}/suspension', [SupplierOfferController::class, 'suspend'])->name('supplier-offers.suspension.store');
Route::post('vendor-offers/{offer}/preferred', [SupplierOfferController::class, 'makePreferred'])->name('supplier-offers.preferred.store');

// Supplier stock/availability review (P13-15).
Route::get('vendor-stock', [SupplierStockController::class, 'index'])->name('supplier-stock.index');
Route::post('vendor-stock/{stockUpdate}/decision', [SupplierStockController::class, 'decide'])
    ->name('supplier-stock.decision.store');
Route::post('vendor-offers/{offer}/stock-adjustment', [SupplierStockController::class, 'adjust'])
    ->name('supplier-offers.stock-adjustment.store');

// Order allocation and Supplier payables (P13-21, P13-22).
Route::get('vendor-allocations', [SupplierAllocationController::class, 'index'])->name('supplier-allocations.index');
Route::get('vendor-allocations/{item}', [SupplierAllocationController::class, 'show'])->name('supplier-allocations.show');
// A purchase invoice for every payment Banij made a vendor for goods (D131 release 4).
Route::get('vendor-purchase-invoices', [SupplierPurchaseInvoiceController::class, 'index'])->name('supplier-purchase-invoices.index');
Route::get('vendor-purchase-invoices/{invoice}', [SupplierPurchaseInvoiceController::class, 'show'])->name('supplier-purchase-invoices.show');
Route::get('vendor-purchase-invoices/{invoice}/pdf', [SupplierPurchaseInvoiceController::class, 'download'])->name('supplier-purchase-invoices.pdf');
Route::get('vendor-purchase-invoices/{invoice}/print', [SupplierPurchaseInvoiceController::class, 'print'])->name('supplier-purchase-invoices.print');

// Stock Banij orders from a vendor for its own warehouse (D131).
Route::get('vendor-stock-orders', [SupplierStockOrderController::class, 'index'])->name('supplier-stock-orders.index');
Route::post('vendor-stock-orders', [SupplierStockOrderController::class, 'store'])->name('supplier-stock-orders.store');
Route::get('vendor-stock-orders/{order}', [SupplierStockOrderController::class, 'show'])->name('supplier-stock-orders.show');
Route::post('vendor-stock-orders/{order}/advance', [SupplierStockOrderController::class, 'advance'])->name('supplier-stock-orders.advance');
Route::post('vendor-stock-orders/{order}/check', [SupplierStockOrderController::class, 'check'])->name('supplier-stock-orders.check');
Route::post('vendor-stock-orders/{order}/pickup', [SupplierStockOrderController::class, 'pickup'])->name('supplier-stock-orders.pickup');
Route::get('vendor-payables', [SupplierPayableController::class, 'index'])->name('supplier-payables.index');
Route::get('vendor-payables/{payable}', [SupplierPayableController::class, 'show'])->name('supplier-payables.show');
Route::post('vendor-payables/{payable}/settle', [SupplierPayableController::class, 'settle'])
    ->middleware(RequirePassword::class)
    ->name('supplier-payables.settle');
Route::post('vendor-payables/{payable}/claim', [SupplierPayableController::class, 'claim'])
    ->middleware(RequirePassword::class)
    ->name('supplier-payables.claim');
Route::post('vendor-payables/{payable}/cancel', [SupplierPayableController::class, 'cancel'])
    ->middleware(RequirePassword::class)
    ->name('supplier-payables.cancel');
Route::post('vendor-payables/bulk-settle', [SupplierPayableController::class, 'bulkSettle'])
    ->middleware(RequirePassword::class)
    ->name('supplier-payables.bulk-settle');

// Supplier wallets, read-only (D25, P13-23).
Route::get('vendor-wallets', [SupplierWalletController::class, 'index'])->name('supplier-wallets.index');
Route::get('vendor-wallets/{wallet}', [SupplierWalletController::class, 'show'])->name('supplier-wallets.show');

// Supplier withdrawals (D25, P13-24).
Route::get('vendor-withdrawals', [SupplierWithdrawalController::class, 'index'])->name('supplier-withdrawals.index');
Route::get('vendor-withdrawals/{withdrawal}', [SupplierWithdrawalController::class, 'show'])->name('supplier-withdrawals.show');
Route::post('vendor-withdrawals/{withdrawal}/approve', [SupplierWithdrawalController::class, 'approve'])->name('supplier-withdrawals.approve');
Route::post('vendor-withdrawals/{withdrawal}/reject', [SupplierWithdrawalController::class, 'reject'])->name('supplier-withdrawals.reject');
Route::post('vendor-withdrawals/{withdrawal}/process', [SupplierWithdrawalController::class, 'process'])->name('supplier-withdrawals.process');
Route::post('vendor-withdrawals/{withdrawal}/paid', [SupplierWithdrawalController::class, 'markPaid'])
    ->middleware(RequirePassword::class)
    ->name('supplier-withdrawals.paid');
Route::post('vendor-withdrawals/{withdrawal}/failed', [SupplierWithdrawalController::class, 'markFailed'])->name('supplier-withdrawals.failed');
