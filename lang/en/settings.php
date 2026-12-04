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
            'storefront_policies' => 'Privacy, terms and delivery & return pages shown on every storefront.',
            'referral_settings' => 'The multi-level Partner Network programme configuration.',
            'packages' => 'The subscription packages accounts can choose from.',
            'kyc_requirements' => 'Individual verification documents (the older screen). Groups, options and evidence slots are under KYC batches.',
            'kyc_batches' => 'Reusable verification forms: a batch of groups, each with options to choose from and the evidence each option needs.',
            'account_verification_settings' => 'Whether mobile number verification is a required onboarding step.',
            'product_deletion_settings' => 'Which product statuses may be deleted: all statuses, or drafts only.',
            'activity_log_retention' => 'How many days the activity log is kept before it is cleared automatically.',
            'sms' => 'The SMS gateway, the email server, and which notifications they send.',
            'branding' => 'The platform logo and browser icon.',
            'storage' => 'Where uploaded files are kept, and the Cloudflare R2 connection.',
            'steadfast' => 'Steadfast Courier keys, the on/off switch, and the callback details to enter in Steadfast.',
            'couriers' => 'Keys for Steadfast, Pathao, RedX and Carrybee, and which courier gets your parcels.',
        ],
    ],
];
