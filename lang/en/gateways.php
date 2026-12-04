<?php

return [
    'title' => 'Payment gateways',
    'description' => 'Which providers can take a payment, and what each one still needs.',
    'nav' => 'Payment gateways',

    'saved' => 'Gateway settings saved.',
    'enabled' => 'Gateway switched on.',
    'disabled' => 'Gateway switched off.',

    // The gateway every new payment goes through (Settings → Payments).
    'default' => [
        'title' => 'Default payment gateway',
        'hint' => 'Every new payment is taken through this gateway: activations, renewals, wallet top-ups, wholesale orders and storefront checkouts. Only a gateway that is switched on with its keys saved can be chosen.',
        'none' => 'No default: let the payer choose',
        'none_hint' => 'The payer picks from every gateway that is switched on.',
        'save' => 'Save default gateway',
        'saved' => 'Default payment gateway saved.',
        'badge' => 'Default',
        'not_ready' => ':gateway cannot take payments yet: switch it on and save its keys first.',
        'not_ready_now' => 'The default gateway cannot take payments right now, so the payer chooses from the gateways that are switched on until it can.',
        'fallback_note' => 'If a payment is in a currency the default cannot take, the payer chooses from the others.',
    ],

    'overview' => [
        'title' => 'All providers',
    ],

    'fx' => [
        'charged_as' => 'You will be charged',
        'charged_in' => 'Charged in :currency',
        'rate' => '1 :currency = ৳:rate',
    ],

    'rates' => [
        'title' => 'Exchange rates',
        'nav' => 'Exchange rates',
        'description' => 'Set what one unit of a foreign currency is worth in Taka. A gateway that cannot take Taka uses this rate.',
        'saved' => 'Exchange rates saved.',
        'unknown_currency' => 'That currency cannot have an exchange rate.',
        'read_only' => 'You can see the rates but not change them.',
        'rates_title' => 'Rates',
        'rates_description' => 'Taka per one unit. Leave a rate empty to stop taking Taka payments in that currency.',
        'per_unit' => 'Taka per 1 :currency',
        'sample' => 'comes to',
        'not_set' => 'No rate set',
        'save' => 'Save rates',
        'gateways_title' => 'What these rates unlock',
        'gateways_description' => 'Gateways that cannot take Taka themselves. Each one is offered for a Taka payment only when it is switched on, set up, and has a rate for a currency it accepts.',
        'offered' => 'Offered for Taka payments, charged in :currency',
        'not_offered_rate' => 'Not offered: set a rate for :currencies',
        'not_offered_off' => 'Not offered: the gateway is switched off or not set up',
        'accepts' => 'Accepts :currencies',
        'how_title' => 'How it works',
        'how_1' => 'The payer owes Taka, always. The ledger, invoices and wallet stay in Taka.',
        'how_2' => 'The gateway is asked for the equivalent, rounded up to the cent, at the rate shown here when they pay.',
        'how_3' => 'That rate is kept on the payment. A refund goes back at the same rate, rounded down.',
        'how_4' => 'Changing a rate affects new payments only.',
        'back' => 'Payments',
    ],

    'state' => [
        'available' => 'Taking payments',
        'not_configured' => 'Needs credentials',
        'disabled' => 'Switched off',
        'not_implemented' => 'Not built yet',
    ],

    'mode' => [
        'label' => 'Mode',
        'sandbox' => 'Sandbox',
        'live' => 'Live',
        'help' => 'Sandbox and live credentials are stored separately, so switching mode cannot pick up the wrong pair.',
    ],

    'capabilities' => 'What this provider can do',
    'capability' => [
        'initiate' => 'Take a payment',
        'verify' => 'Verify with the provider',
        'webhook_signature' => 'Signed webhooks',
        'status_query' => 'Status lookup',
        'refund_full' => 'Full refund',
        'refund_partial' => 'Partial refund',
        'refund_status' => 'Refund status',
    ],

    'currencies' => 'Currencies accepted',
    'last_verified' => 'Last confirmed a payment',
    'never_verified' => 'Never',
    'missing' => 'Still missing',

    'fields' => [
        'store_id' => 'Store ID',
        'store_password' => 'Store password',
        'merchant_id' => 'Merchant ID',
        'username' => 'Username',
        'password' => 'Password',
        'hash_key' => 'Hash key',
        'base_url' => 'Base URL',
    ],

    'connection' => [
        'test' => 'Test connection',
        'help' => 'Signs in to the provider with the stored credentials. It moves no money and shows no token.',
        'ok' => 'Connected — the provider accepted the stored credentials.',
    ],

    'credentials' => [
        'description' => 'Stored encrypted. They are never shown again after saving — leave a field blank to keep what is already there.',
        'set' => 'Saved',
        'missing' => 'Not set',
        'blank_help' => 'Leave a field blank to keep the stored value.',
        'submit' => 'Save credentials',
    ],

    'enable' => [
        'help' => 'A gateway can only be switched on once every credential it needs is stored for the mode it is in.',
        'enable' => 'Switch on',
        'disable' => 'Switch off',
    ],

    'planned' => [
        'title' => 'Not built yet',
        'description' => 'These providers have somewhere to keep their credentials, but no confirmed protocol to use them with — their integration documentation is issued to merchants rather than published. They cannot take a payment and cannot be switched on.',
    ],

    'sandbox_notice' => 'This gateway is in sandbox mode. No real money moves.',
    'empty_help' => 'A gateway is offered at checkout only when it is switched on in configuration and has credentials.',

    'switches' => [
        'title' => 'Payments',
        'description' => 'Your payment gateways in one place: their keys, which are on, and the one every payment goes through.',
        'list_title' => 'Payment gateways',
        'list_description' => 'Save a gateway\'s keys, test the connection, then switch it on.',
        'keys' => 'Keys',
        'payment_log' => 'Payment log',
        'credentials' => 'Gateway credentials',
        'toggle' => 'Offer :gateway at checkout',
        'read_only' => 'You can see which gateways are on, but switching them needs the permission to manage gateways.',
        'summary' => [
            'received' => 'Received through gateways',
            'received_hint' => 'Settled payments only — paid, or paid and partly refunded.',
            'payments' => 'Settled payments',
            'taking_payments' => 'Gateways taking payments',
            'of_total' => ':count of :total',
        ],
        'row' => [
            'received' => 'Received',
            'payments' => ':count settled payments',
            'last_paid' => 'last :date',
        ],
        'reason' => [
            'not_implemented' => 'Not built yet — it cannot take a payment.',
            'not_configured' => 'Needs credentials: :fields.',
            'not_configured_plain' => 'Needs credentials before it can be switched on.',
            'live' => 'Live mode — real money.',
            'sandbox' => 'Sandbox mode — no real money moves.',
        ],
    ],
];
