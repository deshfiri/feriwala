<?php

use App\Http\Controllers\BankLookupController;
use App\Http\Controllers\LocationLookupController;
use App\Http\Controllers\Supplier\AccountController;
use App\Http\Controllers\Supplier\AddressController;
use App\Http\Controllers\Supplier\AllocationController;
use App\Http\Controllers\Supplier\Auth\AuthenticatedSupplierSessionController;
use App\Http\Controllers\Supplier\Auth\ConfirmSupplierPasswordController;
use App\Http\Controllers\Supplier\Auth\NewSupplierPasswordController;
use App\Http\Controllers\Supplier\Auth\SupplierEmailVerificationNotificationController;
use App\Http\Controllers\Supplier\Auth\SupplierEmailVerificationPromptController;
use App\Http\Controllers\Supplier\Auth\SupplierMobileVerificationController;
use App\Http\Controllers\Supplier\Auth\SupplierPasskeyController;
use App\Http\Controllers\Supplier\Auth\SupplierPasswordResetLinkController;
use App\Http\Controllers\Supplier\Auth\VerifySupplierEmailController;
use App\Http\Controllers\Supplier\DashboardController;
use App\Http\Controllers\Supplier\FulfilmentController;
use App\Http\Controllers\Supplier\KycController;
use App\Http\Controllers\Supplier\KycDocumentController;
use App\Http\Controllers\Supplier\KycEvidenceController;
use App\Http\Controllers\Supplier\LearningCenterController;
use App\Http\Controllers\Supplier\ListingController;
use App\Http\Controllers\Supplier\ListingLotController;
use App\Http\Controllers\Supplier\ListingLotItemController;
use App\Http\Controllers\Supplier\ListingMediaController;
use App\Http\Controllers\Supplier\ListingMediaDownloadController;
use App\Http\Controllers\Supplier\OfferController;
use App\Http\Controllers\Supplier\PayableController;
use App\Http\Controllers\Supplier\PayoutMethodController;
use App\Http\Controllers\Supplier\PurchaseInvoiceController;
use App\Http\Controllers\Supplier\RestrictedAccountController;
use App\Http\Controllers\Supplier\StockController;
use App\Http\Controllers\Supplier\SupportTicketController as SupplierSupportTicketController;
use App\Http\Controllers\Supplier\WalletController;
use App\Http\Controllers\Supplier\WithdrawalController;
use App\Http\Middleware\RequireSupplierPassword;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController;

/*
 * The Supplier account domain's own routes (D25, P13-1).
 *
 * A wholly separate route tree from `web.php`'s Client/Partner/staff routes,
 * on the `supplier` guard throughout. `guest:supplier` and `auth:supplier`
 * check only the `suppliers` provider — a Client/Partner `web` session
 * satisfies neither, and a Supplier session can never reach a `web.php`
 * route gated by `auth` (default guard), or vice versa (D25 authentication
 * boundary).
 */
Route::prefix('vendor')
    ->name('supplier.')
    ->middleware('noindex')
    ->group(function () {
        /*
         * Supplier accounts are opened by Admin only (`admin.suppliers.create`,
         * {@see \App\Domain\Supplier\Actions\CreateManagedSupplier}). Public
         * self-registration is closed: the address answers 403 to everyone,
         * signed in or not, rather than 404, so a stale link says why.
         */
        Route::match(['get', 'post'], 'register', fn () => abort(403, __('supplier.auth.registration_closed')))
            ->name('register');

        Route::middleware('guest:supplier')->group(function () {
            Route::get('login', [AuthenticatedSupplierSessionController::class, 'create'])
                ->name('login');
            Route::post('login', [AuthenticatedSupplierSessionController::class, 'store'])
                ->name('login.store');

            // The passkey button every sign-in page has (D69). The challenge
            // is the same for everybody; whose passkey answers it is not.
            Route::middleware('throttle:passkeys')->group(function () {
                Route::get('passkeys/login/options', [PasskeyLoginController::class, 'index'])
                    ->name('passkey.login-options');
                Route::post('passkeys/login', [SupplierPasskeyController::class, 'login'])
                    ->name('passkey.login');
            });

            Route::get('forgot-password', [SupplierPasswordResetLinkController::class, 'create'])
                ->name('password.request');
            Route::post('forgot-password', [SupplierPasswordResetLinkController::class, 'store'])
                ->middleware('throttle:10,1,supplier-reset-link')
                ->name('password.email');

            Route::get('reset-password/{token}', [NewSupplierPasswordController::class, 'create'])
                ->name('password.reset');
            Route::post('reset-password', [NewSupplierPasswordController::class, 'store'])
                ->name('password.update');
        });

        // Each limit below names itself: without a name Laravel counts by the
        // person's number alone, and Vendor 7 would share theirs with user 7.
        Route::middleware(['auth:supplier', 'supplier.password-fresh', 'panel.open:supplier', 'supplier.contacts-verified'])->group(function () {
            Route::post('logout', [AuthenticatedSupplierSessionController::class, 'destroy'])
                ->name('logout');

            Route::get('verification/notice', SupplierEmailVerificationPromptController::class)
                ->name('verification.notice');
            Route::get('verification/verify/{id}/{hash}', VerifySupplierEmailController::class)
                ->middleware(['signed', 'throttle:6,1,supplier-verify'])
                ->name('verification.verify');
            Route::post('verification/notification', [SupplierEmailVerificationNotificationController::class, 'store'])
                ->middleware('throttle:6,1,supplier-verification')
                ->name('verification.send');

            Route::get('verification/mobile', [SupplierMobileVerificationController::class, 'show'])
                ->name('verification.mobile');
            Route::post('verification/mobile/code', [SupplierMobileVerificationController::class, 'send'])
                ->middleware('throttle:3,1,supplier-sms-code')
                ->name('verification.mobile.send');
            Route::post('verification/mobile', [SupplierMobileVerificationController::class, 'verify'])
                ->middleware('throttle:10,1,supplier-sms-verify')
                ->name('verification.mobile.verify');

            // The address people type; a guest signs in first.
            Route::get('/', fn () => redirect()->route('supplier.dashboard'))->name('home');
            Route::get('dashboard', DashboardController::class)->name('dashboard');
            // All a suspended or closed vendor sees (D147, D148); `panel.open` leads here.
            Route::get('account-status', RestrictedAccountController::class)->name('restricted');

            // The Supplier's own notifications, profile and password.
            Route::get('notifications', [AccountController::class, 'notifications'])->name('notifications.index');
            Route::post('notifications/read', [AccountController::class, 'markNotificationsRead'])->name('notifications.read');
            Route::post('notifications/{notification}/read', [AccountController::class, 'markNotificationRead'])->name('notifications.read-one');

            /*
             * Support tickets with Banij (D137): the partner's tickets, queue
             * and conversation, for any vendor that can sign in. Approved or
             * not: a vendor still applying is exactly who needs help.
             */
            Route::prefix('support')->name('support.')->group(function () {
                Route::get('/', [SupplierSupportTicketController::class, 'index'])->name('index');
                Route::get('create', [SupplierSupportTicketController::class, 'create'])->name('create');
                Route::post('/', [SupplierSupportTicketController::class, 'store'])->middleware(['throttle:10,1,supplier-support-open', 'direct-uploads:25,5,attachments'])->name('store');
                Route::get('{ticket}', [SupplierSupportTicketController::class, 'show'])->name('show');
                Route::post('{ticket}/replies', [SupplierSupportTicketController::class, 'reply'])->middleware(['throttle:20,1,supplier-support-reply', 'direct-uploads:25,5,attachments'])->name('replies.store');
                Route::post('{ticket}/close', [SupplierSupportTicketController::class, 'close'])->name('close');
                Route::post('{ticket}/reopen', [SupplierSupportTicketController::class, 'reopen'])->name('reopen');
                Route::post('{ticket}/rating', [SupplierSupportTicketController::class, 'rate'])->name('rating.store');
                Route::get('{ticket}/attachments/{attachment}', [SupplierSupportTicketController::class, 'attachment'])->name('attachments.show');
            });
            Route::get('profile', [AccountController::class, 'profile'])->name('profile.edit');
            Route::patch('profile', [AccountController::class, 'updateProfile'])->name('profile.update');
            // A Supplier cannot delete or erase itself, nor ask to: only staff
            // deactivate a Supplier (config/accounts.php).
            Route::middleware(RequireSupplierPassword::class)->group(function () {
                Route::get('security', [AccountController::class, 'security'])->name('security.edit');

                Route::get('security/passkeys/options', [SupplierPasskeyController::class, 'registrationOptions'])
                    ->middleware('throttle:passkeys')
                    ->name('passkey.registration-options');
                Route::post('security/passkeys', [SupplierPasskeyController::class, 'store'])
                    ->middleware('throttle:passkeys')
                    ->name('passkey.store');
                Route::delete('security/passkeys/{id}', [SupplierPasskeyController::class, 'destroy'])
                    ->whereNumber('id')
                    ->name('passkey.destroy');
            });
            // Asks for the current password itself.
            Route::put('security/password', [AccountController::class, 'updatePassword'])
                ->middleware('throttle:6,1,supplier-password')
                ->name('security.password.update');

            Route::get('confirm-password', [ConfirmSupplierPasswordController::class, 'show'])->name('password.confirm');
            Route::post('confirm-password', [ConfirmSupplierPasswordController::class, 'store'])
                ->middleware('throttle:6,1,supplier-confirm-password')
                ->name('password.confirm.store');
            Route::middleware('throttle:passkeys')->group(function () {
                Route::get('passkeys/confirm/options', [SupplierPasskeyController::class, 'confirmOptions'])
                    ->name('passkey.confirm-options');
                Route::post('passkeys/confirm', [SupplierPasskeyController::class, 'confirm'])
                    ->name('passkey.confirm');
            });

            /*
             * KYC (D25, P13-7). Reachable regardless of operational status —
             * a Draft or CorrectionRequired Supplier is exactly who needs
             * this screen, and `supplier.operational` would refuse them.
             */
            Route::get('kyc', [KycController::class, 'create'])->name('kyc.create');
            Route::post('kyc/documents', [KycController::class, 'storeDocument'])->name('kyc.documents.store');
            Route::post('kyc/submit', [KycController::class, 'submit'])->name('kyc.submit');
            // Their own uploaded file, to check a draft before sending it.
            Route::get('kyc/documents/{document}', [KycDocumentController::class, 'show'])->name('kyc.documents.show');

            // A round on a KYC batch (D30): evidence goes into slots, and options
            // are chosen within groups.
            Route::post('kyc/evidence/file', [KycEvidenceController::class, 'file'])->name('kyc.evidence.file');
            Route::post('kyc/evidence/value', [KycEvidenceController::class, 'value'])->name('kyc.evidence.value');
            Route::post('kyc/evidence/remove', [KycEvidenceController::class, 'remove'])->name('kyc.evidence.remove');
            Route::post('kyc/evidence/choose', [KycEvidenceController::class, 'choose'])->name('kyc.evidence.choose');
            Route::post('kyc/evidence/deselect', [KycEvidenceController::class, 'deselect'])->name('kyc.evidence.deselect');

            /*
             * Product Listing Requests (D25, P13-9). Only Approved Suppliers
             * may reach these — `supplier.operational` is the server-side
             * guard, not the navigation.
             */
            Route::middleware('supplier.operational')->group(function () {
                /*
                 * The Learning Center (D112): the videos meant for vendors, or for everyone.
                 */
                Route::get('learning', [LearningCenterController::class, 'index'])->name('learning.index');
                Route::get('learning/more', [LearningCenterController::class, 'more'])->name('learning.more');
                Route::get('learning/{video}', [LearningCenterController::class, 'show'])->name('learning.show');
                Route::get('learning/{video}/stream', [LearningCenterController::class, 'stream'])
                    ->middleware('throttle:300,1,learning-stream')
                    ->name('learning.stream');
                Route::post('learning/{video}/progress', [LearningCenterController::class, 'progress'])
                    ->middleware('throttle:120,1')
                    ->name('learning.progress');

                Route::get('listings', [ListingController::class, 'index'])->name('listings.index');
                Route::get('listings/create', [ListingController::class, 'create'])->middleware('restricted:product_submission,supplier/listings/form')->name('listings.create');
                Route::post('listings', [ListingController::class, 'store'])->middleware('restricted:product_submission')->name('listings.store');
                Route::get('listings/{listing}', [ListingController::class, 'show'])->name('listings.show');
                Route::get('listings/{listing}/edit', [ListingController::class, 'edit'])->middleware('restricted:product_modification,supplier/listings/form')->name('listings.edit');
                Route::patch('listings/{listing}', [ListingController::class, 'update'])->middleware('restricted:product_modification')->name('listings.update');
                Route::post('listings/{listing}/submission', [ListingController::class, 'submit'])->middleware('restricted:product_submission')->name('listings.submission.store');
                Route::post('listings/{listing}/archive', [ListingController::class, 'archive'])->middleware('restricted:product_modification')->name('listings.archive');

                Route::post('listings/{listing}/media', [ListingMediaController::class, 'store'])->middleware('direct-uploads:5,1,file')->middleware('restricted:product_modification')->name('listings.media.store');
                Route::patch('listings/{listing}/media/{media}', [ListingMediaController::class, 'update'])->middleware('restricted:product_modification')->name('listings.media.update');
                Route::post('listings/{listing}/media/reorder', [ListingMediaController::class, 'reorder'])->middleware('restricted:product_modification')->name('listings.media.reorder');
                Route::delete('listings/{listing}/media/{media}', [ListingMediaController::class, 'destroy'])->middleware('restricted:product_modification')->name('listings.media.destroy');
                Route::get('listings/media/{media}/download', [ListingMediaDownloadController::class, 'show'])->name('listings.media.download');

                /*
                 * Listing lots -- a draft-then-submit-once batch of several
                 * product entries (Supplier Bulk Product Listing batch).
                 * Images stay on the routes above: a lot's product entry is
                 * an ordinary listing row, so `listings/{listing}/media/...`
                 * already covers it without a parallel route tree.
                 */
                Route::get('listing-lots', [ListingLotController::class, 'index'])->name('listing-lots.index');
                Route::get('listing-lots/create', [ListingLotController::class, 'create'])->middleware('restricted:product_submission,supplier/listing-lots/create')->name('listing-lots.create');
                Route::post('listing-lots', [ListingLotController::class, 'store'])->middleware('restricted:product_submission')->name('listing-lots.store');
                Route::get('listing-lots/{lot}', [ListingLotController::class, 'show'])->name('listing-lots.show');
                Route::post('listing-lots/{lot}/submission', [ListingLotController::class, 'submit'])->middleware('restricted:product_submission')->name('listing-lots.submission.store');
                Route::post('listing-lots/{lot}/archive', [ListingLotController::class, 'archive'])->middleware('restricted:product_modification')->name('listing-lots.archive');

                Route::post('listing-lots/{lot}/items', [ListingLotItemController::class, 'store'])->middleware('restricted:product_submission')->name('listing-lots.items.store');
                Route::patch('listing-lots/{lot}/items/{item}', [ListingLotItemController::class, 'update'])->middleware('restricted:product_modification')->name('listing-lots.items.update');
                Route::post('listing-lots/{lot}/items/{item}/archive', [ListingLotItemController::class, 'destroy'])->middleware('restricted:product_modification')->name('listing-lots.items.archive');

                // Approved Products and their offers (D25, P13-13).
                Route::get('offers', [OfferController::class, 'index'])->name('offers.index');
                Route::get('offers/{offer}', [OfferController::class, 'show'])->name('offers.show');
                // The vendor's own price and availability, in force at once (D131).
                Route::post('offers/{offer}/rate', [OfferController::class, 'rate'])->middleware('restricted:price_modification')->name('offers.rate');
                Route::post('offers/{offer}/availability', [OfferController::class, 'availability'])->middleware('restricted:stock_management')->name('offers.availability');

                // Availability foundation (D25, P13-15).
                Route::get('stock', [StockController::class, 'index'])->name('stock.index');
                Route::post('offers/{offer}/stock-updates', [StockController::class, 'store'])->middleware('restricted:stock_management')->name('stock.updates.store');

                // Order allocation and Supplier payables (D25, P13-21, P13-22).
                Route::get('allocations', [AllocationController::class, 'index'])->name('allocations.index');
                Route::get('allocations/{item}', [AllocationController::class, 'show'])->name('allocations.show');
                Route::get('payables', [PayableController::class, 'index'])->name('payables.index');
                Route::get('payables/{payable}', [PayableController::class, 'show'])->name('payables.show');

                // A purchase invoice for every payment Banij made for goods (D131 release 4).
                Route::get('purchase-invoices', [PurchaseInvoiceController::class, 'index'])->name('purchase-invoices.index');
                Route::get('purchase-invoices/{invoice}', [PurchaseInvoiceController::class, 'show'])->name('purchase-invoices.show');
                Route::get('purchase-invoices/{invoice}/pdf', [PurchaseInvoiceController::class, 'download'])->name('purchase-invoices.pdf');
                Route::get('purchase-invoices/{invoice}/print', [PurchaseInvoiceController::class, 'print'])->name('purchase-invoices.print');

                /*
                 * Self-service fulfilment commitments (Advanced Order
                 * Management batch, Commit 2) -- confirm, decline, start
                 * preparing, mark ready, own history. Staff-managed
                 * elsewhere is not built here.
                 */
                Route::get('fulfilment', [FulfilmentController::class, 'index'])->name('fulfilment.index');
                Route::get('fulfilment/{commitment}', [FulfilmentController::class, 'show'])->name('fulfilment.show');
                Route::post('fulfilment/{commitment}/advance', [FulfilmentController::class, 'advance'])->name('fulfilment.advance');

                // Wallet, payout methods and withdrawals (D25, P13-23, P13-24).
                Route::get('wallet', [WalletController::class, 'show'])->name('wallet.show');
                // The balance alone, for "Check balance" in the header.
                Route::get('wallet/quick-view', [WalletController::class, 'quickView'])->name('wallet.quick-view');
                Route::get('wallet/transactions', [WalletController::class, 'transactions'])->name('wallet.transactions');

                Route::get('payout-methods', [PayoutMethodController::class, 'index'])->name('payout-methods.index');
                Route::post('payout-methods', [PayoutMethodController::class, 'store'])->name('payout-methods.store');
                Route::put('payout-methods/{method}', [PayoutMethodController::class, 'update'])->name('payout-methods.update');
                Route::post('payout-methods/{method}/default', [PayoutMethodController::class, 'setDefault'])->name('payout-methods.default');
                Route::post('payout-methods/{method}/archive', [PayoutMethodController::class, 'archive'])->name('payout-methods.archive');

                // The bank directory's cached Bank -> Branch lookup, behind
                // the bank payout-method form (Shared Payout Methods batch).
                Route::get('banks', [BankLookupController::class, 'banks'])->name('banks.index');
                Route::get('banks/{bankCode}/branches', [BankLookupController::class, 'branches'])->name('banks.branches');

                // Registered, pickup and return addresses (Location Directory
                // + Shared Address module).
                Route::get('addresses', [AddressController::class, 'index'])->name('addresses.index');
                Route::post('addresses', [AddressController::class, 'store'])->name('addresses.store');
                Route::put('addresses/{address}', [AddressController::class, 'update'])->name('addresses.update');
                Route::post('addresses/{address}/default', [AddressController::class, 'setDefault'])->name('addresses.default');
                Route::post('addresses/{address}/archive', [AddressController::class, 'archive'])->name('addresses.archive');

                // The Bangladesh location directory's cached child lookups —
                // reference data, so no owner scoping applies.
                Route::get('locations/districts', [LocationLookupController::class, 'districts'])->name('locations.districts');
                Route::get('locations/areas', [LocationLookupController::class, 'areas'])->name('locations.areas');
                Route::get('locations/divisions', [LocationLookupController::class, 'divisions'])->name('locations.divisions');
                Route::get('locations/{type}/{sourceId}/children', [LocationLookupController::class, 'children'])->name('locations.children');

                Route::get('withdrawals', [WithdrawalController::class, 'index'])->name('withdrawals.index');
                Route::get('withdrawals/create', [WithdrawalController::class, 'create'])->middleware('restricted:withdrawal_requests,supplier/withdrawals/create')->name('withdrawals.create');
                Route::post('withdrawals', [WithdrawalController::class, 'store'])->middleware('restricted:withdrawal_requests')->name('withdrawals.store');
                Route::get('withdrawals/{withdrawal}', [WithdrawalController::class, 'show'])->name('withdrawals.show');
            });
        });
    });
