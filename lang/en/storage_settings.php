<?php

return [
    'title' => 'Storage (Cloudflare R2)',
    'description' => 'Where uploaded files are kept once R2 is switched on. Credentials are stored encrypted and never shown again after saving.',
    'nav' => 'Storage settings',

    'status_title' => 'Status',
    'state' => [
        'enabled' => 'Switched on',
        'configured' => 'Configured, not switched on',
        'not_configured' => 'Not configured',
    ],

    'not_set' => 'Not set',
    'set' => 'Saved',
    'blank_keeps_existing' => 'Leave blank to keep the stored value.',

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
    'credentials_description' => 'Tested against R2 before anything is saved. If the test fails, nothing here is changed.',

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
        'description' => 'Counted from every uploaded file\'s own record. A private file, such as a photo on a support ticket, always opens at Banij\'s own address, wherever it is kept: Banij checks who is asking, then passes it on from Cloudflare R2.',
        'all_on_r2' => 'All on Cloudflare R2',
        'some_on_server' => ':count still on this server',
        'kind' => 'Files',
        'on_r2' => 'On Cloudflare R2',
        'on_server' => 'On this server',
        'total' => 'All files',
        'kinds' => [
            'product_media' => 'Product pictures',
            'supplier_listing_media' => 'Vendor product pictures',
            'kyc_documents' => 'Partner verification documents',
            'supplier_kyc_documents' => 'Vendor verification documents',
            'support_files' => 'Support ticket files',
            'other_files' => 'Logos, banners, cases and everything else',
        ],
        'moves_itself' => 'Every hour, Banij moves anything still on this server to Cloudflare R2, and removes its copy here once R2 is proved to hold the same file.',
        'copies' => 'Copies left on this server: :count. Last checked :time.',
    ],
];
