<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Storefront domain
    |--------------------------------------------------------------------------
    |
    | Every dedicated website gets a subdomain here from the moment it is asked
    | for, so it has an address before the partner's own domain is registered
    | by hand (D9). The storefront application resolves the website from the
    | host it was reached on (P5-31).
    |
    */

    'storefront_domain' => env('STOREFRONT_DOMAIN', 'feriwala.shop'),

    /*
    |--------------------------------------------------------------------------
    | Local addresses
    |--------------------------------------------------------------------------
    |
    | Lets a website's address be a local one — `http://127.0.0.1:8001`,
    | `localhost:8080` — typed straight into the setup form with no further
    | checking, so a storefront can be tried on a developer's own machine.
    |
    | On only when the application itself runs as `local` (or when it is asked
    | for outright). A production site never has it, because a customer must
    | never be sent to a plain-HTTP address or to somebody's own network.
    |
    | The same switch lets a storefront on the same machine call the Storefront API
    | over plain http, which the API otherwise refuses outright.
    |
    */

    'allow_local_addresses' => (bool) env('WEBSITE_ALLOW_LOCAL_ADDRESSES', env('APP_ENV') === 'local'),

    /*
    | Development or staging origins whose non-default port is part of the
    | address, e.g. `https://staging.example.com:8443` (comma-separated). A
    | typed address keeps its port only when it matches one of these exactly,
    | or when its host is localhost, 127.0.0.1 or ::1. Empty by default, so a
    | production address never carries a port.
    */
    'port_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('WEBSITE_PORT_ORIGINS', ''))))),

    /*
    |--------------------------------------------------------------------------
    | Subdomains nobody may claim
    |--------------------------------------------------------------------------
    |
    | Names that belong to the platform or would be mistaken for it. A partner
    | shop answering on `admin.` or `api.` is a phishing surface, not a
    | storefront.
    |
    */

    'reserved_subdomains' => [
        'www', 'api', 'admin', 'app', 'mail', 'smtp', 'ftp', 'cdn', 'static',
        'assets', 'status', 'support', 'help', 'billing', 'pay', 'checkout',
        'account', 'accounts', 'banij', 'dashboard', 'erp', 'feriwala', 'shop', 'store',
        'webhook', 'webhooks', 'staging', 'dev', 'test',
    ],

    /*
    |--------------------------------------------------------------------------
    | Grace period
    |--------------------------------------------------------------------------
    |
    | How long a storefront keeps serving after the package that entitles it
    | lapses (§16.4, §24.3). A lapse is a late renewal far more often than it is
    | a departure, and taking a shop down the same hour punishes its customers.
    |
    */

    'grace_days' => 7,

    /*
    |--------------------------------------------------------------------------
    | Renewal reminders
    |--------------------------------------------------------------------------
    |
    | Days before a domain or hosting term ends at which the partner is told.
    | One message per stage, not one a day (§41).
    |
    */

    'renewal_reminder_days' => [30, 14, 7, 1],

    /*
    |--------------------------------------------------------------------------
    | Default term
    |--------------------------------------------------------------------------
    |
    | Months a domain registration or hosting term is bought for by default.
    |
    */

    'term_months' => 12,

    /*
    |--------------------------------------------------------------------------
    | Storefront API (contract §3, §4.6)
    |--------------------------------------------------------------------------
    |
    | `clock_skew_seconds` and `nonce_ttl_seconds` are the contract's own
    | figures and are frozen with it (§3.2): changing them changes what a
    | storefront has to do, so they are here to be read, not tuned.
    |
    | Rate limits are per credential, per minute, and are the contract's
    | defaults; a website may be given its own (§4.6).
    |
    | `rotation_grace_minutes` is how long a rotated secret keeps verifying,
    | so a storefront has time to redeploy with the new one.
    |
    */

    'api' => [
        'clock_skew_seconds' => 300,
        'nonce_ttl_seconds' => 600,
        'rotation_grace_minutes' => (int) env('STOREFRONT_ROTATION_GRACE_MINUTES', 1440),
        'default_page_size' => 50,
        'max_page_size' => 200,
        'rate_limits' => [
            'read' => 600,
            'write' => 120,
            'other' => 300,
            // Browser events relayed for server-side tracking: frequent, small, never money.
            'tracking' => 1200,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks (contract §7.3)
    |--------------------------------------------------------------------------
    |
    | The first attempt, then a retry after each of these delays, in seconds:
    | 10s, 30s, 2m, 10m, 30m, 2h, 6h, 12h. After the last the delivery is
    | failed and waits in the failed-sync queue for a person. These are the
    | contract's figures and are frozen with it.
    |
    */

    'webhooks' => [
        'queue' => env('WEBSITE_WEBHOOK_QUEUE', 'webhooks'),
        'timeout_seconds' => 10,
        'backoff' => [10, 30, 120, 600, 1800, 7200, 21600, 43200],
    ],

    /*
    |--------------------------------------------------------------------------
    | Marketing and conversion tracking (Google, Meta, TikTok)
    |--------------------------------------------------------------------------
    |
    | Server-side events Banij sends for partner storefronts. One attempt per
    | job; a failed attempt waits the next `backoff` step (seconds) and gives up
    | after the last. Platform API addresses and versions are here so a version
    | change is a configuration change, not a code change.
    |
    */
    'tracking' => [
        'queue' => env('TRACKING_QUEUE', 'tracking'),
        'timeout_seconds' => 10,
        'backoff' => [60, 300, 1800, 7200, 21600],
        'ga4_endpoint' => 'https://www.google-analytics.com/mp/collect',
        'ga4_debug_endpoint' => 'https://www.google-analytics.com/debug/mp/collect',
        'meta_graph_url' => 'https://graph.facebook.com',
        'meta_graph_version' => env('META_GRAPH_VERSION', 'v27.0'),
        'tiktok_endpoint' => env('TIKTOK_EVENTS_ENDPOINT', 'https://business-api.tiktok.com/open_api/v1.3/event/track/'),
        // Browser-reported events a storefront may relay per minute (its own API budget).
        'relay_batch_max' => 25,
        // How long delivered event rows are kept before pruning.
        'retain_days' => 90,
    ],

    /*
    |--------------------------------------------------------------------------
    | Certificate authorisation for the shared storefront (D30 §4)
    |--------------------------------------------------------------------------
    |
    | Caddy issues certificates on demand and asks the ERP first:
    | GET /api/internal/tls/authorize?token=…&domain=…  — yes only for a
    | website's subdomain or an active, verified custom domain of a website that
    | is not closed. With no token configured the endpoint answers nothing, so it
    | is off until production sets one. `ask_allowed_ips` optionally restricts it
    | further to Caddy's addresses (IPs or CIDR ranges, comma-separated).
    |
    | A custom domain proves control with a DNS TXT record:
    | `_banij-verify.{domain}` holding the token the ERP issued for it.
    |
    */

    'tls' => [
        'ask_token' => env('STOREFRONT_TLS_ASK_TOKEN'),
        'ask_allowed_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('STOREFRONT_TLS_ASK_ALLOWED_IPS', '')),
        ))),
        'ask_rate_limit' => 120,
    ],

];
