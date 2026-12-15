<?php

use App\Domain\Website\WebsiteSections;
use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AccountVerificationSettingsController;
use App\Http\Controllers\Admin\AccountWithdrawalController;
use App\Http\Controllers\Admin\ActivationReviewController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AuditRetentionSettingsController;
use App\Http\Controllers\Admin\AvailabilityController;
use App\Http\Controllers\Admin\BillingController;
use App\Http\Controllers\Admin\BrandController;
use App\Http\Controllers\Admin\BrandingController;
use App\Http\Controllers\Admin\CaseController as AdminCaseController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\CompanyProfileController;
use App\Http\Controllers\Admin\ContactVerificationController;
use App\Http\Controllers\Admin\ContentLibraryController;
use App\Http\Controllers\Admin\CourierBookingController;
use App\Http\Controllers\Admin\CourierReturnController;
use App\Http\Controllers\Admin\CourierSettingsController;
use App\Http\Controllers\Admin\CustomerHistoryController as AdminCustomerHistoryController;
use App\Http\Controllers\Admin\DamageCaseActionController;
use App\Http\Controllers\Admin\DashboardAccessController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\DeletionRequestController;
use App\Http\Controllers\Admin\DeliveryAttemptLimitController;
use App\Http\Controllers\Admin\DeliveryChargeController;
use App\Http\Controllers\Admin\DeliverySettingsController;
use App\Http\Controllers\Admin\DeliveryZoneController;
use App\Http\Controllers\Admin\DepositRuleController;
use App\Http\Controllers\Admin\ErrorReportController;
use App\Http\Controllers\Admin\FraudProtectionController;
use App\Http\Controllers\Admin\IdentityAccessController;
use App\Http\Controllers\Admin\KycBatchController;
use App\Http\Controllers\Admin\KycBatchTemplateController;
use App\Http\Controllers\Admin\KycDocumentTypeController;
use App\Http\Controllers\Admin\KycManageController;
use App\Http\Controllers\Admin\KycReverificationCancellationController;
use App\Http\Controllers\Admin\KycReviewController;
use App\Http\Controllers\Admin\KycUpdateRequestController;
use App\Http\Controllers\Admin\KycUploadOnBehalfController;
use App\Http\Controllers\Admin\LearningAnalyticsController;
use App\Http\Controllers\Admin\LearningCategoryController;
use App\Http\Controllers\Admin\LearningVideoController;
use App\Http\Controllers\Admin\ManagedAccountController;
use App\Http\Controllers\Admin\ManagedSupplierController;
use App\Http\Controllers\Admin\OrderBulkController;
use App\Http\Controllers\Admin\OrderCaseRequestController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\OrderDeliveryOutcomeController;
use App\Http\Controllers\Admin\OrderHoldController;
use App\Http\Controllers\Admin\OrderLookupController;
use App\Http\Controllers\Admin\OrderNoteController;
use App\Http\Controllers\Admin\OrderReturnController;
use App\Http\Controllers\Admin\OrderRevisionController;
use App\Http\Controllers\Admin\OrderUndeliveredController;
use App\Http\Controllers\Admin\PackageAssignmentController;
use App\Http\Controllers\Admin\PackageController;
use App\Http\Controllers\Admin\PartnerAnnouncementController;
use App\Http\Controllers\Admin\PartnerStockController;
use App\Http\Controllers\Admin\PartnerStockTransferController;
use App\Http\Controllers\Admin\PaymentGatewayController;
use App\Http\Controllers\Admin\PaymentGatewayFeeController;
use App\Http\Controllers\Admin\PaymentLogController;
use App\Http\Controllers\Admin\PaymentManualSettlementController;
use App\Http\Controllers\Admin\PaymentRefundController;
use App\Http\Controllers\Admin\PermissionsController;
use App\Http\Controllers\Admin\PlatformStaffController;
use App\Http\Controllers\Admin\ProductAttributeController;
use App\Http\Controllers\Admin\ProductBrowseController;
use App\Http\Controllers\Admin\ProductBulkController;
use App\Http\Controllers\Admin\ProductChannelController;
use App\Http\Controllers\Admin\ProductContentController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ProductDeletionSettingsController;
use App\Http\Controllers\Admin\ProductEligibilityController;
use App\Http\Controllers\Admin\ProductMediaController;
use App\Http\Controllers\Admin\ProductMerchandisingController;
use App\Http\Controllers\Admin\ProductPriceTierController;
use App\Http\Controllers\Admin\ProductStatusController;
use App\Http\Controllers\Admin\ProductSupplierController;
use App\Http\Controllers\Admin\ProductTrashController;
use App\Http\Controllers\Admin\ProductVariantController;
use App\Http\Controllers\Admin\ReferralChainController;
use App\Http\Controllers\Admin\ReferralCommissionController;
use App\Http\Controllers\Admin\ReferralSettingsController;
use App\Http\Controllers\Admin\ReservationController;
use App\Http\Controllers\Admin\ReturnCaseActionController;
use App\Http\Controllers\Admin\ReturnChargeRateController;
use App\Http\Controllers\Admin\RolesController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\ShipmentController;
use App\Http\Controllers\Admin\ShipmentLabelController;
use App\Http\Controllers\Admin\SmsController;
use App\Http\Controllers\Admin\SourcingGroupController;
use App\Http\Controllers\Admin\StaffChangeRequestController;
use App\Http\Controllers\Admin\SteadfastBookingController;
use App\Http\Controllers\Admin\SteadfastSettingsController;
use App\Http\Controllers\Admin\StockAdjustmentController;
use App\Http\Controllers\Admin\StockAllocationController;
use App\Http\Controllers\Admin\StockController;
use App\Http\Controllers\Admin\StorageSettingsController;
use App\Http\Controllers\Admin\StorefrontPaymentHubController;
use App\Http\Controllers\Admin\StorefrontPoliciesController;
use App\Http\Controllers\Admin\StorefrontProfitController;
use App\Http\Controllers\Admin\StoreOrderController as AdminStoreOrderController;
use App\Http\Controllers\Admin\StoreUpdateController;
use App\Http\Controllers\Admin\StuckOrderThresholdController;
use App\Http\Controllers\Admin\SupplierAllocationController;
use App\Http\Controllers\Admin\SupplierCompletionController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\SupplierKycPreviewController;
use App\Http\Controllers\Admin\SupplierListingController;
use App\Http\Controllers\Admin\SupplierListingLotReviewController;
use App\Http\Controllers\Admin\SupplierOfferController;
use App\Http\Controllers\Admin\SupplierPayableController;
use App\Http\Controllers\Admin\SupplierStockController;
use App\Http\Controllers\Admin\SupplierWalletAdjustmentController;
use App\Http\Controllers\Admin\SupplierWalletController;
use App\Http\Controllers\Admin\SupplierWithdrawalController;
use App\Http\Controllers\Admin\SupportSavedReplyController;
use App\Http\Controllers\Admin\SupportSettingsController;
use App\Http\Controllers\Admin\SupportSignatureController;
use App\Http\Controllers\Admin\SupportTicketController as AdminSupportTicketController;
use App\Http\Controllers\Admin\SystemHealthController;
use App\Http\Controllers\Admin\TrackingMonitorController;
use App\Http\Controllers\Admin\UndeliveredOrderController;
use App\Http\Controllers\Admin\WalletAdjustmentController;
use App\Http\Controllers\Admin\WalletController as AdminWalletController;
use App\Http\Controllers\Admin\WalletConversionController;
use App\Http\Controllers\Admin\WalletCreditRetryController;
use App\Http\Controllers\Admin\WarehouseController;
use App\Http\Controllers\Admin\WebsiteConnectionController as AdminWebsiteConnectionController;
use App\Http\Controllers\Admin\WebsiteContactMessageController as AdminWebsiteContactMessageController;
use App\Http\Controllers\Admin\WebsiteController as AdminWebsiteController;
use App\Http\Controllers\Admin\WebsiteCredentialController as AdminWebsiteCredentialController;
use App\Http\Controllers\Admin\WebsiteHomeController as AdminWebsiteHomeController;
use App\Http\Controllers\Admin\WebsiteMarketingController as AdminWebsiteMarketingController;
use App\Http\Controllers\Admin\WebsitePricingController;
use App\Http\Controllers\Admin\WebsiteProductController as AdminWebsiteProductController;
use App\Http\Controllers\Admin\WebsiteSettingsController as AdminWebsiteSettingsController;
use App\Http\Controllers\Admin\WebsiteWebhookController as AdminWebsiteWebhookController;
use App\Http\Controllers\Admin\WithdrawalLimitsController;
use App\Http\Controllers\BankLookupController;
use App\Http\Controllers\CaseEvidenceController;
use App\Http\Controllers\ContactVerificationPageController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Erp\AccountWithdrawalController as ErpAccountWithdrawalController;
use App\Http\Controllers\Erp\AddressController;
use App\Http\Controllers\Erp\AllocatedStockController;
use App\Http\Controllers\Erp\CaseController as ErpCaseController;
use App\Http\Controllers\Erp\CatalogController as BusinessCatalogController;
use App\Http\Controllers\Erp\CheckoutController;
use App\Http\Controllers\Erp\CustomerController as BusinessCustomerController;
use App\Http\Controllers\Erp\CustomerHistoryController as ErpCustomerHistoryController;
use App\Http\Controllers\Erp\DamageController as ErpDamageController;
use App\Http\Controllers\Erp\ExternalStoreController;
use App\Http\Controllers\Erp\KycController;
use App\Http\Controllers\Erp\KycDocumentController;
use App\Http\Controllers\Erp\KycEvidenceController;
use App\Http\Controllers\Erp\LearningCenterController;
use App\Http\Controllers\Erp\MobileVerificationController;
use App\Http\Controllers\Erp\MyProductsController;
use App\Http\Controllers\Erp\MyProductWebsiteController;
use App\Http\Controllers\Erp\NewStoreOrderController as ErpNewStoreOrderController;
use App\Http\Controllers\Erp\NotificationController;
use App\Http\Controllers\Erp\OnboardingApplicationController;
use App\Http\Controllers\Erp\OnboardingController;
use App\Http\Controllers\Erp\OrderController as BusinessOrderController;
use App\Http\Controllers\Erp\PackageSelectionController;
use App\Http\Controllers\Erp\PaymentReturnController;
use App\Http\Controllers\Erp\PayoutMethodController as ErpPayoutMethodController;
use App\Http\Controllers\Erp\ReferralController;
use App\Http\Controllers\Erp\StaffInvitationController;
use App\Http\Controllers\Erp\StoreOrderController as ErpStoreOrderController;
use App\Http\Controllers\Erp\StoreOrderLabelController;
use App\Http\Controllers\Erp\StoreOrderPaymentLinkController as ErpStoreOrderPaymentLinkController;
use App\Http\Controllers\Erp\StoreOrderSettlementController as ErpStoreOrderSettlementController;
use App\Http\Controllers\Erp\SupportTicketController as PartnerSupportTicketController;
use App\Http\Controllers\Erp\WalletController;
use App\Http\Controllers\Erp\WalletTopUpController;
use App\Http\Controllers\Erp\WebsiteContactMessageController;
use App\Http\Controllers\Erp\WebsiteController;
use App\Http\Controllers\Erp\WebsiteCouponController;
use App\Http\Controllers\Erp\WebsiteHomeController;
use App\Http\Controllers\Erp\WebsiteIntegrationController;
use App\Http\Controllers\Erp\WebsiteMarketingController;
use App\Http\Controllers\Erp\WebsiteOrderController;
use App\Http\Controllers\Erp\WebsiteProductController;
use App\Http\Controllers\Erp\WebsiteSettingsController;
use App\Http\Controllers\Erp\WebsiteShortcutController as ErpWebsiteShortcutController;
use App\Http\Controllers\Erp\WebsiteStoreUpdateController;
use App\Http\Controllers\Erp\WholesaleCartController;
use App\Http\Controllers\Erp\WholesaleCheckoutController;
use App\Http\Controllers\Erp\WholesaleOrderController;
use App\Http\Controllers\Erp\WholesaleOrderPaymentReturnController;
use App\Http\Controllers\LegacyVendorPathController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\LocationLookupController;
use App\Http\Controllers\Payment\PaymentLinkController;
use App\Http\Controllers\ShortLinkController;
use App\Http\Controllers\Tracking\GoogleAdsOfflineConversionsController;
use App\Http\Controllers\Webhook\CourierWebhookController;
use App\Http\Controllers\Webhook\ExternalStoreWebhookController;
use App\Http\Controllers\Webhook\GatewayReturnController;
use App\Http\Controllers\Webhook\PaymentWebhookController;
use App\Http\Controllers\Webhook\SteadfastWebhookController;
use App\Support\Security\SignInPortal;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController;

// The login screen is the landing page — no separate public marketing page. Staff
// get their own, in a browser they have signed in on ({@see SignInPortal}).
Route::get('/', fn (Request $request) => redirect()->route(SignInPortal::remembered($request)->loginRoute()))->name('home');

// A text message's short link (support tickets): only redirects; the page behind it checks who is signed in.
Route::get('t/{code}', [ShortLinkController::class, 'show'])
    ->where('code', '[A-Za-z0-9]{10}')
    ->middleware('throttle:60,1')
    ->name('short-link');

/*
 * Google Ads offline click conversions for one storefront, the CSV Google Ads
 * fetches on a schedule. Opened only with the website's own random key.
 */
Route::get('tracking/{website}/google-ads-offline.csv', GoogleAdsOfflineConversionsController::class)
    ->middleware('throttle:30,1')
    ->name('tracking.google-ads-offline');

// Language switching is available to guests as well, so the public site and the
// login screen can be read in Bangla before an account exists (D6).
Route::put('locale', [LocaleController::class, 'update'])->name('locale.update');

/*
 * Verifying an email address or mobile number from an emailed link, without
 * signing in (partners and Suppliers). The page checks its own signature so an
 * old link says it has expired; the forms are signed and throttled.
 */
Route::prefix('verify-contact/{type}/{identity}/{channel}')
    ->whereIn('type', ['user', 'supplier'])
    ->whereIn('channel', ['email', 'mobile'])
    ->middleware('noindex')
    ->name('contact-verification.')
    ->group(function () {
        Route::get('/', [ContactVerificationPageController::class, 'show'])->name('show');
        Route::post('/', [ContactVerificationPageController::class, 'verify'])
            ->middleware(['signed', 'throttle:10,1'])->name('verify');
        Route::post('resend', [ContactVerificationPageController::class, 'resend'])
            ->middleware(['signed', 'throttle:3,1'])->name('resend');
    });

/*
 * One dashboard at one address (D1).
 *
 * The `{current_team}` prefix that used to wrap this is gone, not renamed. A
 * person belongs to exactly one business account and cannot switch, so an
 * account segment in the URL had nothing to vary — it only offered somebody
 * else's identifier to try.
 */
Route::middleware(['auth', 'verified', 'business.activated'])
    ->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
    });

/*
 * `business.activated` is the §5.4 funnel gate. It works as an allow-list, so a
 * new ERP route is shut to an unactivated account by default — forgetting to
 * list a route locks it down, where forgetting to add it to a block-list would
 * quietly expose it.
 *
 * The identity gate is not here because it is global (bootstrap/app.php): a
 * suspended login must lose every panel, and a gate that has to be remembered
 * per route group is one somebody will eventually forget.
 */
/*
 * Joining somebody else's account (§8.1, D23).
 *
 * Outside `business.activated`, and it has to be: the invitee has no business
 * account of their own — that is what being invited means — so a gate asking
 * whether their business is activated would refuse every invitation ever sent.
 * The global identity gate still applies, and the action checks that the person
 * signing in is the one the invitation was addressed to.
 */
Route::middleware(['auth', 'noindex'])->group(function () {
    // The header bell's read state. Open to every signed-in person, activated
    // or not — an unactivated account is exactly who is being sent KYC notices.
    Route::post('notifications/read', [NotificationController::class, 'readAll'])
        ->name('notifications.read-all');
    Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])
        ->name('notifications.read');

    /*
     * Evidence on return, exchange and damage cases (D35). Open to every signed-in
     * person and decided by the evidence policy, because both a Partner and staff
     * open it. A file is never at a URL of its own: it is reached through a signed,
     * short-lived link to this route, and opening it checks the person's right to
     * the case again. Attaching and taking back a draft are a Partner's.
     */
    Route::post('cases/evidence', [CaseEvidenceController::class, 'store'])
        ->middleware('throttle:store-actions')
        ->name('cases.evidence.store');
    Route::delete('cases/evidence/{evidence}', [CaseEvidenceController::class, 'destroy'])
        ->name('cases.evidence.destroy');
    Route::get('cases/evidence/{evidence}', [CaseEvidenceController::class, 'show'])
        ->middleware('signed')
        ->name('cases.evidence.show');

    Route::get('staff/invitation/{token}', [StaffInvitationController::class, 'show'])
        ->name('staff.invitation.show');
    Route::post('staff/invitation/{token}', [StaffInvitationController::class, 'accept'])
        ->name('staff.invitation.accept');
});

/*
 * Support tickets with Banij. Open before activation (§5.4): a partner still
 * onboarding is exactly who needs help. Everything is scoped to the signed-in
 * person's own account and needs `support:manage`.
 */
Route::middleware(['auth', 'business.activated'])->prefix('support')->name('support.')->group(function () {
    Route::get('/', [PartnerSupportTicketController::class, 'index'])->name('index');
    Route::get('create', [PartnerSupportTicketController::class, 'create'])->name('create');
    Route::post('/', [PartnerSupportTicketController::class, 'store'])->middleware('throttle:10,1')->name('store');
    Route::get('{ticket}', [PartnerSupportTicketController::class, 'show'])->name('show');
    Route::post('{ticket}/replies', [PartnerSupportTicketController::class, 'reply'])->middleware('throttle:20,1')->name('replies.store');
    Route::post('{ticket}/close', [PartnerSupportTicketController::class, 'close'])->name('close');
    Route::post('{ticket}/reopen', [PartnerSupportTicketController::class, 'reopen'])->name('reopen');
    Route::post('{ticket}/rating', [PartnerSupportTicketController::class, 'rate'])->name('rating.store');
    Route::get('{ticket}/attachments/{attachment}', [PartnerSupportTicketController::class, 'attachment'])->name('attachments.show');
});

Route::middleware(['auth', 'business.activated'])->group(function () {
    /*
     * Onboarding is one of the seven areas an unactivated account may reach
     * (§5.4), and stays reachable after activation so a newly active user can
     * see that rather than hitting a 404 on the page that has been guiding them.
     *
     */
    Route::middleware('noindex')->group(function () {
        Route::get('onboarding', [OnboardingController::class, 'status'])
            ->name('onboarding.status');

        // The application, steps 5 to 7 (D39): personal details, business
        // setup, and the review the partner submits for verification. Each
        // step saves as it is completed; the owner may go back until submitting.
        Route::get('onboarding/details', [OnboardingApplicationController::class, 'details'])
            ->name('onboarding.details.edit');
        Route::put('onboarding/details', [OnboardingApplicationController::class, 'updateDetails'])
            ->name('onboarding.details.update');
        Route::get('onboarding/business', [OnboardingApplicationController::class, 'business'])
            ->name('onboarding.business.edit');
        Route::put('onboarding/business', [OnboardingApplicationController::class, 'updateBusiness'])
            ->name('onboarding.business.update');
        // What Banij can say about a preferred domain — never "available" (D39).
        Route::get('onboarding/business/domain-check', [OnboardingApplicationController::class, 'checkDomain'])
            ->middleware('throttle:30,1')
            ->name('onboarding.business.domain-check');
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
            ->name('verification.mobile.send');
        Route::post('verification/mobile', [MobileVerificationController::class, 'verify'])
            ->name('verification.mobile.verify');

        // KYC (§7). Documents save one at a time so a rejected upload never
        // costs the applicant the ones that were fine.
        Route::get('kyc', [KycController::class, 'create'])->name('kyc.create');

        // The applicant's own history (§7.3). Self-scoped from their
        // membership; there is no account identifier in the URL to change.
        Route::get('kyc/history', [KycController::class, 'history'])->name('kyc.history');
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

        // Package selection and the combined activation checkout (§8.2, §9).
        Route::get('packages', [PackageSelectionController::class, 'index'])->name('packages.index');
        Route::post('packages/{package}/select', [PackageSelectionController::class, 'select'])->name('packages.select');

        Route::get('checkout', [CheckoutController::class, 'show'])->name('checkout.show');
        Route::post('checkout', [CheckoutController::class, 'pay'])->name('checkout.pay');

        // Holding a coupon code against this checkout (§9). Nothing is spent
        // here — the code is revalidated on every render and again at payment.
        Route::post('checkout/coupon', [CheckoutController::class, 'applyCoupon'])
            ->name('checkout.coupon');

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

        /*
         * The account's own wallet and statement (§23, §33.7, P2-8).
         *
         * Not on the §5.4 allow-list, deliberately: a wallet opens with the
         * activation, so before that there is nothing to show and the funnel
         * gate turns the visitor back to onboarding rather than to an empty
         * screen that looks broken.
         *
         * Self-scoped — the wallet is reached through the membership, so no
         * identifier appears in any of these URLs (§31.3).
         */
        Route::get('wallet', [WalletController::class, 'show'])->name('wallet.show');

        // The header's quick look: one figure, fetched only when asked for and
        // never part of the page source. Scoped to the signed-in account.
        Route::get('wallet/quick-view', [WalletController::class, 'quickView'])
            ->name('wallet.quick-view');

        /*
         * Putting money in (§24, §26.3, P2-19).
         *
         * The amount is the only thing the browser sends; everything else — what
         * it would do, which purpose it is, what it may not be less than — comes
         * back from the server. Settlement stays where it is: the gateway hands
         * off to the same return and IPN endpoints the checkout uses, and
         * SettlePayment remains the only thing that decides a payment was made.
         */
        Route::get('wallet/top-up', [WalletTopUpController::class, 'create'])
            ->name('wallet.top-up.create');
        Route::post('wallet/top-up', [WalletTopUpController::class, 'store'])
            ->name('wallet.top-up.store');
        // Where the gateway's return lands for a top-up: what happened to this
        // payment, read from the payment itself. Self-scoped in the controller.
        Route::get('wallet/top-up/{payment}', [WalletTopUpController::class, 'result'])
            ->name('wallet.top-up.result');

        // `download` rather than `export`: the generated TypeScript helper takes
        // its name from the last segment, and `export` is a reserved word there.
        Route::get('wallet/statement.csv', [WalletController::class, 'export'])
            ->name('wallet.download');
        Route::get('wallet/transactions/{transaction}', [WalletController::class, 'transaction'])
            ->name('wallet.transactions.show');

        /*
         * The account's own business/operational address book (§31.3,
         * Location Directory + Shared Address module). Self-scoped through
         * the signed-in person's own account, the same as the wallet above —
         * no address appears in any URL, and one is found among this
         * account's or not at all.
         */
        Route::prefix('addresses')->name('addresses.')->group(function () {
            Route::get('/', [AddressController::class, 'index'])->name('index');
            Route::post('/', [AddressController::class, 'store'])->name('store');
            Route::put('{address}', [AddressController::class, 'update'])->name('update');
            Route::post('{address}/default', [AddressController::class, 'setDefault'])->name('default');
            Route::post('{address}/archive', [AddressController::class, 'archive'])->name('archive');
            Route::delete('{address}', [AddressController::class, 'destroy'])->name('destroy');
        });

        // The Bangladesh location directory's cached child lookups, behind
        // the address book's cascading Division/District/Upazila/Union
        // selects (§39). Reference data, so no owner scoping applies.
        Route::get('locations/districts', [LocationLookupController::class, 'districts'])->name('locations.districts');
        Route::get('locations/areas', [LocationLookupController::class, 'areas'])->name('locations.areas');
        Route::get('locations/divisions', [LocationLookupController::class, 'divisions'])->name('locations.divisions');
        Route::get('locations/{type}/{sourceId}/children', [LocationLookupController::class, 'children'])->name('locations.children');

        /*
         * A `BusinessAccount`'s own payout methods (Shared Payout Methods
         * batch, D25, P13-24) — self-scoped the same way `addresses` above
         * is, no method appears in any URL that isn't this account's own.
         */
        Route::prefix('payout-methods')->name('payout-methods.')->group(function () {
            Route::get('/', [ErpPayoutMethodController::class, 'index'])->name('index');
            Route::post('/', [ErpPayoutMethodController::class, 'store'])->name('store');
            Route::put('{method}', [ErpPayoutMethodController::class, 'update'])->name('update');
            Route::post('{method}/default', [ErpPayoutMethodController::class, 'setDefault'])->name('default');
            Route::post('{method}/archive', [ErpPayoutMethodController::class, 'archive'])->name('archive');
        });

        // The bank directory's cached Bank -> Branch lookup, behind the bank
        // payout-method form. Reference data, so no owner scoping applies.
        Route::get('banks', [BankLookupController::class, 'banks'])->name('banks.index');
        Route::get('banks/{bankCode}/branches', [BankLookupController::class, 'branches'])->name('banks.branches');

        /*
         * A `BusinessAccount`'s own withdrawal requests (§27) — self-scoped
         * the same way `payout-methods` above is, no withdrawal appears in
         * any URL that isn't this account's own.
         */
        Route::prefix('withdrawals')->name('withdrawals.')->group(function () {
            Route::get('/', [ErpAccountWithdrawalController::class, 'index'])->name('index');
            Route::get('create', [ErpAccountWithdrawalController::class, 'create'])->name('create');
            Route::post('/', [ErpAccountWithdrawalController::class, 'store'])->name('store');
            Route::get('{withdrawal}', [ErpAccountWithdrawalController::class, 'show'])->name('show');
        });

        /*
         * The central catalogue for a business account (§10, §12, §13).
         *
         * Read-only, and one route set per channel. Dropshipping and wholesale
         * are separate acts on the same products, each with its own eligibility
         * query — a product switched on only for wholesale cannot be opened on
         * the dropshipping route by typing its address. Nothing here writes.
         */
        // The one Products workspace: every product the account may use, once,
        // with its wholesale and Partner Selling terms. The two channel screens
        // below stay as the product detail routes and for direct links.
        Route::get('catalog', [BusinessCatalogController::class, 'products'])
            ->name('catalog.index');
        // What the account has bought, with reordering. Products does not offer it again.
        // My Products: the Partner's own stock at Banij Warehouse (2026-12-14).
        Route::get('my-products', [MyProductsController::class, 'index'])
            ->name('catalog.mine');
        Route::get('my-products/{product}/history', [MyProductsController::class, 'history'])
            ->name('catalog.mine.history');
        // Send my stock to me (2026-12-15): the quote, then holding, placing and paying.
        Route::post('my-products/send/quote', [WholesaleOrderController::class, 'sendQuote'])
            ->name('catalog.mine.send.quote');
        Route::post('my-products/send', [WholesaleOrderController::class, 'send'])
            ->name('catalog.mine.send');
        // Put a bought product on one of the Partner's storefronts, or take it off.
        Route::put('my-products/{product}/websites/{website}', [MyProductWebsiteController::class, 'update'])
            ->name('catalog.mine.websites.update');
        Route::get('catalog/{product}', [BusinessCatalogController::class, 'product'])
            ->name('catalog.show')
            ->where('product', '(?!wholesale$|dropshipping$|partner-selling$)[^/]+');
        Route::get('catalog/wholesale', [BusinessCatalogController::class, 'wholesale'])
            ->name('catalog.wholesale.index');
        Route::get('catalog/wholesale/{product}', [BusinessCatalogController::class, 'showWholesale'])
            ->name('catalog.wholesale.show');
        // "Partner Selling" in the address too; links to the old address still arrive.
        Route::get('catalog/partner-selling', [BusinessCatalogController::class, 'dropshipping'])
            ->name('catalog.dropshipping.index');
        Route::get('catalog/partner-selling/{product}', [BusinessCatalogController::class, 'showDropshipping'])
            ->name('catalog.dropshipping.show');
        Route::get('catalog/dropshipping', fn () => redirect('/catalog/partner-selling', 301));
        Route::get('catalog/dropshipping/{product}', fn (string $product) => redirect('/catalog/partner-selling/'.rawurlencode($product), 301));

        /*
         * Central stock set aside for this account (§19, P3-30). Read-only and
         * self-scoped through the membership: no account identifier in the URL.
         */
        Route::get('allocated-stock', [AllocatedStockController::class, 'index'])
            ->name('allocated-stock.index');

        /*
         * The ERP wholesale cart (§14, P4-4, P4-5). Self-scoped through the
         * signed-in person: no cart identifier in any URL, and a line is found
         * only inside the requester's own cart. Every figure is priced again on
         * the server; nothing the browser sends is charged.
         */
        Route::get('wholesale/cart', [WholesaleCartController::class, 'show'])
            ->name('wholesale.cart.show');
        Route::post('wholesale/cart/items', [WholesaleCartController::class, 'store'])
            ->name('wholesale.cart.items.store');
        Route::patch('wholesale/cart/items/{item}', [WholesaleCartController::class, 'update'])
            ->name('wholesale.cart.items.update');
        Route::delete('wholesale/cart/items/{item}', [WholesaleCartController::class, 'destroy'])
            ->name('wholesale.cart.items.destroy');
        Route::post('wholesale/cart/prices', [WholesaleCartController::class, 'acceptPrices'])
            ->name('wholesale.cart.prices.accept');

        // Wholesale checkout (§14, P4-6), over the person's own cart.
        Route::get('wholesale/checkout', [WholesaleCheckoutController::class, 'show'])
            ->name('wholesale.checkout.show');
        Route::put('wholesale/checkout/coupon', [WholesaleCheckoutController::class, 'applyCoupon'])
            ->name('wholesale.checkout.coupon.apply');
        Route::delete('wholesale/checkout/coupon', [WholesaleCheckoutController::class, 'removeCoupon'])
            ->name('wholesale.checkout.coupon.remove');
        Route::put('wholesale/checkout/destination', [WholesaleCheckoutController::class, 'chooseDestination'])
            ->name('wholesale.checkout.destination.update');
        Route::put('wholesale/checkout/address', [WholesaleCheckoutController::class, 'useAddress'])
            ->name('wholesale.checkout.address.use');
        Route::put('wholesale/checkout/addresses/{type}', [WholesaleCheckoutController::class, 'updateAddress'])
            ->whereIn('type', ['billing', 'shipping'])
            ->name('wholesale.checkout.addresses.update');
        Route::post('wholesale/checkout/confirmation', [WholesaleCheckoutController::class, 'confirm'])
            ->name('wholesale.checkout.confirmation.store');
        Route::delete('wholesale/checkout/confirmation', [WholesaleCheckoutController::class, 'withdrawConfirmation'])
            ->name('wholesale.checkout.confirmation.destroy');

        // The account's own wholesale orders (§10.2, P4-9–P4-12).
        Route::get('wholesale/orders', [WholesaleOrderController::class, 'index'])
            ->name('wholesale.orders.index');
        Route::post('wholesale/orders', [WholesaleOrderController::class, 'store'])
            ->name('wholesale.orders.store');
        // A wholesale order opens under Orders (D68); its old address still leads there.
        Route::get('orders/wholesale/{order}', [WholesaleOrderController::class, 'show'])
            ->name('wholesale.orders.show');
        Route::get('wholesale/orders/{order}', fn (string $order) => redirect()->route('wholesale.orders.show', $order, 301));
        Route::post('wholesale/orders/{order}/payment', [WholesaleOrderController::class, 'pay'])
            ->name('wholesale.orders.payment.store');
        Route::post('wholesale/orders/{order}/cancellation', [WholesaleOrderController::class, 'cancel'])
            ->name('wholesale.orders.cancellation.store');
        // Correcting where it goes and the note before packing (D68).
        Route::post('wholesale/orders/{order}/details', [WholesaleOrderController::class, 'revise'])
            ->name('wholesale.orders.details');

        /*
         * The business's own referrals (D24, P7-10, P7-18). Self-scoped
         * through the membership; no identifier in the URL.
         */
        Route::get('referrals', [ReferralController::class, 'index'])->name('referrals.index');

        /*
         * The Learning Center (decided 2026-12-14): every published learning
         * video, to every member of every business account alike. The player
         * reports playback and progress to `learning.progress`.
         */
        Route::get('learning', [LearningCenterController::class, 'index'])->name('learning.index');
        Route::get('learning/more', [LearningCenterController::class, 'more'])->name('learning.more');
        Route::get('learning/{video}', [LearningCenterController::class, 'show'])->name('learning.show');
        // A private R2 video: a freshly signed link, for the signed-in Partner's player.
        Route::get('learning/{video}/stream', [LearningCenterController::class, 'stream'])
            ->middleware('throttle:60,1')
            ->name('learning.stream');
        Route::post('learning/{video}/progress', [LearningCenterController::class, 'progress'])
            ->middleware('throttle:120,1')
            ->name('learning.progress');

        /*
         * The account's own dedicated websites (§16, P5-8–P5-11, P5-15).
         *
         * Self-scoped through the membership: no account identifier in any of
         * these URLs, and a website is found among this account's or not at
         * all. Every charge is priced on the server and paid from the wallet;
         * the browser names which charge, never how much.
         */
        Route::get('websites', [WebsiteController::class, 'index'])
            ->name('websites.index');
        Route::get('websites/create', [WebsiteController::class, 'create'])
            ->name('websites.create');
        Route::post('websites', [WebsiteController::class, 'store'])
            ->name('websites.store');
        // The main menu's way into Manage website and a website's products, coupons and messages (D68).
        Route::get('websites/go/{place}', ErpWebsiteShortcutController::class)
            ->whereIn('place', ['manage', 'products', 'coupons', 'messages'])
            ->name('websites.go');
        Route::get('websites/{website}', [WebsiteController::class, 'show'])
            ->name('websites.show');
        // Each part of the website's page at its own address (D68).
        Route::get('websites/{website}/{section}', [WebsiteController::class, 'show'])
            ->whereIn('section', array_keys(WebsiteSections::OVERVIEW))
            ->name('websites.section');
        Route::post('websites/{website}/charges/{charge}/payment', [WebsiteController::class, 'payCharge'])
            ->name('websites.charges.pay');

        // The one §16.4 state a partner chooses for themselves (P5-15).
        Route::put('websites/{website}/maintenance', [WebsiteController::class, 'updateMaintenance'])
            ->name('websites.maintenance.update');

        // New storefront versions for the partner's own store (D51).
        Route::post('websites/{website}/store-update', [WebsiteStoreUpdateController::class, 'update'])
            ->middleware('throttle:'.config('store_updates.partner_per_hour', 6).',60')
            ->name('websites.store-update');
        Route::put('websites/{website}/store-update/auto', [WebsiteStoreUpdateController::class, 'auto'])
            ->name('websites.store-update.auto');

        /*
         * Managing the storefront itself (§16.3, P5-12, P5-14).
         *
         * Exactly what §16.3 lists: information, branding, contact details and
         * the theme. **No route here creates a product** — §16.3 forbids it,
         * and the surface simply does not exist. Uploads are POST because a
         * browser cannot send a file with PUT.
         */
        Route::get('websites/{website}/settings', [WebsiteSettingsController::class, 'edit'])
            ->name('websites.settings.edit');
        Route::get('websites/{website}/settings/{section}', [WebsiteSettingsController::class, 'edit'])
            ->whereIn('section', WebsiteSections::SETTINGS)
            ->name('websites.settings.section');
        Route::put('websites/{website}/settings', [WebsiteSettingsController::class, 'update'])
            ->name('websites.settings.update');
        // Whether this storefront's cash-on-delivery customers confirm with an SMS code.
        Route::put('websites/{website}/settings/sms-verification', [WebsiteSettingsController::class, 'updateSmsVerification'])
            ->name('websites.settings.sms-verification.update');
        // Whether this storefront offers online payment at checkout (D41).
        // What the shop tells its customers, by email (free) and SMS (charged) (D42).
        Route::put('websites/{website}/settings/notifications', [WebsiteSettingsController::class, 'updateNotifications'])
            ->name('websites.settings.notifications.update');
        Route::put('websites/{website}/settings/online-payment', [WebsiteSettingsController::class, 'updateOnlinePayment'])
            ->name('websites.settings.online-payment.update');
        // Who covers the payment gateway fee on this storefront's online orders (D54).
        Route::put('websites/{website}/settings/gateway-fee', [WebsiteSettingsController::class, 'updateGatewayFee'])
            ->name('websites.settings.gateway-fee.update');
        Route::put('websites/{website}/settings/social', [WebsiteSettingsController::class, 'updateSocial'])
            ->name('websites.settings.social.update');
        // The home page slider: add, arrange, change, remove its pictures.
        // The home page's sections and the product labels (D52).
        Route::put('websites/{website}/settings/home-sections', [WebsiteHomeController::class, 'updateSections'])
            ->name('websites.settings.home-sections.update');
        Route::post('websites/{website}/settings/labels', [WebsiteHomeController::class, 'storeLabel'])
            ->name('websites.settings.labels.store');
        Route::put('websites/{website}/settings/labels/{label}', [WebsiteHomeController::class, 'updateLabel'])
            ->name('websites.settings.labels.update');
        Route::delete('websites/{website}/settings/labels/{label}', [WebsiteHomeController::class, 'destroyLabel'])
            ->name('websites.settings.labels.destroy');
        Route::put('websites/{website}/products/{selection}/labels', [WebsiteHomeController::class, 'updateProductLabels'])
            ->name('websites.products.labels.update');
        Route::post('websites/{website}/settings/slides', [WebsiteSettingsController::class, 'storeSlide'])
            ->name('websites.settings.slides.store');
        Route::post('websites/{website}/settings/slides/order', [WebsiteSettingsController::class, 'reorderSlides'])
            ->name('websites.settings.slides.reorder');
        Route::post('websites/{website}/settings/slides/{slide}', [WebsiteSettingsController::class, 'updateSlide'])
            ->name('websites.settings.slides.update');
        Route::delete('websites/{website}/settings/slides/{slide}', [WebsiteSettingsController::class, 'destroySlide'])
            ->name('websites.settings.slides.destroy');
        Route::post('websites/{website}/settings/{asset}', [WebsiteSettingsController::class, 'updateImage'])
            ->whereIn('asset', ['logo', 'banner', 'favicon'])
            ->name('websites.settings.image.update');
        Route::delete('websites/{website}/settings/{asset}', [WebsiteSettingsController::class, 'destroyImage'])
            ->whereIn('asset', ['logo', 'banner', 'favicon'])
            ->name('websites.settings.image.destroy');

        /*
         * What one storefront sells (§15, §15.1, P5-1–P5-7).
         *
         * **Selection, never authorship.** Every product here already exists in
         * the central catalogue; `store` records that this shop sells one of
         * them and creates nothing (§12, §16.3). Prices are checked against the
         * administrator's bounds on the server, every time.
         */
        Route::get('websites/{website}/products', [WebsiteProductController::class, 'index'])
            ->name('websites.products.index');
        Route::post('websites/{website}/products', [WebsiteProductController::class, 'store'])
            ->name('websites.products.store');
        Route::patch('websites/{website}/products/{selection}', [WebsiteProductController::class, 'update'])
            ->name('websites.products.update');
        Route::put('websites/{website}/products/{selection}/publication', [WebsiteProductController::class, 'updatePublication'])
            ->name('websites.products.publication.update');
        Route::delete('websites/{website}/products/{selection}', [WebsiteProductController::class, 'destroy'])
            ->name('websites.products.destroy');

        /*
         * Connecting the storefront (§17.3, contract §3, P5-17, P5-27, P5-28).
         * A secret is shown once, as flash data, in the response that made it.
         */
        /*
         * The orders this shop took (§16.3, §18.4, P5-13, P6-8, P6-10).
         *
         * Self-scoped through the website, which is resolved through the
         * account: another partner's shop, and every order on it, is a 404.
         */
        Route::get('websites/{website}/orders', [WebsiteOrderController::class, 'index'])
            ->name('websites.orders.index');
        Route::get('websites/{website}/orders/{order}', [WebsiteOrderController::class, 'show'])
            ->name('websites.orders.show');
        Route::post('websites/{website}/orders/{order}/cancellation', [WebsiteOrderController::class, 'cancel'])
            ->name('websites.orders.cancellation.store');
        // Asking for a return on the customer's behalf, and withdrawing one (P6-12).
        Route::post('websites/{website}/orders/{order}/returns', [WebsiteOrderController::class, 'requestReturn'])
            ->name('websites.orders.returns.store');
        Route::post('websites/{website}/orders/{order}/returns/{return}/cancellation', [WebsiteOrderController::class, 'cancelReturn'])
            ->name('websites.orders.returns.cancellation.store');

        Route::get('websites/{website}/integration', [WebsiteIntegrationController::class, 'show'])
            ->name('websites.integration.show');

        // The storefront's API credentials are issued, rotated and revoked by
        // authorised platform staff only (D32 §2), under admin.websites.

        // What the storefront was told (contract §7, P5-22, P5-25, P5-26). The
        // webhook address and its signing secret are set, rotated and switched
        // off by authorised platform staff only (D32 §2, Option P1).
        Route::post('websites/{website}/deliveries/{delivery}/retry', [WebsiteIntegrationController::class, 'retryDelivery'])
            ->name('websites.deliveries.retry');
        Route::post('websites/{website}/sync', [WebsiteIntegrationController::class, 'syncNow'])
            ->name('websites.sync.store');

        // The shop's own arrangement of what it sells (§15, P5-4).

        // Messages customers left on the storefront's contact page.
        Route::get('websites/{website}/messages', [WebsiteContactMessageController::class, 'index'])
            ->name('websites.messages.index');
        Route::patch('websites/{website}/messages/{message}', [WebsiteContactMessageController::class, 'update'])
            ->name('websites.messages.update');
        Route::delete('websites/{website}/messages/{message}', [WebsiteContactMessageController::class, 'destroy'])
            ->name('websites.messages.destroy');

        // The coupons the partner makes for this website (D44).
        Route::get('websites/{website}/coupons', [WebsiteCouponController::class, 'index'])
            ->name('websites.coupons.index');
        Route::get('websites/{website}/coupons/products', [WebsiteCouponController::class, 'products'])
            ->name('websites.coupons.products');
        Route::post('websites/{website}/coupons', [WebsiteCouponController::class, 'store'])
            ->name('websites.coupons.store');
        Route::put('websites/{website}/coupons/{coupon}', [WebsiteCouponController::class, 'update'])
            ->name('websites.coupons.update');
        Route::patch('websites/{website}/coupons/{coupon}', [WebsiteCouponController::class, 'toggle'])
            ->name('websites.coupons.toggle');
        Route::delete('websites/{website}/coupons/{coupon}', [WebsiteCouponController::class, 'destroy'])
            ->name('websites.coupons.destroy');

        // Marketing & Tracking Integrations: Google, Meta and TikTok for this storefront.
        Route::get('websites/{website}/marketing', [WebsiteMarketingController::class, 'index'])
            ->name('websites.marketing.index');
        Route::put('websites/{website}/marketing/options', [WebsiteMarketingController::class, 'options'])
            ->name('websites.marketing.options');
        Route::put('websites/{website}/marketing/{platform}', [WebsiteMarketingController::class, 'update'])
            ->whereIn('platform', ['google', 'meta', 'tiktok'])
            ->name('websites.marketing.update');
        Route::post('websites/{website}/marketing/{platform}/test', [WebsiteMarketingController::class, 'test'])
            ->whereIn('platform', ['google', 'meta', 'tiktok'])
            ->middleware('throttle:20,1')
            ->name('websites.marketing.test');
        Route::post('websites/{website}/marketing/{platform}/retry', [WebsiteMarketingController::class, 'retry'])
            ->whereIn('platform', ['google', 'meta', 'tiktok'])
            ->name('websites.marketing.retry');

        /*
         * The partner's previously connected stores, read-only (D29, as
         * amended by D30). Owners no longer connect, test, sync, re-key or
         * disconnect stores; the integration and its webhook endpoint stay.
         * Self-scoped through the account; another partner's store is a 404.
         */
        Route::get('stores', [ExternalStoreController::class, 'index'])->name('stores.index');
        Route::get('stores/{store}', [ExternalStoreController::class, 'show'])->name('stores.show');

        /*
         * Every order the business has, from every source, in one list (D29) —
         * its websites, its connected stores, its wholesale purchases. Each
         * opens on the detail screen of its own kind.
         */
        // A Partner's Store Orders: their storefronts' orders, read-only apart from cancelling a Pending one.
        Route::get('store-orders', [ErpStoreOrderController::class, 'index'])->name('store-orders.index');
        // Taking an order for the Partner's own customer: the picker, the ERP's price, then the order itself.
        Route::get('store-orders/products', [ErpStoreOrderController::class, 'products'])->name('store-orders.products');
        Route::post('store-orders/quote', [ErpStoreOrderController::class, 'quote'])->name('store-orders.quote');
        Route::post('store-orders', [ErpStoreOrderController::class, 'store'])->name('store-orders.store');
        // The New order page (D68): earlier customers to reuse, and an earlier order to repeat.
        Route::get('store-orders/create', [ErpNewStoreOrderController::class, 'create'])->name('store-orders.create');
        Route::get('store-orders/customers', [ErpNewStoreOrderController::class, 'customers'])->name('store-orders.customers');
        // A storefront order opens under Orders (D68); its old address still leads there.
        Route::get('orders/storefront/{order}', [ErpStoreOrderController::class, 'show'])->name('store-orders.show');
        Route::get('store-orders/{order}', fn (string $order) => redirect()->route('store-orders.show', $order, 301));
        // A delivered order's settlement statement: on screen, as a PDF and to print.
        Route::get('store-orders/{order}/settlement', [ErpStoreOrderSettlementController::class, 'show'])->name('store-orders.settlement');
        Route::get('store-orders/{order}/settlement/pdf', [ErpStoreOrderSettlementController::class, 'download'])->name('store-orders.settlement.pdf');
        Route::get('store-orders/{order}/settlement/print', [ErpStoreOrderSettlementController::class, 'print'])->name('store-orders.settlement.print');
        // An online order's payment link: a fresh one to copy, or sent again to the customer (D68).
        Route::post('store-orders/{order}/payment-link', ErpStoreOrderPaymentLinkController::class)->middleware('throttle:30,1')->name('store-orders.payment-link');
        // The printable label for a parcel of the Partner's own order; self-scoped in the query.
        Route::get('store-orders/{order}/shipments/{shipment}/label', [StoreOrderLabelController::class, 'show'])->name('store-orders.shipments.label');
        Route::post('store-orders/{order}/confirmation', [ErpStoreOrderController::class, 'confirm'])->name('store-orders.confirm');
        Route::post('store-orders/{order}/confirmation-code', [ErpStoreOrderController::class, 'resendCode'])->name('store-orders.resend-code');
        Route::post('store-orders/{order}/cancellation', [ErpStoreOrderController::class, 'cancel'])->name('store-orders.cancel');
        // Correct the customer's details or address before processing (never items or money).
        Route::post('store-orders/{order}/details', [ErpStoreOrderController::class, 'revise'])->name('store-orders.details');
        // Changing the products of a cash-on-delivery order before processing (D68).
        Route::post('store-orders/{order}/lines/preview', [ErpStoreOrderController::class, 'previewLines'])->middleware('throttle:60,1')->name('store-orders.lines.preview');
        Route::post('store-orders/{order}/lines', [ErpStoreOrderController::class, 'amendLines'])->name('store-orders.lines');

        /*
         * Returns & Exchanges, and My Damages (D35). Self-scoped from the account:
         * another Partner's order, case or damaged item is a 404.
         */
        Route::get('cases', [ErpCaseController::class, 'index'])->name('cases.index');
        Route::get('cases/request/{order}', [ErpCaseController::class, 'create'])->name('cases.create');
        // The storefront's products, searched, for an exchange's "Replace with".
        Route::get('cases/request/{order}/products', [ErpCaseController::class, 'replacementProducts'])
            ->middleware('throttle:60,1')
            ->name('cases.replacement-products');
        Route::post('cases/request/{order}/estimate', [ErpCaseController::class, 'estimate'])
            ->middleware('throttle:store-actions')
            ->name('cases.estimate');
        Route::post('cases/request/{order}', [ErpCaseController::class, 'store'])
            ->middleware('throttle:store-actions')
            ->name('cases.store');
        Route::get('cases/{case}', [ErpCaseController::class, 'show'])->name('cases.show');
        Route::post('cases/{case}/cancellation', [ErpCaseController::class, 'cancel'])->name('cases.cancel');
        // The payment link for what the customer owes on an exchange paid online.
        Route::post('cases/{case}/exchange-payment-link', [ErpCaseController::class, 'exchangePaymentLink'])
            ->middleware('throttle:20,1')
            ->name('cases.exchange-payment-link');

        Route::get('my-damages', [ErpDamageController::class, 'index'])->name('damages.index');
        Route::get('my-damages/report/{order}', [ErpDamageController::class, 'create'])->name('damages.create');
        Route::post('my-damages/report/{order}', [ErpDamageController::class, 'store'])
            ->middleware('throttle:store-actions')
            ->name('damages.store');
        Route::get('my-damages/{damage}', [ErpDamageController::class, 'show'])->name('damages.show');
        Route::post('my-damages/{damage}/delivery', [ErpDamageController::class, 'requestDelivery'])
            ->middleware('throttle:store-actions')
            ->name('damages.delivery.store');
        Route::post('my-damages/{damage}/receipt', [ErpDamageController::class, 'confirmReceipt'])->name('damages.receipt.store');

        Route::get('orders', [BusinessOrderController::class, 'index'])->name('orders.index');
        // Each list at its own address (D68): /orders is every order.
        Route::get('orders/storefront', [BusinessOrderController::class, 'index'])->defaults('section', 'store')->name('orders.storefront');
        Route::get('orders/wholesale', [BusinessOrderController::class, 'index'])->defaults('section', 'wholesale')->name('orders.wholesale');
        Route::get('orders/export', [BusinessOrderController::class, 'export'])
            ->middleware('throttle:store-actions')
            ->name('orders.export');
        Route::get('orders/external/{order}', [BusinessOrderController::class, 'showExternal'])->name('orders.external.show');
        // One order for the list's "View" drawer, of any kind, from the reader's own account.
        Route::get('orders/{kind}/{order}/quick-view', [BusinessOrderController::class, 'quickView'])
            ->whereIn('kind', ['website', 'wholesale', 'external'])
            ->name('orders.quick-view');

        // A customer's history in this business's own shops, opened from their order (D47).
        Route::prefix('orders/{kind}/{order}/customer-history')->whereIn('kind', ['website', 'external'])->name('orders.customer-history.')->group(function () {
            Route::get('/', [ErpCustomerHistoryController::class, 'show'])->name('show');
            Route::post('check', [ErpCustomerHistoryController::class, 'check'])->name('check');
            Route::post('list', [ErpCustomerHistoryController::class, 'list'])->name('list');
            Route::post('release', [ErpCustomerHistoryController::class, 'release'])->name('release');
            Route::post('reject', [ErpCustomerHistoryController::class, 'reject'])->name('reject');
        });

        // The people who bought, store by store; never merged across stores (D29).
        Route::get('customers', [BusinessCustomerController::class, 'index'])->name('customers.index');
        Route::get('customers/{source}/{customer}', [BusinessCustomerController::class, 'show'])
            ->whereIn('source', ['website', 'external'])
            ->name('customers.show');

        // Where the gateway sends the person back to, naming the order (§26.4).
        // None of them settles anything on the browser's word. GET only; a
        // posted return reaches the stateless receiver first.
        Route::get('wholesale/orders/{order}/payment/return', [WholesaleOrderPaymentReturnController::class, 'success'])
            ->name('wholesale.orders.payment.return');
        Route::get('wholesale/orders/{order}/payment/cancelled', [WholesaleOrderPaymentReturnController::class, 'cancelled'])
            ->name('wholesale.orders.payment.cancelled');
        Route::get('wholesale/orders/{order}/payment/failed', [WholesaleOrderPaymentReturnController::class, 'failed'])
            ->name('wholesale.orders.payment.failed');
    });
});

/*
 * Administration (§32, D23).
 *
 * Outside `business.activated` on purpose, and this is the whole point of the
 * identity/account split: a Banij staff member administers the platform
 * without owning a business, so requiring commercial KYC and an activation
 * payment to open the KYC queue was never right.
 *
 * It is not a bypass. Two things still stand between a request and these
 * routes — the global identity gate, which takes the panel from a suspended or
 * locked login before anything here runs, and a policy on every action. What
 * changed is which question closes the panel: being barred from the platform,
 * rather than not having bought a package.
 */
/*
 * Ending a visit to a partner's or a Supplier's dashboard (see
 * DashboardAccessController). Behind no permission, because while a partner is
 * being viewed the session's identity is the partner; `stop` itself refuses
 * anyone who is not in such a visit.
 */
Route::post('impersonation/stop', [DashboardAccessController::class, 'stop'])
    ->name('impersonation.stop');

/*
 * Where Banij's own staff sign in (decided 2026-12-15): the same screen and the
 * same Fortify steps as the Partner's `/login`, admitting only staff
 * ({@see SignInPortal}). The reset request posts to the
 * one `password.email`, which answers every address alike.
 */
Route::middleware(['guest:web', 'noindex'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('login', [AuthenticatedSessionController::class, 'create'])->name('login');
        Route::post('login', [AuthenticatedSessionController::class, 'store'])->name('login.store');

        Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');

        Route::middleware('throttle:passkeys')->group(function () {
            Route::get('passkeys/login/options', [PasskeyLoginController::class, 'index'])->name('passkey.login-options');
            Route::post('passkeys/login', [PasskeyLoginController::class, 'store'])->name('passkey.login');
        });
    });

Route::middleware(['auth', 'noindex', 'two-factor'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        // The address people type; a guest signs in first.
        Route::get('/', fn () => redirect()->route('admin.dashboard'))->name('home');

        // For messages to staff about their sign-in ({@see SignInPortal::securityRoute()}).
        Route::get('security', fn () => redirect()->route('security.edit'))->name('security');

        // The platform staff overview (§33.3-equivalent for the Admin portal).
        // Every card is gated on the same permission the screen it links to
        // already requires, so it never shows a figure its viewer could not
        // otherwise reach.
        Route::get('dashboard', AdminDashboardController::class)->middleware('platform-staff')->name('dashboard');

        /*
         * A single, permission-filtered index of every real settings screen
         * (commit-order item 4) -- a navigational wrapper, not a new settings
         * surface of its own: every link already has its own route and
         * permission gate, exactly as the dashboard's cards do above.
         */
        Route::get('settings', SettingsController::class)->middleware('platform-staff')->name('settings');

        // Who did what (§36.2). Read-only; `audit.view_audit_logs`.
        Route::get('activity-log', [ActivityLogController::class, 'index'])->name('activity-log.index');

        // Technical errors by the reference their pop-up showed. Read-only; `audit.view_audit_logs`.
        Route::get('error-reports', [ErrorReportController::class, 'index'])->name('error-reports.index');

        // Clearing it (D29): `audit.delete`, a password and a reason, and the
        // purge is recorded permanently.
        Route::post('activity-log/purge', [ActivityLogController::class, 'purge'])->name('activity-log.purge');

        // How long it is kept — `audit.view_audit_logs` to see,
        // `audit.manage_settings` to change.
        Route::get('activity-log-retention', [AuditRetentionSettingsController::class, 'index'])
            ->name('activity-log-retention.index');
        Route::put('activity-log-retention', [AuditRetentionSettingsController::class, 'update'])
            ->name('activity-log-retention.update');

        /*
         * The twenty-one fixed PlatformRole cases, read-only as before, plus
         * a custom, database-backed role's full lifecycle (Role and
         * Permission management). `roles/create` is registered ahead of
         * `roles/{role}` so the literal segment wins the match.
         */
        Route::get('roles', [RolesController::class, 'index'])->name('roles.index');
        Route::get('roles/create', [RolesController::class, 'create'])->name('roles.create');
        Route::post('roles', [RolesController::class, 'store'])
            ->middleware(RequirePassword::class)
            ->name('roles.store');
        Route::get('roles/{role}', [RolesController::class, 'show'])->name('roles.show');
        Route::put('roles/{role}', [RolesController::class, 'update'])
            ->middleware(RequirePassword::class)
            ->name('roles.update');
        // A Super Admin choosing a fixed role's permissions, or resetting them.
        Route::put('roles/{role}/permissions', [RolesController::class, 'updatePermissions'])
            ->middleware(RequirePassword::class)
            ->name('roles.permissions.update');
        Route::post('roles/{role}/permissions/reset', [RolesController::class, 'resetPermissions'])
            ->middleware(RequirePassword::class)
            ->name('roles.permissions.reset');
        Route::post('roles/{role}/clone', [RolesController::class, 'clone'])
            ->middleware(RequirePassword::class)
            ->name('roles.clone');
        Route::delete('roles/{role}', [RolesController::class, 'archive'])
            ->middleware(RequirePassword::class)
            ->name('roles.archive');

        /*
         * The permission catalogue (Role and Permission management):
         * browsing every permission, System-bound and Custom/unbound alike,
         * and managing the custom ones. `{permission}` is a name, never a
         * database id (no IDs in public URLs).
         */
        Route::get('permissions', [PermissionsController::class, 'index'])->name('permissions.index');
        Route::post('permissions', [PermissionsController::class, 'store'])
            ->middleware(RequirePassword::class)
            ->name('permissions.store');
        Route::put('permissions/{permission}', [PermissionsController::class, 'update'])
            ->middleware(RequirePassword::class)
            ->name('permissions.update');
        Route::delete('permissions/{permission}', [PermissionsController::class, 'archive'])
            ->middleware(RequirePassword::class)
            ->name('permissions.archive');

        /*
         * Platform staff: viewing, inviting, role assignment, and sign-in
         * status changes (Platform Staff management). Every write that
         * changes what a login may do or whether it may sign in at all sits
         * behind RequirePassword on top of its own action's guards --
         * privilege escalation and lockout are exactly the risks a
         * confirmed password exists for.
         */
        Route::get('staff', [PlatformStaffController::class, 'index'])->name('staff.index');
        Route::get('staff/create', [PlatformStaffController::class, 'create'])->name('staff.create');
        Route::post('staff', [PlatformStaffController::class, 'store'])
            ->middleware(RequirePassword::class)
            ->name('staff.store');
        Route::get('staff/{user}', [PlatformStaffController::class, 'show'])->name('staff.show');
        Route::put('staff/{user}/roles', [PlatformStaffController::class, 'updateRoles'])
            ->middleware(RequirePassword::class)
            ->name('staff.roles.update');
        Route::post('staff/{user}/resend-invite', [PlatformStaffController::class, 'resendInvite'])
            ->name('staff.resend-invite');
        Route::post('staff/{user}/activate', [PlatformStaffController::class, 'activate'])
            ->middleware(RequirePassword::class)
            ->name('staff.activate');
        Route::post('staff/{user}/suspend', [PlatformStaffController::class, 'suspend'])
            ->middleware(RequirePassword::class)
            ->name('staff.suspend');
        Route::post('staff/{user}/deactivate', [PlatformStaffController::class, 'deactivate'])
            ->middleware(RequirePassword::class)
            ->name('staff.deactivate');

        /*
         * A change one Super Admin asked to make to another's login. Approving
         * makes it, so it needs a password confirmed in the last five minutes,
         * not merely this session.
         */
        Route::post('staff-requests/{staffChangeRequest}/approve', [StaffChangeRequestController::class, 'approve'])
            ->middleware(RequirePassword::using(null, PlatformStaffController::APPROVAL_PASSWORD_SECONDS))
            ->name('staff.requests.approve');
        Route::post('staff-requests/{staffChangeRequest}/reject', [StaffChangeRequestController::class, 'reject'])
            ->name('staff.requests.reject');
        Route::post('staff-requests/{staffChangeRequest}/withdraw', [StaffChangeRequestController::class, 'withdraw'])
            ->name('staff.requests.withdraw');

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
        Route::get('vendors/{supplier}/kyc/evidence-value', [SupplierController::class, 'revealValue'])
            ->name('suppliers.kyc.evidence-value');
        Route::post('vendors/{supplier}/approval', [SupplierController::class, 'approve'])->name('suppliers.approval.store');
        Route::post('vendors/{supplier}/rejection', [SupplierController::class, 'reject'])->name('suppliers.rejection.store');
        Route::post('vendors/{supplier}/suspension', [SupplierController::class, 'suspend'])->name('suppliers.suspension.store');
        Route::post('vendors/{supplier}/reactivation', [SupplierController::class, 'reactivate'])->name('suppliers.reactivation.store');

        // The Product Listing Request queue (P13-9, P13-11).
        Route::get('vendor-listings', [SupplierListingController::class, 'index'])->name('supplier-listings.index');
        Route::get('vendor-listings/{listing}', [SupplierListingController::class, 'show'])->name('supplier-listings.show');
        Route::post('vendor-listings/{listing}/correction', [SupplierListingController::class, 'requestCorrection'])
            ->name('supplier-listings.correction.store');
        Route::post('vendor-listings/{listing}/decision', [SupplierListingController::class, 'decide'])
            ->name('supplier-listings.decision.store');

        // The listing-lot review queue (Supplier Bulk Product Listing batch).
        Route::get('vendor-listing-lots', [SupplierListingLotReviewController::class, 'index'])->name('supplier-listing-lots.index');
        Route::get('vendor-listing-lots/{lot}', [SupplierListingLotReviewController::class, 'show'])->name('supplier-listing-lots.show');
        Route::post('vendor-listing-lots/{lot}/decision', [SupplierListingLotReviewController::class, 'decide'])
            ->name('supplier-listing-lots.decision.store');

        // Supplier offers, pricing, and catalogue connection (P13-13, D25 pricing rules).
        Route::get('vendor-offers', [SupplierOfferController::class, 'index'])->name('supplier-offers.index');
        Route::get('vendor-offers/{offer}', [SupplierOfferController::class, 'show'])->name('supplier-offers.show');
        Route::post('vendor-offers/{offer}/rates', [SupplierOfferController::class, 'setRates'])->name('supplier-offers.rates.store');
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
        Route::get('vendor-payables', [SupplierPayableController::class, 'index'])->name('supplier-payables.index');
        Route::get('vendor-payables/{payable}', [SupplierPayableController::class, 'show'])->name('supplier-payables.show');
        Route::post('vendor-payables/{payable}/settle', [SupplierPayableController::class, 'settle'])
            ->middleware(RequirePassword::class)
            ->name('supplier-payables.settle');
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
         * trading business account using wholesale, dropshipping or both, so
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
        Route::post('accounts/{account}/reactivate', [AccountController::class, 'reactivate'])
            ->name('accounts.reactivate');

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
        /*
         * Tax rates and the rules that point at them (D19, P1-47).
         *
         * Two things, not one: a rate is what a code is worth on a date, a rule
         * is what that code applies to. Editing either in place would rewrite
         * the arithmetic of invoices already issued, so both are opened and
         * closed rather than changed.
         */
        Route::post('billing/tax-rates', [BillingController::class, 'storeTaxRate'])
            ->name('billing.tax-rates.store');
        Route::delete('billing/tax-rates/{rate}', [BillingController::class, 'closeTaxRate'])
            ->name('billing.tax-rates.close');
        Route::post('billing/tax-rules', [BillingController::class, 'storeTaxRule'])
            ->name('billing.tax-rules.store');
        Route::delete('billing/tax-rules/{rule}', [BillingController::class, 'closeTaxRule'])
            ->name('billing.tax-rules.close');

        // How long an unpaid checkout stays open (§9, P1-48). Not
        // retrospective: every payment carries the deadline it was given.
        Route::put('billing/payment-deadline', [BillingController::class, 'updateDeadline'])
            ->name('billing.payment-deadline');

        /*
         * The gateways themselves (§26.4, P1-51).
         *
         * Separate from billing rules, and behind a separate permission:
         * setting a fee changes an invoice, but holding a merchant account's
         * credentials means holding the keys to where the money lands.
         */
        Route::get('gateways', [PaymentGatewayController::class, 'index'])
            ->name('gateways.index');
        Route::put('gateways', [PaymentGatewayController::class, 'update'])
            ->name('gateways.update');

        // A real authentication call with the stored credentials; moves no money.
        Route::post('gateways/test-connection', [PaymentGatewayController::class, 'testConnection'])
            ->name('gateways.test-connection');

        // Switching a gateway on is its own action: entering a store password
        // is preparation, but this is the moment real customers reach it.
        Route::put('gateways/enabled', [PaymentGatewayController::class, 'toggle'])
            ->name('gateways.toggle');

        // Every gateway on one list with its own on/off switch — the Payments
        // card in the settings hub. The switches post to `gateways.toggle`.
        Route::get('settings/payments', [PaymentGatewayController::class, 'switches'])
            ->name('gateways.switches');

        // The gateway every new payment goes through, like the default courier.
        Route::put('settings/payments/default', [PaymentGatewayController::class, 'makeDefault'])
            ->name('gateways.default');

        // The payment gateway fee (D54): its rate, and who covers it on top-ups.
        Route::put('settings/payments/gateway-fee', [PaymentGatewayFeeController::class, 'update'])
            ->name('gateways.fee.update');

        // The return charge rate (D55): a share of the original delivery charge.
        Route::put('settings/payments/return-charge', [ReturnChargeRateController::class, 'update'])
            ->name('gateways.return-charge.update');

        // How many delivery attempts an order gets (D56).
        Route::put('settings/payments/delivery-attempts', [DeliveryAttemptLimitController::class, 'update'])
            ->name('gateways.delivery-attempts.update');
        Route::put('settings/payments/stuck-orders', [StuckOrderThresholdController::class, 'update'])
            ->name('gateways.stuck-orders.update');

        // The partner storefront payment hub: its default gateway and its switch (D41).
        Route::put('settings/payments/storefront-hub', [StorefrontPaymentHubController::class, 'update'])
            ->name('gateways.storefront-hub.update');

        // The rates that let a Taka payment go through an international gateway
        // (D4, amended). Behind the same permission as the credentials.
        Route::get('settings/payments/exchange-rates', [PaymentGatewayController::class, 'exchangeRates'])
            ->name('gateways.exchange-rates');
        Route::put('settings/payments/exchange-rates', [PaymentGatewayController::class, 'updateExchangeRates'])
            ->name('gateways.exchange-rates.update');

        /*
         * Payments and their gateway trail (§42, P1-54).
         *
         * Read-only, and behind `payment.view`. The screen somebody opens when
         * the money and the records disagree — including the payments that
         * arrived after their checkout closed and are waiting on a person.
         */
        Route::get('payments', [PaymentLogController::class, 'index'])
            ->name('payments.index');
        Route::get('payments/{payment}', [PaymentLogController::class, 'show'])
            ->name('payments.show');

        /*
         * SMS (§30, P1-55). Its own permission: turning messaging off decides
         * whether customers hear about their own payments.
         */
        Route::get('sms', [SmsController::class, 'index'])->name('sms.index');
        Route::put('sms', [SmsController::class, 'update'])->name('sms.update');
        // Per-provider credentials, encrypted at rest (§30.1, §36) -- the
        // same shape as a payment gateway's own credential form.
        Route::put('sms/credentials', [SmsController::class, 'updateCredentials'])->name('sms.credentials.update');
        // A provider's remaining balance, and one test message through it.
        Route::post('sms/balance', [SmsController::class, 'checkBalance'])->name('sms.balance');
        Route::post('sms/test', [SmsController::class, 'sendTest'])->middleware('throttle:6,1')->name('sms.test');
        // §30's per-event switch: one business event's texts on or off.
        Route::put('sms/events', [SmsController::class, 'toggleEvent'])->name('sms.events.toggle');
        // What one website SMS costs its owner, and Banij's SMTP server (D42).
        Route::put('sms/website-price', [SmsController::class, 'updateWebsitePrice'])->name('sms.website-price.update');
        /*
         * Updates Banij sends its partners by email, SMS and the bell (Admin →
         * Partner updates). Reading needs notification.view; sending needs
         * notification.create.
         */
        Route::get('partner-updates', [PartnerAnnouncementController::class, 'index'])->name('partner-updates.index');
        Route::get('partner-updates/partners', [PartnerAnnouncementController::class, 'partners'])->name('partner-updates.partners');
        Route::post('partner-updates', [PartnerAnnouncementController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('partner-updates.store');

        Route::put('sms/mail', [SmsController::class, 'updateMail'])->name('sms.mail.update');
        Route::post('sms/mail/test', [SmsController::class, 'testMail'])->middleware('throttle:6,1')->name('sms.mail.test');
        // Require the order confirmation code of every storefront (platform policy).
        Route::put('sms/storefront-verification', [SmsController::class, 'updateStorefrontVerification'])->name('sms.storefront-verification.update');

        // Settings → Couriers: every courier's account, and the default one.
        Route::get('courier', [CourierSettingsController::class, 'index'])->name('courier.index');
        Route::put('courier/default', [CourierSettingsController::class, 'makeDefault'])->name('courier.default');
        Route::put('courier/accounts/{courier}', [CourierSettingsController::class, 'update'])
            ->whereIn('courier', ['pathao', 'redx', 'carrybee'])->name('courier.accounts.update');
        Route::post('courier/accounts/{courier}/test', [CourierSettingsController::class, 'test'])
            ->whereIn('courier', ['pathao', 'redx', 'carrybee'])->middleware('throttle:6,1')->name('courier.accounts.test');
        Route::post('courier/accounts/{courier}/webhook-secret', [CourierSettingsController::class, 'rotateWebhookSecret'])
            ->whereIn('courier', ['pathao', 'redx', 'carrybee'])->middleware('throttle:6,1')->name('courier.accounts.webhook-secret');

        /*
         * Steadfast's keys, switch, callback details and Test connection, behind
         * `courier.manage_integrations`. Test connection reads the balance only.
         */
        Route::get('courier/steadfast', [SteadfastSettingsController::class, 'index'])->name('courier.steadfast.index');
        Route::put('courier/steadfast', [SteadfastSettingsController::class, 'update'])->name('courier.steadfast.update');
        Route::post('courier/steadfast/webhook-token', [SteadfastSettingsController::class, 'rotateWebhookToken'])
            ->middleware('throttle:6,1')->name('courier.steadfast.webhook-token');
        Route::post('courier/steadfast/test', [SteadfastSettingsController::class, 'test'])
            ->middleware('throttle:6,1')->name('courier.steadfast.test');

        /*
         * The platform's logo, browser icon and accent colour, behind `system.manage_settings`.
         * Uploads are POST because a browser cannot send a file with PUT.
         */
        // Queues, workers, scheduler and failed jobs, live (Admin → System health).
        Route::get('system-health', [SystemHealthController::class, 'index'])->name('system-health.index');

        /*
         * Banij's legal company details, printed on every invoice and receipt:
         * legal and trading names, office contact lines, VAT BIN, TIN and trade
         * licence. Same permission as Branding (`system.manage_settings`).
         */
        Route::get('settings/company', [CompanyProfileController::class, 'edit'])->name('company-profile.edit');
        Route::put('settings/company', [CompanyProfileController::class, 'update'])->name('company-profile.update');

        Route::get('settings/branding', [BrandingController::class, 'edit'])->name('branding.edit');
        Route::put('settings/branding/accent', [BrandingController::class, 'updateAccent'])
            ->name('branding.accent.update');
        Route::delete('settings/branding/accent', [BrandingController::class, 'destroyAccent'])
            ->name('branding.accent.destroy');
        Route::put('settings/branding/button', [BrandingController::class, 'updateButton'])
            ->name('branding.button.update');
        Route::delete('settings/branding/button', [BrandingController::class, 'destroyButton'])
            ->name('branding.button.destroy');
        Route::put('settings/branding/nav', [BrandingController::class, 'updateNav'])
            ->name('branding.nav.update');
        Route::delete('settings/branding/nav', [BrandingController::class, 'destroyNav'])
            ->name('branding.nav.destroy');
        Route::put('settings/branding/background', [BrandingController::class, 'updateBackground'])
            ->name('branding.background.update');
        Route::delete('settings/branding/background', [BrandingController::class, 'destroyBackground'])
            ->name('branding.background.destroy');
        Route::post('settings/branding/{asset}', [BrandingController::class, 'update'])
            ->whereIn('asset', ['logo', 'favicon'])
            ->name('branding.update');
        Route::delete('settings/branding/{asset}', [BrandingController::class, 'destroy'])
            ->whereIn('asset', ['logo', 'favicon'])
            ->name('branding.destroy');

        /*
         * Account wallets and their ledgers (§23, §33.7, P2-8).
         *
         * Read-only behind `wallet.view`, and the same figures the account
         * holder sees on their own screen — so the two sides of a support call
         * are not looking at different money.
         */
        /*
         * What accounts are required to deposit and keep (§24.1, P2-11, P2-12).
         *
         * Separate from the wallets themselves, and behind a different
         * permission: reading what a business holds and deciding what every
         * business must hold are different jobs.
         */
        Route::get('deposit-rules', [DepositRuleController::class, 'index'])
            ->name('deposit-rules.index');
        Route::post('deposit-rules', [DepositRuleController::class, 'store'])
            ->name('deposit-rules.store');
        Route::post('deposit-rules/{rule}/close', [DepositRuleController::class, 'close'])
            ->name('deposit-rules.close');

        /*
         * Platform-default withdrawal limits, and a per-owner override on
         * either side (§27, D25) -- gated on `withdrawal.manage_settings`,
         * which no seeded role holds today by design (WithdrawalApprover
         * holds every other withdrawal permission but deliberately not this
         * one); reachable by Super Admin until an administrator decides who
         * else should hold it.
         */
        Route::get('withdrawal-limits', [WithdrawalLimitsController::class, 'index'])
            ->name('withdrawal-limits.index');
        Route::put('withdrawal-limits/account', [WithdrawalLimitsController::class, 'updateAccountDefault'])
            ->name('withdrawal-limits.account.update');
        Route::put('withdrawal-limits/vendor', [WithdrawalLimitsController::class, 'updateSupplierDefault'])
            ->name('withdrawal-limits.supplier.update');
        Route::post('withdrawal-limits/account/override', [WithdrawalLimitsController::class, 'updateAccountOverride'])
            ->name('withdrawal-limits.account.override');
        Route::post('withdrawal-limits/vendor/override', [WithdrawalLimitsController::class, 'updateSupplierOverride'])
            ->name('withdrawal-limits.supplier.override');

        Route::get('wallets', [AdminWalletController::class, 'index'])
            ->name('wallets.index');
        Route::get('wallets/{wallet}', [AdminWalletController::class, 'show'])
            ->name('wallets.show');
        Route::get('wallets/{wallet}/statement.csv', [AdminWalletController::class, 'export'])
            ->name('wallets.download');
        Route::get('wallets/{wallet}/transactions/{transaction}', [AdminWalletController::class, 'transaction'])
            ->name('wallets.transactions.show');

        /*
         * The two operations where a person, rather than an event, decides a
         * balance should change (§23.2, §32.2).
         *
         * Behind a freshly confirmed password on top of the panel's two-factor
         * requirement: a session left open on a shared desk must not be able to
         * post money. Each also carries its own permission and a mandatory
         * reason, and neither edits anything — both write new entries.
         */
        /*
         * Confirmed money that never reached the wallet it was paid into
         * (P2-19). Behind the adjustment permission, because moving money into a
         * wallet by hand is an adjustment in everything but name — and
         * idempotent on the payment's reference, so pressing it twice cannot pay
         * anybody twice.
         */
        Route::post('payments/{payment}/wallet-credit', [WalletCreditRetryController::class, 'store'])
            ->middleware(RequirePassword::class)
            ->name('payments.wallet-credit');

        /*
         * Marking a payment paid by hand when the gateway's confirmation never
         * landed. Behind `payment.settle_manually`, a freshly confirmed password,
         * two-factor and a reason; the gateway is asked first and the override is
         * an explicit, audited choice.
         */
        Route::post('payments/{payment}/manual-settlement', [PaymentManualSettlementController::class, 'store'])
            ->middleware(RequirePassword::class)
            ->name('payments.manual-settlement');

        /*
         * Sending an approved refund to the gateway (§26.3, P2-31).
         *
         * Separate from approving it: D17 makes the refund a decision, and this
         * is the moment that decision becomes money leaving the platform.
         * Behind the reversal permission rather than the payment one, because
         * looking at a payment and undoing it are different jobs.
         */
        Route::post('refunds/{refund}/process', [PaymentRefundController::class, 'store'])
            ->middleware(RequirePassword::class)
            ->name('refunds.process');

        Route::post('wallets/{wallet}/adjustments', [WalletAdjustmentController::class, 'store'])
            ->middleware(RequirePassword::class)
            ->name('wallets.adjustments.store');
        Route::post('wallets/{wallet}/transactions/{transaction}/reversal', [WalletAdjustmentController::class, 'reverse'])
            ->middleware(RequirePassword::class)
            ->name('wallets.reversals.store');

        // Platform credit into withdrawable money (D-new): its own permission.
        Route::post('wallets/{wallet}/conversions', [WalletConversionController::class, 'store'])
            ->middleware(RequirePassword::class)
            ->name('wallets.conversions.store');

        // The same two jobs on a Supplier's wallet: a manual top-up (or taking
        // money back), and converting platform credit to withdrawable money.
        Route::post('vendor-wallets/{wallet}/adjustments', [SupplierWalletAdjustmentController::class, 'adjust'])
            ->middleware(RequirePassword::class)
            ->name('supplier-wallets.adjustments.store');
        Route::post('vendor-wallets/{wallet}/conversions', [SupplierWalletAdjustmentController::class, 'convert'])
            ->middleware(RequirePassword::class)
            ->name('supplier-wallets.conversions.store');

        // Client/Partner withdrawals (§27).
        Route::get('account-withdrawals', [AccountWithdrawalController::class, 'index'])->name('account-withdrawals.index');
        Route::get('account-withdrawals/{withdrawal}', [AccountWithdrawalController::class, 'show'])->name('account-withdrawals.show');
        // The full account to transfer to: staff who pay, while it is being paid; each look audited.
        Route::get('account-withdrawals/{withdrawal}/payout-details', [AccountWithdrawalController::class, 'payoutDetails'])
            ->middleware('throttle:30,1')
            ->name('account-withdrawals.payout-details');
        Route::post('account-withdrawals/{withdrawal}/approve', [AccountWithdrawalController::class, 'approve'])->name('account-withdrawals.approve');
        Route::post('account-withdrawals/{withdrawal}/reject', [AccountWithdrawalController::class, 'reject'])->name('account-withdrawals.reject');
        Route::post('account-withdrawals/{withdrawal}/process', [AccountWithdrawalController::class, 'process'])->name('account-withdrawals.process');
        Route::post('account-withdrawals/{withdrawal}/paid', [AccountWithdrawalController::class, 'markPaid'])
            ->middleware(RequirePassword::class)
            ->name('account-withdrawals.paid');
        Route::post('account-withdrawals/{withdrawal}/failed', [AccountWithdrawalController::class, 'markFailed'])->name('account-withdrawals.failed');

        /*
         * Giving an account a package without a sale (§8.3, P1-40).
         *
         * Keyed on the account, because the business being given something is
         * the subject. Guarded by the **package** policy: writing a plan and
         * handing one out are different decisions.
         */
        Route::post('accounts/{account}/package', PackageAssignmentController::class)
            ->name('accounts.assign-package');

        Route::post('identities/{user}/lock', [IdentityAccessController::class, 'lock'])
            ->name('identities.lock');
        Route::delete('identities/{user}/lock', [IdentityAccessController::class, 'unlock'])
            ->name('identities.unlock');

        /*
         * The package catalogue (§8.1).
         *
         * Archived packages stay listed: a subscription, a payment and an
         * invoice all name the package they were for, so a catalogue that drops
         * retired plans makes "which plan were they on" unanswerable.
         */
        Route::get('packages', [PackageController::class, 'index'])->name('packages.index');
        Route::post('packages', [PackageController::class, 'store'])->name('packages.store');
        Route::patch('packages/{package}', [PackageController::class, 'update'])->name('packages.update');
        Route::patch('packages/{package}/active', [PackageController::class, 'setActive'])
            ->name('packages.active');
        Route::post('packages/{package}/archive', [PackageController::class, 'archive'])
            ->name('packages.archive');

        /*
         * The central product catalogue (§11, §12).
         *
         * Every one of these is a platform privilege. §12 is explicit that a
         * regular user cannot create a product, a category, a brand or a
         * variation, and a business account holds no platform permission at
         * all — so a partner reaching any of these meets a 403, not a screen
         * with its buttons hidden.
         */
        Route::get('catalog/categories', [CategoryController::class, 'index'])
            ->name('catalog.categories.index');
        Route::post('catalog/categories', [CategoryController::class, 'store'])
            ->name('catalog.categories.store');
        // A branch's whole order in one request (§11.3).
        Route::post('catalog/categories/reorder', [CategoryController::class, 'reorder'])
            ->name('catalog.categories.reorder');
        Route::patch('catalog/categories/{category}', [CategoryController::class, 'update'])
            ->name('catalog.categories.update');
        /*
         * Switching a range off takes it and its subcategories off every
         * partner storefront, so it is its own endpoint rather than a field
         * somebody flips while correcting a typo (§11.3).
         */
        Route::patch('catalog/categories/{category}/active', [CategoryController::class, 'toggle'])
            ->name('catalog.categories.active');
        Route::delete('catalog/categories/{category}', [CategoryController::class, 'destroy'])
            ->name('catalog.categories.destroy');
        Route::delete('catalog/categories/{category}/purge', [CategoryController::class, 'purge'])
            ->name('catalog.categories.purge');

        /*
         * Brands (§11.3). The same shape as categories without the tree. The
         * update route is PATCH, and the form reaches it as a POST carrying
         * `_method`, because a browser cannot send a file with PATCH.
         */
        Route::get('catalog/brands', [BrandController::class, 'index'])
            ->name('catalog.brands.index');
        Route::post('catalog/brands', [BrandController::class, 'store'])
            ->name('catalog.brands.store');
        Route::patch('catalog/brands/{brand}', [BrandController::class, 'update'])
            ->name('catalog.brands.update');
        Route::patch('catalog/brands/{brand}/active', [BrandController::class, 'toggle'])
            ->name('catalog.brands.active');
        Route::patch('catalog/brands/{brand}/position', [BrandController::class, 'move'])
            ->name('catalog.brands.position');
        Route::delete('catalog/brands/{brand}', [BrandController::class, 'destroy'])
            ->name('catalog.brands.destroy');

        /*
         * Central products (§11.1, §12). The editor is a page of its own, and
         * every write behind it is a platform privilege a partner never holds.
         */
        Route::get('catalog/products', [ProductController::class, 'index'])
            ->name('catalog.products.index');
        Route::get('catalog/products/create', [ProductController::class, 'create'])
            ->name('catalog.products.create');
        Route::post('catalog/products', [ProductController::class, 'store'])
            ->name('catalog.products.store');

        // One change to many products, each checked and reported on its own (§11.2).
        Route::post('catalog/products/bulk', ProductBulkController::class)
            ->name('catalog.products.bulk');

        // Server-side answer for the pricing form's live preview; writes nothing.
        Route::post('catalog/products/price-preview', [ProductController::class, 'pricePreview'])
            ->name('catalog.products.price-preview');
        Route::get('catalog/products/{product}/edit', [ProductController::class, 'edit'])
            ->name('catalog.products.edit');
        Route::patch('catalog/products/{product}', [ProductController::class, 'update'])
            ->name('catalog.products.update');
        Route::delete('catalog/products/{product}', [ProductController::class, 'destroy'])
            ->name('catalog.products.destroy');
        Route::get('catalog/products/{product}/barcode', [ProductController::class, 'barcode'])
            ->name('catalog.products.barcode');
        // A new draft copied from this one (D66).
        Route::post('catalog/products/{product}/duplicate', [ProductController::class, 'duplicate'])
            ->name('catalog.products.duplicate');

        /*
         * Trash (urgent product-management fix). Reversible until Permanent
         * Delete confirms nothing real ever used the product — see
         * ProductTrashController and ManageProducts::assertPermanentlyDeletable().
         */
        Route::get('catalog/products/trash', [ProductTrashController::class, 'index'])
            ->name('catalog.products.trash.index');
        Route::post('catalog/products/trash/{product}/restore', [ProductTrashController::class, 'restore'])
            ->name('catalog.products.trash.restore');
        Route::delete('catalog/products/trash/{product}', [ProductTrashController::class, 'destroy'])
            ->name('catalog.products.trash.destroy');

        // Super Admin only: erase a trashed Product that history refers to.
        Route::get('catalog/products/trash/{product}/force-delete', [ProductTrashController::class, 'forceDeleteImpact'])
            ->name('catalog.products.trash.force-delete.impact');
        Route::delete('catalog/products/trash/{product}/force-delete', [ProductTrashController::class, 'forceDestroy'])
            ->name('catalog.products.trash.force-delete');

        /*
         * The Content Library: content written once and released to chosen
         * Products. `content_library.view` to read, `.create` to release,
         * `.edit` to change, `.delete` to take down.
         */
        Route::get('content-library', [ContentLibraryController::class, 'index'])
            ->name('content-library.index');
        Route::get('content-library/create', [ContentLibraryController::class, 'create'])
            ->name('content-library.create');
        Route::post('content-library', [ContentLibraryController::class, 'store'])
            ->name('content-library.store');
        Route::post('content-library/uploads', [ContentLibraryController::class, 'upload'])
            ->name('content-library.uploads.store');
        Route::get('content-library/products', [ContentLibraryController::class, 'products'])
            ->name('content-library.products');
        Route::get('content-library/{item}/edit', [ContentLibraryController::class, 'edit'])
            ->name('content-library.edit');
        Route::patch('content-library/{item}', [ContentLibraryController::class, 'update'])
            ->name('content-library.update');
        Route::delete('content-library/{item}', [ContentLibraryController::class, 'destroy'])
            ->name('content-library.destroy');

        /*
         * The Learning Center (decided 2026-12-14): learning videos for every
         * Partner. `learning_center.view` to read, `.create` and `.edit` for
         * videos and categories, `.publish` to publish, schedule, unpublish or
         * archive, `.delete` to delete.
         */
        Route::get('learning-center/videos', [LearningVideoController::class, 'index'])->name('learning-center.videos.index');
        Route::get('learning-center/videos/create', [LearningVideoController::class, 'create'])->name('learning-center.videos.create');
        Route::get('learning-center/videos/metadata', [LearningVideoController::class, 'metadata'])->name('learning-center.videos.metadata');
        Route::post('learning-center/videos', [LearningVideoController::class, 'store'])->name('learning-center.videos.store');
        Route::get('learning-center/videos/{video}/edit', [LearningVideoController::class, 'edit'])->name('learning-center.videos.edit');
        Route::patch('learning-center/videos/{video}', [LearningVideoController::class, 'update'])->name('learning-center.videos.update');
        Route::post('learning-center/videos/{video}/status', [LearningVideoController::class, 'status'])->name('learning-center.videos.status');
        Route::delete('learning-center/videos/{video}', [LearningVideoController::class, 'destroy'])->name('learning-center.videos.destroy');
        Route::get('learning-center/categories', [LearningCategoryController::class, 'index'])->name('learning-center.categories.index');
        Route::post('learning-center/categories', [LearningCategoryController::class, 'store'])->name('learning-center.categories.store');
        Route::patch('learning-center/categories/{category}', [LearningCategoryController::class, 'update'])->name('learning-center.categories.update');
        Route::post('learning-center/categories/{category}/move', [LearningCategoryController::class, 'move'])->name('learning-center.categories.move');
        Route::post('learning-center/categories/{category}/toggle', [LearningCategoryController::class, 'toggle'])->name('learning-center.categories.toggle');
        Route::delete('learning-center/categories/{category}', [LearningCategoryController::class, 'destroy'])->name('learning-center.categories.destroy');
        Route::get('learning-center/analytics', [LearningAnalyticsController::class, 'index'])->name('learning-center.analytics');

        // Every Product, page by page, for the right-hand Product pickers.
        Route::get('catalog/product-browse', [ProductBrowseController::class, 'index'])
            ->name('catalog.product-browse');

        /*
         * Product suppliers: which Suppliers actually have which Product. Seen
         * with `product_supplier.view`, assigned with `.create`, removed with
         * `.edit`. Carries no price.
         */
        Route::get('product-vendors/vendors', [ProductSupplierController::class, 'browse'])
            ->name('product-suppliers.suppliers');
        Route::post('product-vendors', [ProductSupplierController::class, 'store'])
            ->name('product-suppliers.store');
        Route::patch('product-vendors/{offer}/price', [ProductSupplierController::class, 'updatePrice'])
            ->name('product-suppliers.price.update');

        /*
         * Variations, always addressed through their product (§11.1, §12), and
         * the shared attributes they are built from.
         */
        Route::post('catalog/products/{product}/variants', [ProductVariantController::class, 'store'])
            ->name('catalog.products.variants.store');
        Route::post('catalog/products/{product}/variants/generate', [ProductVariantController::class, 'generate'])
            ->name('catalog.products.variants.generate');
        Route::patch('catalog/products/{product}/variants/{variant}', [ProductVariantController::class, 'update'])
            ->name('catalog.products.variants.update');
        Route::delete('catalog/products/{product}/variants/{variant}', [ProductVariantController::class, 'destroy'])
            ->name('catalog.products.variants.destroy');

        /*
         * The lifecycle (§11.2). One endpoint whose permission depends on the
         * move: publishing, archiving and taking off sale are separate
         * privileges, checked by the controller and again by the action.
         */
        Route::patch('catalog/products/{product}/status', [ProductStatusController::class, 'update'])
            ->name('catalog.products.status.update');

        // What a product recommends, and whether it is featured (§11.1).
        Route::put('catalog/products/{product}/related', [ProductMerchandisingController::class, 'related'])
            ->name('catalog.products.related.update');
        Route::patch('catalog/products/{product}/featured', [ProductMerchandisingController::class, 'featured'])
            ->name('catalog.products.featured.update');

        // Dropshipping and wholesale, one channel per request (§11.1).
        Route::patch('catalog/products/{product}/channels/{channel}', [ProductChannelController::class, 'update'])
            ->whereIn('channel', ['dropshipping', 'wholesale'])
            ->name('catalog.products.channels.update');

        // Which packages and accounts may see a product, as one decision (§11.1, §12).
        Route::put('catalog/products/{product}/eligibility', [ProductEligibilityController::class, 'update'])
            ->name('catalog.products.eligibility.update');

        // Quantity pricing, replaced as a whole table per scope (§11.1).
        Route::put('catalog/products/{product}/price-tiers', [ProductPriceTierController::class, 'update'])
            ->name('catalog.products.price-tiers.update');

        // Images and videos, addressed through their product (§11.1).
        Route::post('catalog/products/{product}/media', [ProductMediaController::class, 'store'])
            ->name('catalog.products.media.store');
        Route::post('catalog/products/{product}/media/reorder', [ProductMediaController::class, 'reorder'])
            ->name('catalog.products.media.reorder');
        Route::patch('catalog/products/{product}/media/{media}', [ProductMediaController::class, 'update'])
            ->name('catalog.products.media.update');
        Route::delete('catalog/products/{product}/media/{media}', [ProductMediaController::class, 'destroy'])
            ->name('catalog.products.media.destroy');

        // Updates an administrator publishes against a product, for every partner to read.
        Route::post('catalog/products/{product}/content', [ProductContentController::class, 'store'])
            ->name('catalog.products.content.store');
        Route::delete('catalog/products/{product}/content/{content}', [ProductContentController::class, 'destroy'])
            ->name('catalog.products.content.destroy');

        Route::get('catalog/attributes', [ProductAttributeController::class, 'index'])
            ->name('catalog.attributes.index');
        Route::post('catalog/attributes', [ProductAttributeController::class, 'store'])
            ->name('catalog.attributes.store');
        Route::patch('catalog/attributes/{attribute}', [ProductAttributeController::class, 'update'])
            ->name('catalog.attributes.update');
        Route::delete('catalog/attributes/{attribute}', [ProductAttributeController::class, 'destroy'])
            ->name('catalog.attributes.destroy');
        Route::post('catalog/attributes/{attribute}/values', [ProductAttributeController::class, 'storeValue'])
            ->name('catalog.attributes.values.store');
        Route::patch('catalog/attribute-values/{value}', [ProductAttributeController::class, 'updateValue'])
            ->name('catalog.attribute-values.update');
        Route::delete('catalog/attribute-values/{value}', [ProductAttributeController::class, 'destroyValue'])
            ->name('catalog.attribute-values.destroy');

        /*
         * Central stock (§19). Reading is `inventory.view`; holding stock and
         * changing it by hand is `inventory.edit`. A partner holds neither, and
         * the Gate refuses them even if handed one (§19).
         */
        Route::get('inventory/stock', [StockController::class, 'index'])
            ->name('inventory.stock.index');
        Route::post('inventory/stock', [StockController::class, 'store'])
            ->name('inventory.stock.store');
        Route::get('inventory/stock/{item}', [StockController::class, 'show'])
            ->name('inventory.stock.show');
        // Only for a row never used; one with a history is part of the ledger.
        Route::delete('inventory/stock/{item}', [StockController::class, 'destroy'])
            ->name('inventory.stock.destroy');
        Route::post('inventory/stock/{item}/adjustments', [StockAdjustmentController::class, 'store'])
            ->name('inventory.stock.adjustments.store');
        // When a SKU in a warehouse counts as running low (P3-29).
        Route::patch('inventory/stock/{item}/threshold', [StockController::class, 'threshold'])
            ->name('inventory.stock.threshold');

        // What every website is told about stock (§19.1, contract §5.2).
        Route::get('inventory/availability', [AvailabilityController::class, 'index'])
            ->name('inventory.availability.index');

        /*
         * Orders (§18.4, §18.5). Reading every order is `order.view`; cancelling
         * one nobody has paid for is `order.edit`, with a reason, audited.
         */
        // Every order that did not reach its customer (D56). Before `orders/{order}`.
        Route::get('orders/undelivered', [UndeliveredOrderController::class, 'index'])
            ->name('orders.undelivered.index');
        // Store Orders, platform-wide: one named action per step, never a chosen status.
        Route::get('store-orders', [AdminStoreOrderController::class, 'index'])->name('store-orders.index');
        Route::get('store-orders/{order}', [AdminStoreOrderController::class, 'show'])->name('store-orders.show');
        Route::post('store-orders/{order}/actions/{action}', [AdminStoreOrderController::class, 'advance'])->name('store-orders.advance');
        Route::post('store-orders/{order}/cancellation', [AdminStoreOrderController::class, 'cancel'])->name('store-orders.cancel');
        Route::get('orders', [OrderController::class, 'index'])
            ->name('orders.index');
        // Each list at its own address (D68); the older ?section= moves there.
        Route::get('orders/storefront', [OrderController::class, 'index'])->defaults('section', 'store')->name('orders.storefront');
        Route::get('orders/wholesale', [OrderController::class, 'index'])->defaults('section', 'wholesale')->name('orders.wholesale');
        /*
         * Many orders at once (§18.4): the same named step for each, checked
         * one by one; their invoices and shipping labels, printed and noted.
         */
        Route::post('orders/bulk/steps', [OrderBulkController::class, 'advance'])
            ->middleware('throttle:20,1')
            ->name('orders.bulk.steps');
        // Orders left in Processing or Packed with no parcel: booked with the default courier.
        Route::post('orders/bulk/booking', [OrderBulkController::class, 'book'])
            ->middleware('throttle:20,1')
            ->name('orders.bulk.book');
        // One delivery outcome for many orders at once (D60).
        Route::post('orders/bulk/delivery', [OrderBulkController::class, 'delivery'])
            ->middleware('throttle:20,1')
            ->name('orders.bulk.delivery');
        Route::get('orders/print/invoices', [OrderBulkController::class, 'invoices'])
            ->name('orders.invoices.print');
        Route::post('orders/bulk/labels', [OrderBulkController::class, 'prepareLabels'])
            ->middleware('throttle:20,1')
            ->name('orders.bulk.labels');
        Route::get('orders/print/labels', [OrderBulkController::class, 'labels'])
            ->name('orders.labels.print');
        // The list's search box as a scanner: an exact code opens its order.
        Route::get('orders/lookup', OrderLookupController::class)
            ->middleware('throttle:240,1')
            ->name('orders.lookup');
        Route::get('orders/{order}', [OrderController::class, 'show'])
            ->name('orders.show');
        // The list's side drawer: one order, as JSON, without leaving the list.
        Route::get('orders/{order}/quick-view', [OrderController::class, 'quickView'])
            ->name('orders.quick-view');
        // Staff notes on an order (P6-7): append-only.
        Route::post('orders/{order}/notes', [OrderNoteController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('orders.notes.store');
        Route::post('orders/{order}/cancellation', [OrderController::class, 'cancel'])
            ->name('orders.cancellation.store');
        // Stop an order and let it go on, or take back a cancellation: back to the step it was at (D50).
        Route::post('orders/{order}/hold', [OrderHoldController::class, 'hold'])
            ->middleware('throttle:30,1')
            ->name('orders.hold');
        Route::post('orders/{order}/hold/release', [OrderHoldController::class, 'release'])
            ->middleware('throttle:30,1')
            ->name('orders.hold.release');
        Route::post('orders/{order}/reinstatement', [OrderHoldController::class, 'reinstate'])
            ->middleware('throttle:30,1')
            ->name('orders.reinstate');

        /*
         * Order revisions (D38): correcting an order only through an applied,
         * append-only revision. Each part answers to its own `order.*`
         * permission, checked in the action; a reason is always required
         * (config/reasons.php).
         */
        Route::post('orders/{order}/revisions/details', [OrderRevisionController::class, 'details'])
            ->middleware('throttle:20,1')
            ->name('orders.revisions.details');
        // The Order Details editor: one save for every tab, and its preview —
        // named outside `revisions.*`, which demands a reason a preview need not have.
        Route::post('orders/{order}/revisions/amendment', [OrderRevisionController::class, 'amend'])
            ->middleware('throttle:20,1')
            ->name('orders.revisions.amend');
        Route::post('orders/{order}/amendment-preview', [OrderRevisionController::class, 'preview'])
            ->middleware('throttle:120,1')
            ->name('orders.amendment-preview');
        // The Edit order product picker: what the order's storefront sells, with photos.
        Route::get('orders/{order}/amendment-products', [OrderRevisionController::class, 'products'])
            ->middleware('throttle:120,1')
            ->name('orders.amendment-products');

        /*
         * Staff source allocation (§5-§8 of the allocation batch, D25).
         * Reading candidates and confirming one both answer to `order.edit`
         * (OrderPolicy::transition) — the same ability cancellation already
         * requires, and the same Gate::before that keeps a business identity
         * out of every `order.*` ability keeps this staff-only.
         */
        Route::get('orders/{order}/lines/{item}/sources', [OrderController::class, 'allocationCandidates'])
            ->name('orders.lines.sources');
        Route::get('orders/{order}/lines/{item}/sources/search', [OrderController::class, 'searchAllocationSources'])
            ->name('orders.lines.sources.search');
        Route::post('orders/{order}/lines/{item}/allocation', [OrderController::class, 'allocate'])
            ->name('orders.lines.allocation.store');
        Route::post('orders/{order}/lines/{item}/fulfilment-commitments/{commitment}/advance', [OrderController::class, 'advanceFulfilmentCommitment'])
            ->name('orders.lines.fulfilment-commitments.advance');

        /*
         * The cash actually collected for a Non-Conditional line's COD
         * delivery (D-new) — the authoritative event the reseller-earning
         * eligibility gate waits on, alongside `Delivered`. `order.edit`,
         * the same ability every other staff mutation on an order requires.
         */
        Route::post('orders/{order}/lines/{item}/cod-collection', [OrderController::class, 'recordCodCollection'])
            ->name('orders.lines.cod-collection.store');

        /*
         * The order's own fulfilment/delivery/courier lifecycle (§18, §20,
         * §21) — three independent axes beside the order's own status, each
         * its own guarded transition map.
         */
        // One named step at a time, for every order that is not a storefront order (D48).
        Route::post('orders/{order}/steps/{action}', [OrderController::class, 'advanceStep'])
            ->name('orders.steps.advance');
        Route::post('orders/{order}/fulfilment-status/advance', [OrderController::class, 'advanceFulfilmentStatus'])
            ->name('orders.fulfilment-status.advance');
        Route::post('orders/{order}/delivery-status/advance', [OrderController::class, 'advanceDeliveryStatus'])
            ->name('orders.delivery-status.advance');
        Route::post('orders/{order}/courier-status/advance', [OrderController::class, 'advanceCourierStatus'])
            ->name('orders.courier-status.advance');

        // What actually happened to the parcel, confirmed by staff (D55): the
        // settlement preview, then the recorded outcome and the charges it raises.
        Route::post('orders/{order}/delivery-outcome/preview', [OrderDeliveryOutcomeController::class, 'preview'])
            ->name('orders.delivery-outcome.preview');
        Route::post('orders/{order}/delivery-outcome', [OrderDeliveryOutcomeController::class, 'store'])
            ->name('orders.delivery-outcome.store');
        // An undelivered order (D56): send it again, or refund the customer who asked.
        Route::post('orders/{order}/undelivered/resend', [OrderUndeliveredController::class, 'resend'])
            ->name('orders.undelivered.resend');
        Route::post('orders/{order}/undelivered/refund', [OrderUndeliveredController::class, 'refund'])
            ->name('orders.undelivered.refund');

        /*
         * The courier-neutral shipment domain (Advanced Order Management
         * batch, Commit 5; §21, D8). Creating one is reached from Order
         * Detail's own "Create shipment" dialog; the index/show pair are
         * their own screens under Shipments/Courier.
         */
        Route::get('shipments', [ShipmentController::class, 'index'])
            ->name('shipments.index');
        Route::get('shipments/{shipment}', [ShipmentController::class, 'show'])
            ->name('shipments.show');
        Route::post('orders/{order}/shipments', [ShipmentController::class, 'store'])
            ->name('orders.shipments.store');
        Route::post('shipments/{shipment}/status/advance', [ShipmentController::class, 'advanceStatus'])
            ->name('shipments.status.advance');
        // The courier's own references, read from its panel; never calls it.
        Route::post('shipments/{shipment}/courier-references', [ShipmentController::class, 'recordReferences'])
            ->name('shipments.courier-references.store');
        // Shipping labels: printed from the frozen snapshot; issuing and
        // correcting never call the courier.
        Route::get('shipments/{shipment}/label', [ShipmentLabelController::class, 'show'])
            ->name('shipments.label.show');
        Route::post('shipments/{shipment}/label', [ShipmentLabelController::class, 'store'])
            ->middleware('throttle:30,1')->name('shipments.label.store');
        Route::post('shipments/{shipment}/label/corrections', [ShipmentLabelController::class, 'reissue'])
            ->name('shipments.label.reissue');
        Route::get('shipment-labels/print', [ShipmentLabelController::class, 'batch'])
            ->name('shipment-labels.batch');

        /*
         * Steadfast booking. Every real call creates a live consignment, so the
         * throttle is a second line behind the one-live-attempt-per-order rule.
         * Reconciling settles an uncertain booking without booking again.
         */
        Route::post('orders/{order}/steadfast-booking', [SteadfastBookingController::class, 'store'])
            ->middleware('throttle:10,1')->name('orders.steadfast-booking.store');
        // "Book courier": the default courier chosen under Settings → Couriers.
        Route::post('orders/{order}/courier-booking', [CourierBookingController::class, 'store'])
            ->middleware('throttle:10,1')->name('orders.courier-booking.store');
        Route::post('courier/booking-attempts/{attempt}/reconcile', [SteadfastBookingController::class, 'reconcile'])
            ->middleware('throttle:20,1')->name('courier.booking-attempts.reconcile');
        Route::post('courier/booking-attempts/{attempt}/not-booked', [SteadfastBookingController::class, 'markNotBooked'])
            ->name('courier.booking-attempts.not-booked');
        // "Check courier status now": asks Steadfast about one parcel.
        Route::post('shipments/{shipment}/steadfast-sync', [SteadfastBookingController::class, 'sync'])
            ->middleware('throttle:20,1')->name('shipments.steadfast-sync');

        /*
         * Delivery-charge configuration (beta-critical batch, Commit 2) --
         * its own `delivery_settings.*` permissions, never a courier or
         * order ability.
         */
        /*
         * Fraud protection (D47): risky orders, the lists, the checks, the courier
         * services asked about customers, and each website's SMS code.
         */
        Route::get('fraud-protection', [FraudProtectionController::class, 'index'])->name('fraud-protection.index');
        Route::put('fraud-protection/settings', [FraudProtectionController::class, 'update'])->name('fraud-protection.settings.update');
        Route::put('fraud-protection/rules', [FraudProtectionController::class, 'updateRules'])->name('fraud-protection.rules.update');
        Route::put('fraud-protection/couriers/{provider}', [FraudProtectionController::class, 'updateCourier'])->name('fraud-protection.couriers.update');
        Route::post('fraud-protection/couriers/{provider}/test', [FraudProtectionController::class, 'testCourier'])
            ->middleware('throttle:6,1')
            ->name('fraud-protection.couriers.test');
        Route::post('fraud-protection/entries', [FraudProtectionController::class, 'storeEntry'])->name('fraud-protection.entries.store');
        Route::delete('fraud-protection/entries/{entry}', [FraudProtectionController::class, 'destroyEntry'])->name('fraud-protection.entries.destroy');
        Route::put('fraud-protection/websites/{website}', [FraudProtectionController::class, 'updateWebsite'])->name('fraud-protection.websites.update');

        // A customer's history, opened from their order (D47).
        Route::get('orders/{order}/customer-history', [AdminCustomerHistoryController::class, 'show'])->name('orders.customer-history.show');
        Route::post('orders/{order}/customer-history/check', [AdminCustomerHistoryController::class, 'check'])->name('orders.customer-history.check');
        Route::post('orders/{order}/customer-history/list', [AdminCustomerHistoryController::class, 'list'])->name('orders.customer-history.list');
        Route::post('orders/{order}/customer-history/hold', [AdminCustomerHistoryController::class, 'hold'])->name('orders.customer-history.hold');
        Route::post('orders/{order}/customer-history/release', [AdminCustomerHistoryController::class, 'release'])->name('orders.customer-history.release');
        Route::post('orders/{order}/customer-history/reject', [AdminCustomerHistoryController::class, 'reject'])->name('orders.customer-history.reject');

        Route::get('delivery-settings', [DeliverySettingsController::class, 'index'])
            ->name('delivery-settings.index');
        Route::patch('delivery-settings', [DeliverySettingsController::class, 'update'])
            ->name('delivery-settings.update');
        Route::post('delivery-settings/rules', [DeliverySettingsController::class, 'storeRule'])
            ->name('delivery-settings.rules.store');
        Route::post('delivery-settings/rules/{rule}/close', [DeliverySettingsController::class, 'closeRule'])
            ->name('delivery-settings.rules.close');

        // Which delivery zone every district and area is in (D46).
        Route::get('delivery-settings/areas', [DeliveryZoneController::class, 'areas'])
            ->name('delivery-zones.areas');
        Route::post('delivery-settings/areas', [DeliveryZoneController::class, 'store'])
            ->name('delivery-zones.areas.store');
        Route::post('delivery-settings/areas/zone', [DeliveryZoneController::class, 'zoneAreas'])
            ->name('delivery-zones.areas.zone');
        Route::post('delivery-settings/areas/accept', [DeliveryZoneController::class, 'accept'])
            ->name('delivery-zones.areas.accept');
        Route::patch('delivery-settings/areas/{area}', [DeliveryZoneController::class, 'update'])
            ->whereNumber('area')->name('delivery-zones.areas.update');
        Route::post('delivery-settings/districts/zone', [DeliveryZoneController::class, 'zoneDistricts'])
            ->name('delivery-zones.districts.zone');

        /*
         * The customer delivery charge of each zone (D37, D46), the extra per
         * kilogram and the flat wholesale charge: shown on Delivery settings,
         * saved here under the billing permission Admin → Billing already uses
         * for the same rows. The old page sends people to Delivery settings.
         */
        Route::get('delivery-charges', [DeliveryChargeController::class, 'index'])
            ->name('delivery-charges.index');
        Route::post('delivery-charges', [DeliveryChargeController::class, 'store'])
            ->name('delivery-charges.store');
        Route::patch('delivery-charges/weight', [DeliveryChargeController::class, 'weight'])
            ->name('delivery-charges.weight');
        Route::delete('delivery-charges/{rule}', [DeliveryChargeController::class, 'destroy'])
            ->name('delivery-charges.destroy');

        /*
         * Product Sourcing Groups: legacy. Same Product links
         * (`catalog/products/{product}/links`) now decide which Products can
         * fulfil one another's orders; groups are kept as history only and
         * no longer affect allocation. Staff-only, behind `sourcing_group.*`.
         */
        Route::get('sourcing-groups', [SourcingGroupController::class, 'index'])
            ->name('sourcing-groups.index');
        Route::post('sourcing-groups', [SourcingGroupController::class, 'store'])
            ->name('sourcing-groups.store');
        Route::get('sourcing-groups/{group}', [SourcingGroupController::class, 'show'])
            ->name('sourcing-groups.show');
        Route::patch('sourcing-groups/{group}', [SourcingGroupController::class, 'update'])
            ->name('sourcing-groups.update');
        Route::post('sourcing-groups/{group}/toggle', [SourcingGroupController::class, 'toggle'])
            ->name('sourcing-groups.toggle');
        Route::post('sourcing-groups/{group}/products', [SourcingGroupController::class, 'addProduct'])
            ->name('sourcing-groups.products.store');
        Route::delete('sourcing-groups/{group}/products/{product}', [SourcingGroupController::class, 'removeProduct'])
            ->name('sourcing-groups.products.destroy');
        Route::post('sourcing-groups/{group}/mappings', [SourcingGroupController::class, 'mapVariant'])
            ->name('sourcing-groups.mappings.store');
        Route::delete('sourcing-groups/{group}/mappings/{mapping}', [SourcingGroupController::class, 'unmapVariant'])
            ->name('sourcing-groups.mappings.destroy');

        /*
         * Settings -> Storage: Cloudflare R2 (beta-critical batch, Commit 3).
         * Saving credentials and switching R2 on both sit behind a freshly
         * confirmed password, same as sending a refund -- holding an R2
         * secret is standing access, not a one-time transaction.
         */
        Route::get('storage-settings', [StorageSettingsController::class, 'index'])
            ->name('storage-settings.index');
        Route::patch('storage-settings', [StorageSettingsController::class, 'update'])
            ->middleware(RequirePassword::class)
            ->name('storage-settings.update');
        Route::put('storage-settings/enabled', [StorageSettingsController::class, 'enable'])
            ->middleware(RequirePassword::class)
            ->name('storage-settings.enable');
        Route::post('storage-settings/test-connection', [StorageSettingsController::class, 'testConnection'])
            ->name('storage-settings.test-connection');

        /*
         * The returns desk (§18.2, §19.1, §26.3, P6-12). Each step asks for its
         * own permission — see OrderReturnController — and recording a refund
         * settled by hand sits behind a freshly confirmed password, as sending
         * one does.
         */
        /*
         * Returns, exchanges and damages in one workspace (D35). Each step is one
         * route, which runs one action; the action checks the permission and the
         * stage again, so the buttons the screen offers are never the boundary.
         */
        // Staff opening a return or an exchange on a Partner's order (D35, spec §6).
        Route::get('orders/{order}/cases/create', [OrderCaseRequestController::class, 'create'])->name('orders.cases.create');
        Route::get('orders/{order}/cases/products', [OrderCaseRequestController::class, 'replacementProducts'])
            ->middleware('throttle:60,1')
            ->name('orders.cases.products');
        Route::post('orders/{order}/cases/estimate', [OrderCaseRequestController::class, 'estimate'])
            ->middleware('throttle:60,1')
            ->name('orders.cases.estimate');
        Route::post('orders/{order}/cases', [OrderCaseRequestController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('orders.cases.store');
        // Partner support tickets: the queue, one conversation, and its settings.
        Route::get('support', [AdminSupportTicketController::class, 'index'])->name('support.index');
        Route::get('support/settings', [SupportSettingsController::class, 'index'])->name('support.settings.index');
        Route::post('support/settings/departments', [SupportSettingsController::class, 'storeDepartment'])->name('support.settings.departments.store');
        Route::put('support/settings/departments/{department}', [SupportSettingsController::class, 'updateDepartment'])->name('support.settings.departments.update');
        Route::put('support/settings/categories/{category}', [SupportSettingsController::class, 'updateCategory'])->name('support.settings.categories.update');
        Route::put('support/settings/notifications', [SupportSettingsController::class, 'updateNotifications'])->name('support.settings.notifications.update');
        Route::put('support/settings/assignment', [SupportSettingsController::class, 'updateAssignment'])->name('support.settings.assignment.update');
        Route::put('support/settings/signature', [SupportSettingsController::class, 'updateCompanySignature'])->name('support.settings.signature.update');
        Route::put('support/settings/agents/{agent}/signature', [SupportSettingsController::class, 'updateAgentSignature'])->name('support.settings.agents.signature.update');
        // Saved replies: sent again from the reply box with "/".
        Route::get('support/saved-replies', [SupportSavedReplyController::class, 'index'])->name('support.saved-replies.index');
        Route::post('support/saved-replies', [SupportSavedReplyController::class, 'store'])->name('support.saved-replies.store');
        Route::put('support/saved-replies/{reply}', [SupportSavedReplyController::class, 'update'])->name('support.saved-replies.update');
        Route::delete('support/saved-replies/{reply}', [SupportSavedReplyController::class, 'destroy'])->name('support.saved-replies.destroy');
        // An agent's own signature on the emails their replies send.
        Route::get('support/signature', [SupportSignatureController::class, 'edit'])->name('support.signature.edit');
        Route::put('support/signature', [SupportSignatureController::class, 'update'])->name('support.signature.update');
        Route::get('support/{ticket}', [AdminSupportTicketController::class, 'show'])->name('support.show');
        Route::post('support/{ticket}/replies', [AdminSupportTicketController::class, 'reply'])->name('support.replies.store');
        Route::put('support/{ticket}/status', [AdminSupportTicketController::class, 'status'])->name('support.status.update');
        Route::put('support/{ticket}/assignment', [AdminSupportTicketController::class, 'assign'])->name('support.assignment.update');
        Route::put('support/{ticket}/priority', [AdminSupportTicketController::class, 'priority'])->name('support.priority.update');
        Route::get('support/{ticket}/attachments/{attachment}', [AdminSupportTicketController::class, 'attachment'])->name('support.attachments.show');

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
            Route::post('evidence', [ReturnCaseActionController::class, 'addEvidence'])->name('evidence.store');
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
            Route::post('evidence', [DamageCaseActionController::class, 'addEvidence'])->name('evidence.store');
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

        /*
         * Stock reservations (contract §6.1.2). Reading is `inventory.view`;
         * overriding one and changing how long they last is `inventory.approve`.
         */
        Route::get('inventory/reservations', [ReservationController::class, 'index'])
            ->name('inventory.reservations.index');
        Route::put('inventory/reservations/windows', [ReservationController::class, 'windows'])
            ->name('inventory.reservations.windows');
        Route::put('inventory/reservations/enforcement', [ReservationController::class, 'enforcement'])
            ->name('inventory.reservations.enforcement');
        Route::post('inventory/reservations/{reservation}/release', [ReservationController::class, 'release'])
            ->name('inventory.reservations.release');
        Route::patch('inventory/reservations/{reservation}/expiry', [ReservationController::class, 'extend'])
            ->name('inventory.reservations.extend');

        /*
         * Stock set aside for business accounts (§19, P3-30). Reading is
         * `inventory.view`; allocating and releasing are `inventory.approve`.
         */
        Route::get('inventory/allocations', [StockAllocationController::class, 'index'])
            ->name('inventory.allocations.index');
        Route::post('inventory/stock/{item}/allocations', [StockAllocationController::class, 'store'])
            ->name('inventory.stock.allocations.store');
        Route::post('inventory/allocations/bulk-release', [StockAllocationController::class, 'bulkRelease'])
            ->name('inventory.allocations.bulk-release');
        Route::post('inventory/allocations/{allocation}/release', [StockAllocationController::class, 'release'])
            ->name('inventory.allocations.release');

        Route::get('inventory/warehouses', [WarehouseController::class, 'index'])
            ->name('inventory.warehouses.index');
        Route::post('inventory/warehouses', [WarehouseController::class, 'store'])
            ->name('inventory.warehouses.store');
        Route::patch('inventory/warehouses/{warehouse}', [WarehouseController::class, 'update'])
            ->name('inventory.warehouses.update');
        Route::patch('inventory/warehouses/{warehouse}/default', [WarehouseController::class, 'makeDefault'])
            ->name('inventory.warehouses.default');

        /*
         * Partners' stored units by Banij warehouse, with the stock check
         * (My Products plan, step 6). Reading is `inventory.view`; moving units
         * between warehouses is `inventory.edit`. Never a Partner's.
         */
        Route::get('inventory/partner-stock', [PartnerStockController::class, 'index'])
            ->name('inventory.partner-stock.index');
        Route::get('inventory/partner-stock/{item}', [PartnerStockController::class, 'show'])
            ->name('inventory.partner-stock.show');
        Route::post('inventory/partner-stock/{item}/transfers', [PartnerStockTransferController::class, 'store'])
            ->name('inventory.partner-stock.transfers.store');

        /*
         * Partner websites (§16.3, §16.4, P5-9, P5-11). Reading is
         * `website.view`; moving one through its lifecycle and recording what
         * was provisioned by hand (D9) is `website.edit`. A partner holds
         * neither — they run their own storefront on their own pages.
         */
        // New storefront versions, which stores have them, and sending them (D49, D51).
        Route::get('store-updates', [StoreUpdateController::class, 'index'])->name('store-updates.index');
        Route::middleware('throttle:20,1')->group(function () {
            Route::post('store-updates/releases/{release}/push', [StoreUpdateController::class, 'push'])->name('store-updates.push');
            Route::post('store-updates/releases/{release}/release', [StoreUpdateController::class, 'release'])->name('store-updates.release');
            Route::post('store-updates/releases/{release}/withdrawal', [StoreUpdateController::class, 'withdraw'])->name('store-updates.withdraw');
            Route::post('store-updates/rollouts/{rollout}/change', [StoreUpdateController::class, 'change'])->name('store-updates.change');
            Route::post('store-updates/stores/{update}', [StoreUpdateController::class, 'store'])->whereNumber('update')->name('store-updates.store');
            Route::post('store-updates/auto-update', [StoreUpdateController::class, 'autoUpdate'])->name('store-updates.auto-update');
        });

        Route::get('websites', [AdminWebsiteController::class, 'index'])
            ->name('websites.index');
        // Staff stand a website up for a partner, and end one — a closed website
        // is the only kind of "deleted" there is: its charges, orders and history
        // are records that must outlive it.
        Route::get('websites/create', [AdminWebsiteController::class, 'create'])
            ->name('websites.create');
        Route::post('websites', [AdminWebsiteController::class, 'store'])
            ->name('websites.store');
        Route::get('websites/{website}', [AdminWebsiteController::class, 'show'])
            ->name('websites.show');
        Route::delete('websites/{website}', [AdminWebsiteController::class, 'destroy'])
            ->name('websites.destroy');
        Route::post('websites/{website}/status', [AdminWebsiteController::class, 'updateStatus'])
            ->name('websites.status.store');
        // Staff may set a partner's logo and banner too (`website.edit`).
        Route::post('websites/{website}/images/{asset}', [AdminWebsiteController::class, 'updateImage'])
            ->whereIn('asset', ['logo', 'banner', 'favicon'])
            ->name('websites.images.update');
        Route::delete('websites/{website}/images/{asset}', [AdminWebsiteController::class, 'destroyImage'])
            ->whereIn('asset', ['logo', 'banner', 'favicon'])
            ->name('websites.images.destroy');
        Route::post('websites/{website}/domains', [AdminWebsiteController::class, 'storeDomain'])
            ->name('websites.domains.store');
        Route::post('websites/{website}/hostings', [AdminWebsiteController::class, 'storeHosting'])
            ->name('websites.hostings.store');

        // Correcting what was recorded: the website's own address and term, a
        // registered domain (renaming it starts its proof over), a hosting term.
        // Money is not among them; fees and charges are financial records.
        Route::put('websites/{website}/details', [AdminWebsiteController::class, 'updateDetails'])
            ->name('websites.details.update');
        Route::put('websites/{website}/domains/{domain}', [AdminWebsiteController::class, 'updateDomain'])
            ->whereNumber('domain')
            ->name('websites.domains.update');
        Route::put('websites/{website}/hostings/{hosting}', [AdminWebsiteController::class, 'updateHosting'])
            ->whereNumber('hosting')
            ->name('websites.hostings.update');

        // Proving and activating a custom domain for the shared storefront (D30 §3).
        Route::post('websites/{website}/domains/{domain}/verification', [AdminWebsiteController::class, 'issueDomainVerification'])
            ->whereNumber('domain')
            ->name('websites.domains.verification.store');
        Route::post('websites/{website}/domains/{domain}/verification/check', [AdminWebsiteController::class, 'checkDomainVerification'])
            ->whereNumber('domain')
            ->middleware('throttle:6,1')
            ->name('websites.domains.verification.check');
        Route::post('websites/{website}/domains/{domain}/activation', [AdminWebsiteController::class, 'activateDomain'])
            ->whereNumber('domain')
            ->name('websites.domains.activation.store');
        Route::post('websites/{website}/domains/{domain}/suspension', [AdminWebsiteController::class, 'suspendDomain'])
            ->whereNumber('domain')
            ->name('websites.domains.suspension.store');

        /*
         * The storefront's API credentials (D32 §2, P3 ER-1). Behind
         * `website.manage_integrations`, which only the Super Admin holds unless
         * a role is deliberately given it. The owner never handles a secret;
         * issuing and rotating answer with it once, as JSON, never in the session.
         */
        Route::post('websites/{website}/credentials', [AdminWebsiteCredentialController::class, 'store'])
            ->name('websites.credentials.store');
        // One step: the website's address in, a store id and a token out.
        Route::post('websites/{website}/connection', [AdminWebsiteConnectionController::class, 'store'])
            ->name('websites.connection');
        Route::post('websites/{website}/connection/rotation', [AdminWebsiteConnectionController::class, 'rotate'])
            ->name('websites.connection.rotation');
        Route::post('websites/{website}/connection/disconnection', [AdminWebsiteConnectionController::class, 'destroy'])
            ->name('websites.connection.disconnection');

        Route::post('websites/{website}/credentials/{credential}/rotation', [AdminWebsiteCredentialController::class, 'rotate'])
            ->name('websites.credentials.rotate');
        Route::post('websites/{website}/credentials/{credential}/revocation', [AdminWebsiteCredentialController::class, 'revoke'])
            ->name('websites.credentials.revoke');

        // The storefront's webhook endpoint and signing secret (contract §7.2),
        // behind the same permission. The secret is answered once, as JSON.
        Route::put('websites/{website}/webhook', [AdminWebsiteWebhookController::class, 'store'])
            ->name('websites.webhook.store');
        Route::post('websites/{website}/webhook/rotation', [AdminWebsiteWebhookController::class, 'rotate'])
            ->name('websites.webhook.rotate');
        Route::delete('websites/{website}/webhook', [AdminWebsiteWebhookController::class, 'disable'])
            ->name('websites.webhook.disable');

        /*
         * A partner's storefront settings, products and categories, edited by
         * staff on the partner's behalf. The partner's own controllers, subclassed
         * (see ResolvesWebsiteForStaff): the same fields, validation and actions,
         * with `website.edit` required by name and the website found among every
         * website. **Paying a charge or a renewal is not here** — that spends the
         * partner's wallet and stays the partner's own act (WebsitePolicy::pay).
         */
        Route::get('websites/{website}/settings', [AdminWebsiteSettingsController::class, 'edit'])
            ->name('websites.settings.edit');
        Route::get('websites/{website}/settings/{section}', [AdminWebsiteSettingsController::class, 'edit'])
            ->whereIn('section', WebsiteSections::SETTINGS)
            ->name('websites.settings.section');
        Route::put('websites/{website}/settings', [AdminWebsiteSettingsController::class, 'update'])
            ->name('websites.settings.update');
        Route::put('websites/{website}/settings/sms-verification', [AdminWebsiteSettingsController::class, 'updateSmsVerification'])
            ->name('websites.settings.sms-verification.update');
        // Whether this storefront offers online payment at checkout (D41).
        // What the shop tells its customers, by email (free) and SMS (charged) (D42).
        Route::put('websites/{website}/settings/notifications', [AdminWebsiteSettingsController::class, 'updateNotifications'])
            ->name('websites.settings.notifications.update');
        Route::put('websites/{website}/settings/online-payment', [AdminWebsiteSettingsController::class, 'updateOnlinePayment'])
            ->name('websites.settings.online-payment.update');
        Route::put('websites/{website}/settings/social', [AdminWebsiteSettingsController::class, 'updateSocial'])
            ->name('websites.settings.social.update');
        // The home page slider: add, arrange, change, remove its pictures.
        // The home page's sections and the product labels (D52).
        Route::put('websites/{website}/settings/home-sections', [AdminWebsiteHomeController::class, 'updateSections'])
            ->name('websites.settings.home-sections.update');
        Route::post('websites/{website}/settings/labels', [AdminWebsiteHomeController::class, 'storeLabel'])
            ->name('websites.settings.labels.store');
        Route::put('websites/{website}/settings/labels/{label}', [AdminWebsiteHomeController::class, 'updateLabel'])
            ->name('websites.settings.labels.update');
        Route::delete('websites/{website}/settings/labels/{label}', [AdminWebsiteHomeController::class, 'destroyLabel'])
            ->name('websites.settings.labels.destroy');
        Route::put('websites/{website}/products/{selection}/labels', [AdminWebsiteHomeController::class, 'updateProductLabels'])
            ->name('websites.products.labels.update');
        Route::post('websites/{website}/settings/slides', [AdminWebsiteSettingsController::class, 'storeSlide'])
            ->name('websites.settings.slides.store');
        Route::post('websites/{website}/settings/slides/order', [AdminWebsiteSettingsController::class, 'reorderSlides'])
            ->name('websites.settings.slides.reorder');
        Route::post('websites/{website}/settings/slides/{slide}', [AdminWebsiteSettingsController::class, 'updateSlide'])
            ->name('websites.settings.slides.update');
        Route::delete('websites/{website}/settings/slides/{slide}', [AdminWebsiteSettingsController::class, 'destroySlide'])
            ->name('websites.settings.slides.destroy');
        Route::post('websites/{website}/settings/{asset}', [AdminWebsiteSettingsController::class, 'updateImage'])
            ->whereIn('asset', ['logo', 'banner', 'favicon'])
            ->name('websites.settings.image.update');
        Route::delete('websites/{website}/settings/{asset}', [AdminWebsiteSettingsController::class, 'destroyImage'])
            ->whereIn('asset', ['logo', 'banner', 'favicon'])
            ->name('websites.settings.image.destroy');

        Route::get('websites/{website}/products', [AdminWebsiteProductController::class, 'index'])
            ->name('websites.products.index');
        Route::post('websites/{website}/products', [AdminWebsiteProductController::class, 'store'])
            ->name('websites.products.store');
        Route::patch('websites/{website}/products/{selection}', [AdminWebsiteProductController::class, 'update'])
            ->name('websites.products.update');
        Route::put('websites/{website}/products/{selection}/publication', [AdminWebsiteProductController::class, 'updatePublication'])
            ->name('websites.products.publication.update');
        Route::delete('websites/{website}/products/{selection}', [AdminWebsiteProductController::class, 'destroy'])
            ->name('websites.products.destroy');

        // Messages customers left on the storefront's contact page.
        Route::get('websites/{website}/messages', [AdminWebsiteContactMessageController::class, 'index'])
            ->name('websites.messages.index');
        Route::patch('websites/{website}/messages/{message}', [AdminWebsiteContactMessageController::class, 'update'])
            ->name('websites.messages.update');
        Route::delete('websites/{website}/messages/{message}', [AdminWebsiteContactMessageController::class, 'destroy'])
            ->name('websites.messages.destroy');

        // Marketing & Tracking Integrations: Google, Meta and TikTok for this storefront.
        Route::get('websites/{website}/marketing', [AdminWebsiteMarketingController::class, 'index'])
            ->name('websites.marketing.index');
        Route::put('websites/{website}/marketing/options', [AdminWebsiteMarketingController::class, 'options'])
            ->name('websites.marketing.options');
        Route::put('websites/{website}/marketing/{platform}', [AdminWebsiteMarketingController::class, 'update'])
            ->whereIn('platform', ['google', 'meta', 'tiktok'])
            ->name('websites.marketing.update');
        Route::post('websites/{website}/marketing/{platform}/test', [AdminWebsiteMarketingController::class, 'test'])
            ->whereIn('platform', ['google', 'meta', 'tiktok'])
            ->middleware('throttle:20,1')
            ->name('websites.marketing.test');
        Route::post('websites/{website}/marketing/{platform}/retry', [AdminWebsiteMarketingController::class, 'retry'])
            ->whereIn('platform', ['google', 'meta', 'tiktok'])
            ->name('websites.marketing.retry');

        /*
         * What partners may charge for what they sell (§15.1, P5-5). Behind
         * `website.manage_settings`: deciding the bounds for every partner is
         * not the same job as administering one storefront. Rules are opened
         * and closed, never edited.
         */
        // Every storefront's tracking integrations: health, queues, errors, retry.
        Route::get('marketing-tracking', [TrackingMonitorController::class, 'index'])
            ->name('marketing-tracking.index');
        Route::post('marketing-tracking/retry', [TrackingMonitorController::class, 'retry'])
            ->name('marketing-tracking.retry');

        // The policy pages every storefront shows, kept once for all websites.
        Route::get('storefront-policies', [StorefrontPoliciesController::class, 'index'])
            ->name('storefront-policies.index');
        Route::put('storefront-policies', [StorefrontPoliciesController::class, 'update'])
            ->name('storefront-policies.update');

        Route::get('website-pricing', [WebsitePricingController::class, 'index'])
            ->name('website-pricing.index');
        Route::post('website-pricing', [WebsitePricingController::class, 'store'])
            ->name('website-pricing.store');
        Route::delete('website-pricing/{rule}', [WebsitePricingController::class, 'close'])
            ->name('website-pricing.close');

        /*
         * The multi-level referral configuration (§25.4.1, D24, P7-12, P7-44).
         * Seen with `referral.view_settings`, changed with
         * `referral.manage_settings`. Plan versions are opened and closed,
         * never edited.
         */
        Route::get('referral-settings', [ReferralSettingsController::class, 'index'])
            ->name('referral-settings.index');
        Route::post('referral-settings/switch', [ReferralSettingsController::class, 'toggle'])
            ->name('referral-settings.switch');
        Route::post('referral-settings/plans', [ReferralSettingsController::class, 'store'])
            ->name('referral-settings.plans.store');
        Route::post('referral-settings/plans/{plan}/close', [ReferralSettingsController::class, 'close'])
            ->name('referral-settings.plans.close');

        /*
         * Whether mobile verification is a required onboarding step at all
         * (§5.1) -- `account.view`/`account.manage_settings`.
         */
        Route::get('account-verification-settings', [AccountVerificationSettingsController::class, 'index'])
            ->name('account-verification-settings.index');
        Route::put('account-verification-settings', [AccountVerificationSettingsController::class, 'update'])
            ->name('account-verification-settings.update');

        /*
         * Which product statuses may be deleted -- `catalog.view` to see,
         * `catalog.manage_settings` to change.
         */
        Route::get('product-deletion-settings', [ProductDeletionSettingsController::class, 'index'])
            ->name('product-deletion-settings.index');
        Route::put('product-deletion-settings', [ProductDeletionSettingsController::class, 'update'])
            ->name('product-deletion-settings.update');

        /*
         * Platform-wide referral commissions and chains (D24, P7-44). Seen
         * with `referral.view`; taking commission back needs
         * `referral.reverse_transaction` and a freshly confirmed password;
         * attaching a referrer needs `referral.edit`.
         */
        Route::get('referral-commissions', [ReferralCommissionController::class, 'index'])
            ->name('referral-commissions.index');
        Route::get('referral-events/{event}', [ReferralCommissionController::class, 'event'])
            ->name('referral-events.show');
        Route::post('referral-commissions/{commission}/reversal', [ReferralCommissionController::class, 'reverseCommission'])
            ->middleware(RequirePassword::class)
            ->name('referral-commissions.reverse');
        Route::post('referral-events/{event}/reversal', [ReferralCommissionController::class, 'reverseEvent'])
            ->middleware(RequirePassword::class)
            ->name('referral-events.reverse');
        Route::get('referral-chains', [ReferralChainController::class, 'show'])
            ->name('referral-chains.show');
        Route::post('referral-chains/{account}/referrer', [ReferralChainController::class, 'attach'])
            ->name('referral-chains.attach');

        /*
         * Partner Storefront profit. Seen with `order.view`; confirming a COD
         * collection and retrying a technical failure need `order.edit`;
         * deciding an unproven cost needs `wallet.adjust_wallet`, a freshly
         * confirmed password and two-factor.
         */
        Route::get('storefront-profits', [StorefrontProfitController::class, 'index'])->name('storefront-profits.index');
        // Read-only: exchanges settled before the original sale stood (decided 2026-12-14).
        Route::get('storefront-profits/exchange-review', [StorefrontProfitController::class, 'exchangeReview'])->name('storefront-profits.exchange-review');
        // Give back what the review shows, once approved (decided 2026-12-14).
        Route::post('storefront-profits/exchange-review/give-back', [StorefrontProfitController::class, 'giveBackExchangeProfits'])
            ->middleware(RequirePassword::class)
            ->name('storefront-profits.exchange-review.give-back');
        Route::get('storefront-profits/{profit}', [StorefrontProfitController::class, 'show'])->name('storefront-profits.show');
        Route::post('storefront-profits/{profit}/retry', [StorefrontProfitController::class, 'retry'])->name('storefront-profits.retry');
        Route::post('storefront-profits/{profit}/hold-release', [StorefrontProfitController::class, 'clearHold'])
            ->middleware(RequirePassword::class)
            ->name('storefront-profits.hold-release');
        Route::post('storefront-profits/{profit}/correction', [StorefrontProfitController::class, 'correct'])
            ->middleware(RequirePassword::class)
            ->name('storefront-profits.correct');
        Route::post('orders/{order}/storefront-cod-collection', [StorefrontProfitController::class, 'confirmCod'])
            ->name('orders.storefront-cod-collection.store');
        Route::post('orders/{order}/storefront-cod-collection/preview', [StorefrontProfitController::class, 'previewCod'])
            ->middleware('throttle:60,1')
            ->name('orders.storefront-cod-collection.preview');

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
    });

/*
 * Gateway IPN. Unauthenticated by necessity and outside the web session, so the
 * signature is the only thing between it and an anonymous claim that money
 * arrived — the controller checks that first (§17.3, §26.4).
 *
 * CSRF is exempted in bootstrap/app.php; a gateway cannot carry our token.
 */
Route::post('webhooks/payment/{gateway}', PaymentWebhookController::class)
    ->middleware('throttle:payment-webhooks')
    ->name('webhooks.payment');

/*
 * The same notification, for a payment made to a Partner's own gateway (D36).
 * The address names the payment by its public id: that is what tells us whose
 * frozen credentials can check the signature. Exempt from CSRF with the rest of
 * `webhooks/payment/*`, and answered exactly as the endpoint above is.
 */
Route::post('webhooks/payment/{gateway}/{payment}', PaymentWebhookController::class)
    ->middleware('throttle:payment-webhooks')
    ->name('webhooks.partner-payment');

/*
 * A partner's external store telling us about its orders (D29). The signature
 * over the raw body, under that store's own secret, is the only thing that
 * authenticates it; CSRF is exempted in bootstrap/app.php for the same reason
 * the payment notifications are.
 */
Route::post('webhooks/stores/{store}', ExternalStoreWebhookController::class)
    ->middleware('throttle:store-webhooks')
    ->name('webhooks.stores');

/*
 * Steadfast's status callback. Authenticated by the Bearer token Banij generated
 * for it (compared whole, in constant time, before the body is read); CSRF is
 * exempted in bootstrap/app.php because Steadfast cannot carry our token. The
 * address is shown on Settings → Couriers for staff to enter in Steadfast's
 * merchant panel.
 */
Route::post('webhooks/courier/steadfast', SteadfastWebhookController::class)
    ->middleware('throttle:240,1')
    ->name('webhooks.courier.steadfast');

/*
 * Pathao's, RedX's and Carrybee's status callbacks, checked against the secret
 * Banij made for each (Settings → Couriers). CSRF is exempted with Steadfast's.
 */
Route::post('webhooks/courier/{courier}', CourierWebhookController::class)
    ->whereIn('courier', ['pathao', 'redx', 'carrybee'])
    ->middleware('throttle:240,1')
    ->name('webhooks.courier');

/*
 * A gateway posting the payer's browser back (§26.4, §36).
 *
 * SSLCommerz returns the person with a form POST from its own site,
 * which carries neither the `SameSite=Lax` session cookie nor a CSRF token.
 * These exact POST routes — and nothing else — therefore run **without the web
 * middleware group**: no session, no cookies written, no CSRF check. They settle
 * nothing; a return is verified with the gateway only on a valid signature or an
 * identifier we already hold, and the browser is sent on with a 303 to the
 * signed-in GET page at the same address.
 */
Route::withoutMiddleware('web')
    ->middleware('throttle:payment-returns')
    ->group(function () {
        Route::post('checkout/return', [GatewayReturnController::class, 'checkoutReturn'])
            ->name('checkout.return.receive');
        Route::post('checkout/cancelled', [GatewayReturnController::class, 'checkoutCancelled'])
            ->name('checkout.cancelled.receive');
        Route::post('checkout/failed', [GatewayReturnController::class, 'checkoutFailed'])
            ->name('checkout.failed.receive');
        Route::post('wholesale/orders/{order}/payment/return', [GatewayReturnController::class, 'orderReturn'])
            ->name('wholesale.orders.payment.return.receive');
        Route::post('wholesale/orders/{order}/payment/cancelled', [GatewayReturnController::class, 'orderCancelled'])
            ->name('wholesale.orders.payment.cancelled.receive');
        Route::post('wholesale/orders/{order}/payment/failed', [GatewayReturnController::class, 'orderFailed'])
            ->name('wholesale.orders.payment.failed.receive');

        /*
         * A website's customer coming back from the gateway (§17, D12, P5-23).
         *
         * Banij is merchant of record, so the gateway returns the customer
         * here — by POST from the provider, or by GET where one redirects — and
         * this sends them on to the storefront they came from. There is no
         * signed-in page behind these: the customer has no ERP account.
         */
        Route::match(['get', 'post'], 'website-orders/{order}/payment/return', [GatewayReturnController::class, 'websiteOrderReturn'])
            ->name('website-orders.payment.return');
        Route::match(['get', 'post'], 'website-orders/{order}/payment/cancelled', [GatewayReturnController::class, 'websiteOrderCancelled'])
            ->name('website-orders.payment.cancelled');
        Route::match(['get', 'post'], 'website-orders/{order}/payment/failed', [GatewayReturnController::class, 'websiteOrderFailed'])
            ->name('website-orders.payment.failed');
    });

/*
 * A storefront customer's Banij payment hub link (D41). No web middleware: no
 * session, no cookie written on Banij's domain for a customer who has no
 * account here. It shows no page: it redirects to the gateway's hosted
 * checkout, or back to the shop.
 */
Route::withoutMiddleware('web')
    ->middleware('throttle:payment-links')
    ->get('pay/{token}', PaymentLinkController::class)
    ->where('token', '[A-Za-z0-9_-]{32,64}')
    ->name('payments.link');

require __DIR__.'/settings.php';

// The Supplier account domain's own routes (D25, P13-1) — a separate tree,
// on the `supplier` guard throughout, never mixed into the group above.
require __DIR__.'/supplier.php';

// Addresses from before Suppliers were renamed Vendors (D63) redirect for good
// to their new names. Neither pattern matches a live route.
Route::get('supplier/{path?}', LegacyVendorPathController::class)
    ->where('path', '.*')
    ->name('legacy.vendor-portal');
Route::get('admin/{path}', LegacyVendorPathController::class)
    ->where('path', '(suppliers|supplier-[a-z-]+|product-suppliers)(/.*)?')
    ->name('legacy.vendor-admin');
