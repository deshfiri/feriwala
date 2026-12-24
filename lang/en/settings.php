<?php

return [
    /*
     * The permission-filtered settings hub (commit-order item 4) -- a
     * navigational index, not a settings screen of its own.
     */
    'hub' => [
        'title' => 'Settings',
        'description' => 'Every platform-wide configuration screen you can reach, in one place.',
        'empty_title' => 'Nothing to configure here yet',
        'empty_description' => 'None of your roles carry a settings permission.',

        'sections' => [
            'money' => 'Money & payments',
            'platform' => 'Platform policy',
            'communication' => 'Communication & branding',
            'integrations' => 'Integrations',
        ],

        'items' => [
            'billing_rules' => 'Fee rules and tax on every invoice.',
            'payment_gateways' => 'Which gateways are enabled and where the money lands.',
            'payments' => 'Payment gateways in one place: their keys, on or off, the default, and the payment log.',
            'deposit_rules' => 'What accounts are required to deposit and keep.',
            'withdrawal_limits' => 'Minimum and maximum withdrawal amounts, and per-account overrides.',
            'storefront_profits' => 'Partner profit on Storefront orders: held until delivery, then credited.',
            'fraud_protection' => 'Courier success-rate checks, risk rules, blocked numbers and per-storefront protection.',
            'website_pricing' => 'What partners may charge for what they sell.',
            'marketing_tracking' => 'Every storefront\'s Google, Meta and TikTok tracking: health, queues and errors.',
            'wholesale_order_settings' => 'Minimum quantity per product, and the minimum order amount or quantity.',
            'storefront_policies' => 'Privacy, terms and delivery & return pages shown on every storefront.',
            'referral_settings' => 'The multi-level Partner Network programme configuration.',
            'packages' => 'The subscription packages accounts can choose from.',
            'coupons' => 'Codes for package payments and wholesale orders, and who may use them.',
            'package_coupons' => 'Coupon codes partners can use when they pay for a package.',
            'kyc_batches' => 'Reusable verification forms: a set of groups, each with options to choose from and the evidence each option needs.',
            'kyc_settings' => 'Whether a passport, driving licence or trade licence is asked for again once it expires.',
            'account_verification_settings' => 'Whether mobile number verification is a required onboarding step.',
            'product_deletion_settings' => 'Which product statuses may be deleted: all statuses, or drafts only.',
            'activity_log_retention' => 'How many days the activity log is kept before it is cleared automatically.',
            'sms' => 'The SMS gateway, the email server, and which notifications they send.',
            'branding' => 'The platform logo and browser icon.',
            'company_profile' => 'The registered company name, office address, contact details and VAT/TIN numbers printed on invoices and receipts.',
            'storage' => 'Where uploaded files are kept, and the Cloudflare R2 connection.',
            'backups' => 'The nightly copy of the database, where it goes and how long it is kept.',
            'steadfast' => 'Steadfast Courier keys, the on/off switch, and the callback details to enter in Steadfast.',
            'couriers' => 'Keys for Steadfast, Pathao, RedX and Carrybee, and which courier gets your parcels.',
        ],
    ],

    /*
     * Admin → Settings → Company details: who Banij legally is, as every
     * invoice and receipt prints it.
     */
    'company' => [
        'title' => 'Company details',
        'description' => 'The legal company behind Banij. Every invoice and receipt is issued under these details.',
        'identity' => 'Company',
        'identity_help' => 'The registered company name heads every document, with the trading name beneath it.',
        'contact' => 'Office contact',
        'contact_help' => 'Printed under the company name so customers know where to reach you.',
        'registration' => 'Registration numbers',
        'registration_help' => 'Business customers need these for their own VAT and tax records. Leave a field blank to leave it off.',
        'document' => 'Document note',
        'document_help' => 'An optional note printed at the bottom of every invoice and receipt, such as payment terms or a thank-you.',
        'legal_name' => 'Registered company name',
        'legal_name_placeholder' => 'Winter Technologies Limited',
        'trading_name' => 'Trading name',
        'trading_name_placeholder' => 'Banij',
        'address' => 'Office address',
        'phone' => 'Office phone',
        'email' => 'Office email',
        'website' => 'Website',
        'bin' => 'VAT BIN',
        'tin' => 'TIN',
        'trade_licence' => 'Trade licence no.',
        'document_note' => 'Note',
        'not_set' => 'Not set',
        'preview' => 'How it prints',
        'saved' => 'Company details saved. New invoices and receipts use them straight away.',
    ],
];
