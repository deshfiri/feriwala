<?php

use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Inventory\Policies\InventoryPolicy;
use App\Domain\Storage\Exceptions\FileStorageNotReady;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\ApplyConfiguredSessionLifetime;
use App\Http\Middleware\CompressUploadedImages;
use App\Http\Middleware\DefaultReasonUnlessSecurity;
use App\Http\Middleware\EnsureAccountIsEntitled;
use App\Http\Middleware\EnsureBusinessAccountIsActivated;
use App\Http\Middleware\EnsureFeatureIsNotRestricted;
use App\Http\Middleware\EnsureIdentityHasPlatformAccess;
use App\Http\Middleware\EnsureOnboardingStepIsOpen;
use App\Http\Middleware\EnsurePanelIsOpen;
use App\Http\Middleware\EnsurePlatformStaff;
use App\Http\Middleware\EnsureSupplierContactsAreVerified;
use App\Http\Middleware\EnsureSupplierIsOperational;
use App\Http\Middleware\EnsureSupplierPasswordIsFresh;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LimitSignUps;
use App\Http\Middleware\Mobile\DefaultMobileReasonUnlessSecurity;
use App\Http\Middleware\Mobile\EnsureMobileBusinessActivated;
use App\Http\Middleware\Mobile\EnsureMobileIdentityHasAccess;
use App\Http\Middleware\Mobile\EnsureMobileSupplierIsOperational;
use App\Http\Middleware\Mobile\EnsureMobileSupplierPasswordIsFresh;
use App\Http\Middleware\Mobile\RequireMobilePassword;
use App\Http\Middleware\Mobile\RequireMobileTwoFactor;
use App\Http\Middleware\Mobile\SetMobileLocale;
use App\Http\Middleware\PreventSearchIndexing;
use App\Http\Middleware\ReceiveDirectUploads;
use App\Http\Middleware\RememberSignInPortal;
use App\Http\Middleware\RequireTwoFactorForSensitiveRoles;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\Storefront\AuthenticateStorefrontRequest;
use App\Http\Middleware\Storefront\LimitStorefrontRate;
use App\Http\Middleware\Storefront\LogStorefrontRequest;
use App\Http\Middleware\Storefront\RecordStorefrontVersion;
use App\Http\Middleware\Storefront\ReplayStorefrontWrite;
use App\Http\Middleware\Storefront\RequireStorefrontScope;
use App\Http\Middleware\Storefront\VerifyStorefrontHost;
use App\Http\Middleware\TrackAuthenticatedSession;
use App\Models\User;
use App\Support\Errors\ErrorReference;
use App\Support\Errors\RecordErrorReport;
use App\Support\Errors\RenderFriendlyError;
use App\Support\Errors\RestrictedAccess;
use App\Support\Localization\LinesOutsidePage;
use App\Support\Media\PageFonts;
use App\Support\Security\CloudflareProxies;
use App\Support\Security\SignInPortal;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Webauthn\Exception\WebauthnException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // The storefront API (contract §2, D11). Stateless: no session, no
        // cookies, no CSRF — every request proves itself with its signature.
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'catalog_per_page', LinesOutsidePage::INLINE_COOKIE, PageFonts::KEPT_COOKIE]);

        // Global, for web, storefront and mobile alike: every uploaded photo
        // is under 2 MB before any rule or store sees it (D66).
        $middleware->append(CompressUploadedImages::class);

        // Global too: every answer carries the browser's safety headers (§36).
        $middleware->append(AddSecurityHeaders::class);

        // Reached through Cloudflare: only Cloudflare says who the visitor is,
        // and only the address and scheme, never a host or a path.
        $middleware->trustProxies(
            at: CloudflareProxies::RANGES,
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );

        /*
         * Prepended, not appended: `StartSession` reads `session.lifetime` when
         * it builds the store and again when it writes the cookie, so anything
         * setting that value has to run first (§6, §36).
         */
        $middleware->web(prepend: [
            ApplyConfiguredSessionLifetime::class,
        ]);

        /*
         * `Authenticate::redirectTo()` has no guard of its own to ask — it only
         * sees the request. Every Supplier route is named `supplier.*`
         * (`routes/supplier.php`), so that is what tells an unauthenticated
         * `auth:supplier` request apart from an unauthenticated `auth` one and
         * sends each to its own login screen (D25) rather than a Supplier
         * guest landing on the Client/Partner login page or the reverse.
         */
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->routeIs('supplier.*')
                ? route('supplier.login')
                : route(SignInPortal::forGuest($request)->loginRoute()),
        );

        // The `guest:supplier` counterpart: an already signed-in Supplier
        // hitting `supplier/register` lands back on their own dashboard, not
        // the Client/Partner one.
        $middleware->redirectUsersTo(function (Request $request) {
            // The passkey button on a page left open since before signing in
            // asks in the background, where a redirect would be unreadable.
            if ($request->expectsJson()) {
                throw new HttpResponseException(new JsonResponse(['message' => __('auth.already_signed_in')], 409));
            }

            return $request->routeIs('supplier.*') ? route('supplier.dashboard') : route('dashboard');
        });

        $middleware->web(append: [
            LimitSignUps::class,
            HandleAppearance::class,
            // A reason is only demanded where it is a security matter.
            DefaultReasonUnlessSecurity::class,
            /*
             * The identity gate is global, not per-route (D23). A suspended
             * login must lose every panel, and a gate that has to be remembered
             * on each route group is one somebody will eventually forget.
             */
            EnsureIdentityHasPlatformAccess::class,
            RememberSignInPortal::class,
            // Runs before Inertia shares props so the locale and translations
            // shipped to the client match the one the server rendered with.
            SetLocale::class,
            /*
             * After the locale, because the "new device" alert it can raise is
             * written in the reader's language; and after the identity gate,
             * because a session that gate has just ended is not one to record
             * (§6).
             */
            TrackAuthenticatedSession::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // Applied per-route to authenticated ERP and admin groups. The public
        // landing site and partner storefronts must stay indexable (§34.1, §34.3),
        // so this is deliberately not a global web middleware.
        $middleware->alias([
            'noindex' => PreventSearchIndexing::class,

            // The commercial gate, applied to business ERP routes only.
            // Administration is identity plus permission and never uses it.
            'business.activated' => EnsureBusinessAccountIsActivated::class,

            // Each onboarding step shut until the ones before it are done:
            // `onboarding.step:kyc` (D109). Web and mobile alike.
            'onboarding.step' => EnsureOnboardingStepIsOpen::class,

            /*
             * The entitlement gate: `entitled:staff_limit` (§8.1).
             *
             * Sits *inside* `business.activated` — an account has to be trading
             * before what it bought is the question. Never on an admin route:
             * administration is permission-driven and needs no package (D23).
             */
            'entitled' => EnsureAccountIsEntitled::class,

            // `restricted:wallet_withdrawal`: a feature staff stopped for this
            // account (D137). Partner and vendor routes, web and mobile.
            'restricted' => EnsureFeatureIsNotRestricted::class,

            /*
             * A second factor before administration (§36). Applied to the admin
             * group rather than globally: it is the platform roles that can move
             * money and read documents, and a business owner is not one of them.
             */
            'two-factor' => RequireTwoFactorForSensitiveRoles::class,

            // For the admin pages that carry no permission of their own.
            'platform-staff' => EnsurePlatformStaff::class,

            // `direct-uploads:25,5,attachments`: a form whose files the browser
            // may send straight to Cloudflare R2, at most 25 MB each and 5 of
            // them, in the field `attachments` (D73).
            ReceiveDirectUploads::ALIAS => ReceiveDirectUploads::class,

            /*
             * The Supplier domain's own funnel gate (D25): only an approved,
             * un-suspended Supplier may reach operational Supplier routes
             * (listing submission, rates, stock). Applied per-route, inside
             * `auth:supplier`, never globally — a Draft Supplier still needs
             * `supplier.dashboard` to see their own status. A suspended or closed
             * one is led to the screen that says so before this is asked (D147).
             */
            'supplier.operational' => EnsureSupplierIsOperational::class,
            'panel.open' => EnsurePanelIsOpen::class,
            'supplier.password-fresh' => EnsureSupplierPasswordIsFresh::class,
            'supplier.contacts-verified' => EnsureSupplierContactsAreVerified::class,

            /*
             * The storefront API's own gates (contract §3, §4.6, §9). Named so
             * routes/api.php reads as the order they run in: logged, then
             * authenticated, then rate-limited, then scoped.
             */
            'storefront.log' => LogStorefrontRequest::class,
            'storefront.auth' => AuthenticateStorefrontRequest::class,
            'storefront.host' => VerifyStorefrontHost::class,
            'storefront.version' => RecordStorefrontVersion::class,
            'storefront.rate' => LimitStorefrontRate::class,
            'storefront.scope' => RequireStorefrontScope::class,
            'storefront.idempotent' => ReplayStorefrontWrite::class,

            /*
             * The mobile API's gates (`/api/mobile/v1`). The mobile counterparts
             * of the web identity gate, the §5.4 funnel gate and SetLocale.
             */
            'mobile.access' => EnsureMobileIdentityHasAccess::class,
            'mobile.activated' => EnsureMobileBusinessActivated::class,
            'mobile.locale' => SetMobileLocale::class,
            'mobile.operational' => EnsureMobileSupplierIsOperational::class,
            'mobile.supplier-password' => EnsureMobileSupplierPasswordIsFresh::class,
            // Administration (§36): a second factor, a password on the
            // sensitive actions, and the default reason on staff screens.
            'mobile.two-factor' => RequireMobileTwoFactor::class,
            'mobile.password' => RequireMobilePassword::class,
            'mobile.reason' => DefaultMobileReasonUnlessSecurity::class,
        ]);

        /*
         * Payment gateways cannot carry a CSRF token. The signature check in
         * PaymentWebhookController is what authenticates these instead, and it
         * runs before the payment is even looked up (§17.3, §26.4).
         */
        $middleware->validateCsrfTokens(except: [
            'webhooks/payment/*',
            // External stores sign their notifications instead (D29).
            'webhooks/stores/*',
            // Steadfast authenticates with a Bearer token instead.
            'webhooks/courier/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /*
         * Every technical error gets a reference: in the log line, in the
         * error report admins can look up, and in the pop-up the person sees.
         */
        $exceptions->context(fn () => ['reference' => app(ErrorReference::class)->get()]);

        /*
         * A passkey that does not check out (a challenge that has run out, a
         * signature that is not its own) is a sign-in refused, not a fault: the
         * page says so instead of showing an error, and nothing is logged.
         */
        $exceptions->map(fn (WebauthnException $exception) => InvalidPasskeyException::make(
            request()->routeIs('passkey.store', 'supplier.passkey.store')
                ? 'Unable to register passkey. Please try again.'
                : 'Unable to verify passkey. Please try again.',
        ));

        // There is nowhere to keep the file (D73): an app is told as data. A page
        // is told by the error pop-up, as any refusal is, which leaves the form
        // as it was filled in.
        $exceptions->render(fn (FileStorageNotReady $exception, Request $request) => $request->is('api/*') || ($request->expectsJson() && ! $request->inertia())
            ? response()->json(['message' => $exception->getMessage()], Response::HTTP_SERVICE_UNAVAILABLE)
            : null);

        // A refusal the person is told about (expired package, KYC, …) is not a fault.
        $exceptions->dontReport(RestrictedAccess::class);

        $exceptions->report(function (Throwable $exception) {
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                return;
            }

            $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500;
            app(RecordErrorReport::class)->handle($exception, $status, request());
        });

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            $user = $request->user();

            /*
             * A refusal on catalogue or inventory administration is a page in the
             * application's own shell (P3-16, §12, §19), telling a partner that the
             * catalogue and its stock are Banij's, a member of staff who may view
             * them that changing them is what their role lacks, and anybody else
             * that they are not part of their role.
             */
            if ($response->getStatusCode() === Response::HTTP_FORBIDDEN
                && $user instanceof User
                && ! $request->is('api/*')
                && ! $request->expectsJson()) {
                $refusal = match (true) {
                    $request->routeIs('admin.catalog.*') => ['catalog/forbidden', fn () => CatalogPolicy::canViewAny($user)],
                    $request->routeIs('admin.inventory.*') => ['inventory/forbidden', fn () => InventoryPolicy::canViewAny($user)],
                    default => null,
                };

                if ($refusal !== null) {
                    [$component, $mayView] = $refusal;

                    return Inertia::render($component, [
                        'audience' => match (true) {
                            CatalogPolicy::isBusinessIdentity($user) => 'business',
                            $mayView() => 'viewer',
                            default => 'staff',
                        },
                    ])
                        ->toResponse($request)
                        ->setStatusCode(Response::HTTP_FORBIDDEN);
                }
            }

            return app(RenderFriendlyError::class)->handle($response, $exception, $request);
        });
    })->create();
