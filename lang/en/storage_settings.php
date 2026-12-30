<?php

return [
    'title' => 'Storage (Cloudflare R2)',
    'description' => 'Where uploads are kept once R2 is on. Credentials are never shown again after saving.',
    'nav' => 'Storage settings',

    'status_title' => 'Status',
    'state' => [
        'enabled' => 'Switched on',
        'configured' => 'Configured, not switched on',
        'not_configured' => 'Not configured',
    ],

    'not_set' => 'Not set',
    'set' => 'Saved',
    'blank_keeps_existing' => 'Blank keeps the saved value.',

    'fields' => [
        'account_id' => 'Account ID',
        'access_key_id' => 'Access key ID',
        'secret_access_key' => 'Secret access key',
        'bucket' => 'Bucket',
        'endpoint' => 'Endpoint',
        'region' => 'Region',
        'public_domain' => 'Public domain',
        'default_visibility' => 'Default visibility',
        'signed_url_expiry_minutes' => 'Signed URL expiry (minutes)',
    ],

    'public_domain_help' => 'Only used for files stored with public visibility. Leave blank if none is set up yet.',
    'signed_url_expiry_help' => 'How long a signed link to a private file stays valid.',

    'visibility' => [
        'private' => 'Private (signed links only)',
        'public' => 'Public',
    ],

    'credentials_title' => 'Credentials',
    'credentials_description' => 'Tested before saving. If the test fails, nothing changes.',

    'reason' => 'Reason',
    'reason_placeholder' => 'Why this change is being made',

    'test_connection' => 'Test connection',
    'testing' => 'Testing…',
    'test_succeeded' => 'Connected to the bucket successfully.',
    'test_failed_generic' => 'Could not reach R2 with these settings.',

    'enable' => 'Switch on',
    'disable' => 'Switch off',

    'saved' => 'Storage settings saved.',
    'enabled' => 'Cloudflare R2 switched on.',
    'disabled' => 'Cloudflare R2 switched off.',

    // Where every uploaded file is today (2026-12-17).
    'files' => [
        'title' => 'Where files are kept',
        'description' => 'Private files always open through Banij, which checks who is asking first.',
        'all_on_r2' => 'All on Cloudflare R2',
        'some_on_server' => ':count still on this server',
        'on_r2' => ':count on Cloudflare R2',
        'on_server' => ':count on this server',
        'total' => 'All files',
        'kinds' => [
            'product_media' => 'Product pictures',
            'supplier_listing_media' => 'Vendor product pictures',
            'kyc_documents' => 'Partner verification documents',
            'supplier_kyc_documents' => 'Vendor verification documents',
            'support_files' => 'Support ticket files',
            'other_files' => 'Logos, banners, cases and everything else',
        ],
        'moves_itself' => 'Banij moves these to Cloudflare R2 every hour.',
        'copies' => 'Copies left on this server: :count. Last checked :time.',
    ],
];
