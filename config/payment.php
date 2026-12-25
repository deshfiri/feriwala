<?php

use App\Integrations\Payment\Gateways\Eps\EpsGateway;
use App\Integrations\Payment\Gateways\SslCommerz\SslCommerzGateway;

return [

    /*
    |--------------------------------------------------------------------------
    | Banij's own coupons (D44, D118, D124)
    |--------------------------------------------------------------------------
    |
    | `package_coupons`: codes staff issue under Coupons and a partner uses on
    | a package payment (D118, D124). On.
    |
    | `platform_coupons`: Banij's codes on wholesale orders, back on with
    | profit protection (D124, amending D44). No wholesale code works until
    | the general profit rule is set. A partner's coupons for their own
    | website are separate (`website_coupons`).
    |
    */

    'package_coupons' => (bool) env('PACKAGE_COUPONS', true),

    'platform_coupons' => (bool) env('WHOLESALE_COUPONS', true),

    /*
    |--------------------------------------------------------------------------
    | Gateways
    |--------------------------------------------------------------------------
    |
    | Banij takes payments through SSLCommerz and EPS (D43). Only a gateway that
    | is switched on and fully credentialled is offered at checkout.
    |
    | `enabled` here is the **shipped default**, not the live answer. Switching a
    | gateway on is an administrator's decision (§26.4) and an administrator
    | cannot edit a committed file, so the decision lives in settings and this is
    | only what applies until somebody makes one. A newly added provider
    | therefore arrives disabled: nobody has decided anything about it yet.
    |
    | Credentials are NEVER read from here. They live encrypted in the settings
    | table, under separate sandbox and live keys (§26.4, §36, D7).
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Where notification settlement runs. A webhook endpoint has to answer
    | quickly — providers time out and then retry, turning one notification into
    | several — so verification and settlement happen here instead (§26.4).
    |
    | Its own queue rather than the default: a backlog of anything else must not
    | delay confirming that somebody's money arrived.
    |
    */

    'queue' => env('PAYMENT_QUEUE', 'payments'),

    /*
    |--------------------------------------------------------------------------
    | Notification rate limit
    |--------------------------------------------------------------------------
    |
    | The webhook endpoint is unauthenticated by necessity. Signed providers are
    | protected by their signature, but the ones that do not sign — which is
    | documented behaviour for some — would otherwise let anybody drive outbound
    | verification calls by posting references at us.
    |
    | Per gateway and per address, generous enough that a provider retrying a
    | genuine backlog is never touched.
    |
    */

    'webhook_rate_limit' => (int) env('PAYMENT_WEBHOOK_RATE_LIMIT', 120),

    /*
    |--------------------------------------------------------------------------
    | Partner storefront payment hub (D41)
    |--------------------------------------------------------------------------
    |
    | Every storefront's online payment through Banij's one default gateway,
    | reached by a `/pay/{token}` link. `available` is the deployment's switch
    | and stays false until the gateway merchant has approved centralized
    | collection for several partner websites; administrators then choose the
    | default and switch the hub on (StorefrontPaymentHub). While it is off,
    | storefront online payment works as it did before.
    |
    */

    'storefront_hub' => [
        'available' => (bool) env('PAYMENT_HUB_AVAILABLE', false),
        // The gateways the hub can use as its default.
        'gateways' => ['sslcommerz', 'eps'],
        // How long a link lives (never past the payment's own window).
        'token_ttl' => (int) env('PAYMENT_LINK_TTL', 900),
        // Opening the same link again within this reuses the checkout it opened.
        'session_reuse_seconds' => 600,
        'link_rate_limit' => (int) env('PAYMENT_LINK_RATE_LIMIT', 20),
    ],

    'gateways' => [

        'sslcommerz' => [
            // Where its hosted checkout is served from: the payment hub redirects nowhere else (D41).
            'checkout_hosts' => ['sslcommerz.com'],
            'driver' => SslCommerzGateway::class,
            'enabled' => env('PAYMENT_SSLCOMMERZ_ENABLED', true),
            'label' => 'SSLCommerz',

            /*
             * A stub standing in for the sandbox on a machine with no route to
             * SSLCommerz — a local address only, ignored in production and
             * never used in live mode. Unset everywhere but a developer's own
             * environment.
             */
            'sandbox_host' => env('PAYMENT_SSLCOMMERZ_SANDBOX_HOST'),
        ],

        /*
         * Initiate, verify and status-query are implemented against EPS's
         * official SDKs (github.com/EPS-PG) and confirmed against the live
         * sandbox — see EpsGateway's own docblock for the exact sources and
         * what is and is not confirmed. Shipped disabled regardless: no
         * merchant credentials exist yet, and the confirmed response shape
         * for a genuinely paid transaction still needs a live or sandbox
         * transaction to verify against, which no merchant account has run.
         * The IPN channel remains unconfirmed and unimplemented.
         */
        'eps' => [
            // Where its hosted checkout is served from: the payment hub redirects nowhere else (D41).
            'checkout_hosts' => ['eps.com.bd'],
            'driver' => EpsGateway::class,
            'enabled' => false,
            'label' => 'EPS',
        ],

    ],

];
