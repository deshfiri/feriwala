<?php

use App\Http\Controllers\Admin\DashboardAccessController;
use App\Http\Controllers\Auth\VerificationController;
use App\Http\Controllers\CaseEvidenceController;
use App\Http\Controllers\ContactVerificationPageController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DirectUploadController;
use App\Http\Controllers\EmailFontController;
use App\Http\Controllers\Erp\BusinessEmailConfirmationController;
use App\Http\Controllers\Erp\NotificationController;
use App\Http\Controllers\Erp\RestrictedAccountController;
use App\Http\Controllers\Erp\StaffInvitationController;
use App\Http\Controllers\Erp\SupportTicketController as PartnerSupportTicketController;
use App\Http\Controllers\InterfaceLinesController;
use App\Http\Controllers\LegacyVendorPathController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Payment\PaymentLinkController;
use App\Http\Controllers\Payment\PaymentResultController;
use App\Http\Controllers\ShortLinkController;
use App\Http\Controllers\Tracking\GoogleAdsOfflineConversionsController;
use App\Http\Controllers\Webhook\CourierWebhookController;
use App\Http\Controllers\Webhook\ExternalStoreWebhookController;
use App\Http\Controllers\Webhook\GatewayReturnController;
use App\Http\Controllers\Webhook\PaymentWebhookController;
use App\Http\Controllers\Webhook\SteadfastWebhookController;
use App\Support\Security\SignInPortal;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController;

// The Partner's login screen is the landing page, whoever signed in on the browser
// before (D69) — no separate public marketing page.
Route::get('/', fn () => redirect()->route('login'))->name('home');

// A text message's short link (support tickets): only redirects; the page behind it checks who is signed in.
Route::get('t/{code}', [ShortLinkController::class, 'show'])
    ->where('code', '[A-Za-z0-9]{10}')
    ->middleware('throttle:60,1')
    ->name('short-link');

// Li Ador Noirrit for a Bangla email (MailFonts): sent as a font other origins
// may load, which the copy in public/fonts is not. No session or cookie, and no
// `.ttf` ending, so it is never mistaken for a static file.
Route::get('email-fonts/li-ador-noirrit/{style}', EmailFontController::class)
    ->whereIn('style', ['regular', 'semibold', 'bold'])
    ->withoutMiddleware('web')
    ->name('email-fonts.show');
// Poppins for every email's English, the same way (Project Owner, 2026-12-26).
Route::get('email-fonts/poppins/{style}', [EmailFontController::class, 'poppins'])
    ->whereIn('style', ['regular', 'semibold', 'bold'])
    ->withoutMiddleware('web')
    ->name('email-fonts.poppins');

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

// The interface's lines at an address naming their version, kept by a browser
// for a year (LinesOutsidePage). The same for everybody, so no session or cookie.
Route::get('interface-lines/{key}', InterfaceLinesController::class)
    ->where('key', 'translations-[a-z]{2}-[0-9a-f]{16}')
    ->withoutMiddleware('web')
    ->name('interface-lines');

/*
 * A business email proved from its emailed link during onboarding (D113),
 * signed in or not. The link is signed and expires.
 */
Route::get('onboarding/business-email', BusinessEmailConfirmationController::class)
    ->middleware(['signed', 'throttle:10,1', 'noindex'])
    ->name('onboarding.business.email.confirm');

/*
 * Verifying an email address and then a mobile number after registering, on one
 * screen (D152). Open to guests: there is no account until the address is
 * verified. The link in the email checks its own signature, so an old one says
 * so. The mobile's own routes are with the rest of onboarding.
 */
Route::prefix('verify')
    ->middleware('noindex')
    ->name('verification.')
    ->group(function () {
        Route::get('/', [VerificationController::class, 'show'])->name('show');
        Route::post('email/code', [VerificationController::class, 'sendEmail'])
            ->middleware('throttle:verification-send')->name('email.send');
        Route::post('email', [VerificationController::class, 'verifyEmail'])
            ->middleware('throttle:verification-check')->name('email.verify');
        Route::post('start-over', [VerificationController::class, 'startOver'])->name('start-over');
        Route::get('email/{registration}', [VerificationController::class, 'openLink'])
            ->whereUlid('registration')->middleware('throttle:verification-check')->name('registration');
        Route::post('email/{registration}', [VerificationController::class, 'confirmLink'])
            ->whereUlid('registration')->middleware('throttle:verification-check')->name('registration.confirm');
    });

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
     * the case again. Attaching and taking back a draft are a Partner's, while
     * their account is neither suspended nor closed (`panel.open`).
     */
    Route::post('cases/evidence', [CaseEvidenceController::class, 'store'])
        ->middleware(['panel.open', 'throttle:store-actions', 'direct-uploads:10,1,file'])
        ->name('cases.evidence.store');
    Route::delete('cases/evidence/{evidence}', [CaseEvidenceController::class, 'destroy'])
        ->middleware('panel.open')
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
 * An address in Cloudflare R2 for each file a form is about to send, so the
 * browser sends it there and not here (D73). Every panel's forms ask here, the
 * vendors' too; the form's own route decides what it takes, and checks the file.
 */
Route::post('uploads', DirectUploadController::class)
    ->middleware(['auth:web,supplier', 'throttle:60,1,uploads'])
    ->name('uploads.store');

/*
 * Support tickets with Banij. Open before activation (§5.4): a partner still
 * onboarding is exactly who needs help. Everything is scoped to the signed-in
 * person's own account and needs `support:manage`.
 */
Route::middleware(['auth', 'business.activated'])->prefix('support')->name('support.')->group(function () {
    Route::get('/', [PartnerSupportTicketController::class, 'index'])->name('index');
    Route::get('create', [PartnerSupportTicketController::class, 'create'])->name('create');
    Route::post('/', [PartnerSupportTicketController::class, 'store'])->middleware(['throttle:10,1', 'direct-uploads:25,5,attachments'])->name('store');
    Route::get('{ticket}', [PartnerSupportTicketController::class, 'show'])->name('show');
    Route::post('{ticket}/replies', [PartnerSupportTicketController::class, 'reply'])->middleware(['throttle:20,1', 'direct-uploads:25,5,attachments'])->name('replies.store');
    Route::post('{ticket}/close', [PartnerSupportTicketController::class, 'close'])->name('close');
    Route::post('{ticket}/reopen', [PartnerSupportTicketController::class, 'reopen'])->name('reopen');
    Route::post('{ticket}/rating', [PartnerSupportTicketController::class, 'rate'])->name('rating.store');
    Route::get('{ticket}/attachments/{attachment}', [PartnerSupportTicketController::class, 'attachment'])->name('attachments.show');
});

/*
 * All a suspended or closed partner sees (D147, D148). Outside
 * `business.activated`, which is what sends them here, and outside `verified`:
 * it only says what happened.
 */
Route::get('account-status', RestrictedAccountController::class)
    ->middleware(['auth', 'noindex'])
    ->name('account.restricted');

Route::middleware(['auth', 'business.activated'])->group(function () {
    /*
     * Onboarding is one of the seven areas an unactivated account may reach
     * (§5.4), and stays reachable after activation so a newly active user can
     * see that rather than hitting a 404 on the page that has been guiding them.
     *
     */
    Route::middleware('noindex')->group(function () {
        // One file per module. The order matters: the first matching address wins.
        require __DIR__.'/web/partner/onboarding.php';
        require __DIR__.'/web/partner/wallet.php';
        require __DIR__.'/web/partner/catalog.php';
        require __DIR__.'/web/partner/wholesale.php';
        require __DIR__.'/web/partner/referrals.php';
        require __DIR__.'/web/partner/learning.php';
        require __DIR__.'/web/partner/websites.php';
        require __DIR__.'/web/partner/store-orders.php';
        require __DIR__.'/web/partner/cases.php';
        require __DIR__.'/web/partner/orders.php';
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
        // One file per module. The order matters: the first matching address wins.
        require __DIR__.'/web/admin/overview.php';
        require __DIR__.'/web/admin/staff.php';
        require __DIR__.'/web/admin/kyc.php';
        require __DIR__.'/web/admin/vendors.php';
        require __DIR__.'/web/admin/accounts.php';
        require __DIR__.'/web/admin/payments.php';
        require __DIR__.'/web/admin/settings.php';
        require __DIR__.'/web/admin/wallets.php';
        require __DIR__.'/web/admin/packages.php';
        require __DIR__.'/web/admin/catalog.php';
        require __DIR__.'/web/admin/content.php';
        require __DIR__.'/web/admin/catalog-products.php';
        require __DIR__.'/web/admin/stock.php';
        require __DIR__.'/web/admin/orders.php';
        require __DIR__.'/web/admin/shipments.php';
        require __DIR__.'/web/admin/delivery.php';
        require __DIR__.'/web/admin/sourcing.php';
        require __DIR__.'/web/admin/storage.php';
        require __DIR__.'/web/admin/backups.php';
        require __DIR__.'/web/admin/returns.php';
        require __DIR__.'/web/admin/support.php';
        require __DIR__.'/web/admin/cases.php';
        require __DIR__.'/web/admin/stock-holds.php';
        require __DIR__.'/web/admin/websites.php';
        require __DIR__.'/web/admin/storefronts.php';
        require __DIR__.'/web/admin/referrals.php';
        require __DIR__.'/web/admin/storefront-profits.php';
        require __DIR__.'/web/admin/activations.php';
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
        Route::post('wholesale/orders/{order}/changes/{change}/payment/return', [GatewayReturnController::class, 'changeReturn'])
            ->name('wholesale.orders.changes.payment.return.receive');
        Route::post('wholesale/orders/{order}/changes/{change}/payment/cancelled', [GatewayReturnController::class, 'changeCancelled'])
            ->name('wholesale.orders.changes.payment.cancelled.receive');
        Route::post('wholesale/orders/{order}/changes/{change}/payment/failed', [GatewayReturnController::class, 'changeFailed'])
            ->name('wholesale.orders.changes.payment.failed.receive');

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

// How it went, for the customer of an order with no shop to send them back to
// (D144): signed, so only the customer who paid is sent here.
Route::withoutMiddleware('web')
    ->middleware(['signed', 'throttle:payment-links'])
    ->get('pay/order/{order}', PaymentResultController::class)
    ->name('payments.result');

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
