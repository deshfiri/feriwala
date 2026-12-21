<?php

use App\Http\Controllers\Api\Internal\AuthorizeCertificateController;
use App\Http\Controllers\Api\Storefront\V1\CategoryController;
use App\Http\Controllers\Api\Storefront\V1\CheckoutController;
use App\Http\Controllers\Api\Storefront\V1\ConnectionController;
use App\Http\Controllers\Api\Storefront\V1\CustomerController;
use App\Http\Controllers\Api\Storefront\V1\DeliveryAreaController;
use App\Http\Controllers\Api\Storefront\V1\HomeController;
use App\Http\Controllers\Api\Storefront\V1\InventoryController;
use App\Http\Controllers\Api\Storefront\V1\MessageController;
use App\Http\Controllers\Api\Storefront\V1\OrderController;
use App\Http\Controllers\Api\Storefront\V1\PaymentController;
use App\Http\Controllers\Api\Storefront\V1\ProductController;
use App\Http\Controllers\Api\Storefront\V1\ReturnController;
use App\Http\Controllers\Api\Storefront\V1\SiteController;
use App\Http\Controllers\Api\Storefront\V1\TrackingController;
use App\Http\Controllers\Api\Storefront\V1\UnfinishedCheckoutController;
use App\Http\Controllers\Api\Storefront\V1\UpdateController as StorefrontUpdateController;
use App\Http\Controllers\Api\Storefront\V1\WebhookSecretController;
use App\Http\Controllers\Api\StoreReleaseController;
use Illuminate\Support\Facades\Route;

/*
 * The storefront API, v1 (contract §2–§9, §17, D11).
 *
 * Served at /api/storefront/v1. The contract is frozen at v1: an endpoint here
 * may be added, a field may be added, but nothing may be removed, renamed or
 * narrowed without a v2 that has been approved first.
 *
 * Every authenticated route runs, outermost first:
 *
 *   storefront.log    — every call written to api_logs, refused ones included
 *   storefront.auth   — HTTPS, credential, timestamp, signature, nonce
 *   storefront.host   — a stated storefront host must be this website's (D30)
 *   storefront.rate   — the credential's and the website's budget for this class
 *   storefront.scope  — the scope this endpoint needs
 *
 * **There is no route here that names a website.** The website is the one the
 * credential belongs to, bound by `storefront.auth`, and there is deliberately
 * no wallet, ledger, KYC, commission or account surface at all (contract §1).
 *
 * Every write carries an `Idempotency-Key`, checked by `storefront.idempotent`
 * before the route runs: the same key is answered once, with the same bytes,
 * however many times it arrives (contract §4.7).
 *
 * Return and refund requests (contract §6.3) arrive with the returns module.
 */
Route::prefix('storefront/v1')
    ->name('storefront.v1.')
    ->group(function () {
        // Liveness. Unauthenticated, and says nothing but that it is alive.
        Route::get('health', fn () => response()->json(['status' => 'ok']))
            ->middleware('storefront.log')
            ->name('health');

        Route::middleware(['storefront.log', 'storefront.auth', 'storefront.host', 'storefront.version'])->group(function () {
            Route::get('connection', ConnectionController::class)
                ->middleware('storefront.rate:other')
                ->name('connection');
            // The webhook's address and signing secret, so a store holding the
            // wrong one, or none, heals itself (D85, additive).
            // Only a store's full credential: one that may read orders.
            Route::get('webhook', WebhookSecretController::class)
                ->middleware(['storefront.rate:other', 'storefront.scope:orders:read'])
                ->name('webhook');

            // The storefront's own updates (D49, additive). Every store may ask:
            // what it gets is only ever what Banij means it to have.
            Route::middleware('storefront.rate:other')->group(function () {
                Route::get('updates', [StorefrontUpdateController::class, 'show'])->name('updates.show');
                Route::get('updates/{version}/chunks/{piece}', [StorefrontUpdateController::class, 'chunk'])
                    ->whereNumber('piece')->name('updates.chunk');
                Route::post('updates/report', [StorefrontUpdateController::class, 'report'])->name('updates.report');
            });

            Route::middleware(['storefront.rate:read', 'storefront.scope:catalog:read'])->group(function () {
                // How to present this website (D30, contract §5.4).
                Route::get('site', SiteController::class)->name('site');
                Route::get('products', [ProductController::class, 'index'])->name('products.index');
                // Before `products/{product}`, which would otherwise take it (P2 C2).
                Route::get('products/facets', [ProductController::class, 'facets'])->name('products.facets');
                Route::get('products/{product}', [ProductController::class, 'show'])->name('products.show');
                Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
                Route::get('categories/{category}', [CategoryController::class, 'show'])->name('categories.show');
                // The home page's sections as the partner arranged them (D52, additive).
                Route::get('home', HomeController::class)->name('home');
            });

            // Where a customer can have an order delivered (P2 H4, contract §5.5).
            Route::get('delivery/areas', [DeliveryAreaController::class, 'index'])
                ->middleware(['storefront.rate:read', 'storefront.scope:catalog:read'])
                ->name('delivery.areas');

            // The District → Area list and the delivery zones (D46, contract §5.5).
            Route::middleware(['storefront.rate:read', 'storefront.scope:catalog:read'])->group(function () {
                Route::get('delivery/zones', [DeliveryAreaController::class, 'zones'])->name('delivery.zones');
                Route::get('delivery/districts', [DeliveryAreaController::class, 'districts'])->name('delivery.districts');
                Route::get('delivery/district-areas', [DeliveryAreaController::class, 'districtAreas'])->name('delivery.district-areas');
            });

            /*
             * What a cart would cost (P2 H1–H3, contract §6.0). Advisory and
             * read-only: it writes nothing, so it carries no Idempotency-Key and
             * spends the read budget, under the checkout scope.
             */
            Route::post('checkout/quote', [CheckoutController::class, 'quote'])
                ->middleware(['storefront.rate:read', 'storefront.scope:orders:write'])
                ->name('checkout.quote');

            /*
             * What a shopper typed at the checkout and has not sent (D99,
             * contract §6.0.2). Said again and again as they type, so the same
             * reference is the key, and it spends no budget an order needs.
             */
            Route::post('checkout/unfinished', UnfinishedCheckoutController::class)
                ->middleware(['storefront.rate:tracking', 'storefront.scope:orders:write'])
                ->name('checkout.unfinished');

            Route::middleware(['storefront.rate:read', 'storefront.scope:inventory:read'])->group(function () {
                Route::get('inventory', [InventoryController::class, 'index'])->name('inventory.index');
                Route::get('inventory/{sku}', [InventoryController::class, 'show'])->name('inventory.show');
            });

            // Reading back this website's own orders (contract §5.3).
            Route::middleware(['storefront.rate:read', 'storefront.scope:orders:read'])->group(function () {
                Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
                Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
                // The orders in a customer's account on this website (D53).
                Route::get('customers/{customer}/orders', [CustomerController::class, 'orders'])->name('customers.orders');
                // An online payment's status, for a storefront that missed a webhook (D41).
                Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');
            });

            /*
             * Submitting an order, opening its payment again, and the customer
             * cancelling it any time before dispatch — a paid one goes to Refund
             * pending (contract §6.1, §6.1.2; CancelStoreOrder::byStorefront).
             */
            Route::middleware(['storefront.rate:write', 'storefront.scope:orders:write', 'storefront.idempotent'])->group(function () {
                Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
                Route::post('orders/{order}/payment-session', [OrderController::class, 'paymentSession'])
                    ->name('orders.payment-session');
                Route::post('orders/{order}/cancellation', [OrderController::class, 'cancel'])->name('orders.cancel');

                /*
                 * Confirming a cash-on-delivery order (contract §6.1.2, §6.2).
                 * The code is sent to the customer's own number and is never
                 * carried on this surface.
                 */

                Route::post('orders/{order}/confirmation/code', [OrderController::class, 'confirmationCode'])
                    ->name('orders.confirmation.code');
                Route::post('orders/{order}/confirmation', [OrderController::class, 'confirm'])
                    ->name('orders.confirmation.store');
            });

            /*
             * A customer asking to send something back (contract §6.3, P6-12).
             * A request only: approval, receipt, what happens to the goods and
             * any refund are decided in the ERP.
             */
            Route::middleware(['storefront.rate:write', 'storefront.scope:returns:write', 'storefront.idempotent'])->group(function () {
                Route::post('orders/{order}/return-requests', [ReturnController::class, 'store'])
                    ->name('orders.return-requests.store');
            });

            /*
             * Marketing and conversion tracking (additive). Browser events the
             * storefront relays for Meta's Conversions API and TikTok's Events
             * API, and its product feeds being fetched. Its own rate budget, so
             * tracking can never crowd out an order.
             */
            Route::middleware(['storefront.rate:tracking', 'storefront.scope:catalog:read'])->group(function () {
                Route::post('tracking/events', [TrackingController::class, 'events'])->name('tracking.events');
                Route::post('tracking/feeds', [TrackingController::class, 'feeds'])->name('tracking.feeds');
            });

            // The website's own customers (contract §6.2).
            Route::middleware(['storefront.rate:write', 'storefront.scope:customers:write', 'storefront.idempotent'])->group(function () {
                Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');
                Route::patch('customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
                // A code that proves the customer owns a number or email (D53).
                Route::post('customers/verification-codes', [CustomerController::class, 'verificationCode'])->name('customers.verification-codes');
                Route::post('customers/verification-codes/check', [CustomerController::class, 'checkVerificationCode'])->name('customers.verification-codes.check');

                /*
                 * Email and SMS the website sends through the ERP: a password
                 * reset link to the customer who asked, a contact-form message
                 * to the shop's own address. Known kinds only, never free text.
                 */
                Route::post('messages', [MessageController::class, 'store'])->name('messages.store');
            });
        });
    });

/*
 * A new storefront version arriving from where it is built (D49). Signed, not
 * signed in: nothing is taken without a genuine signature.
 */
Route::prefix('store-releases')->name('store-releases.')->middleware('throttle:600,1')->group(function () {
    Route::post('/', [StoreReleaseController::class, 'store'])->name('store');
    Route::put('{version}/chunks/{piece}', [StoreReleaseController::class, 'chunk'])->whereNumber('piece')->name('chunk');
    Route::post('{version}/complete', [StoreReleaseController::class, 'complete'])->name('complete');
});

/*
 * The mobile app's API, v1 (`routes/mobile.php`, docs/api/mobile.md).
 *
 * Bearer-token (Sanctum), stateless, JSON only. Unlike the storefront API this
 * one acts for a signed-in person, so it is self-scoped exactly as the web ERP
 * is (§31.3) and reuses the same Actions, Queries and policies.
 */
Route::prefix('mobile/v1')
    ->name('mobile.v1.')
    ->middleware(['mobile.locale', 'throttle:mobile'])
    ->group(base_path('routes/mobile.php'));

/*
 * Caddy's certificate pre-issue check for the shared storefront (D30 §4).
 * Not part of the storefront contract: authenticated by the shared ask token,
 * optionally restricted to Caddy's addresses, and off until a token is set.
 */
Route::get('internal/tls/authorize', AuthorizeCertificateController::class)
    ->middleware('throttle:tls-ask')
    ->name('internal.tls.authorize');
