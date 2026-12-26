<?php

// The error pop-up and the fallback error page (App\Support\Errors\ErrorPresenter).
return [
    'labels' => [
        'close' => 'Close',
        'solution' => 'What you can do',
        'reference' => 'Error reference',
        'copy' => 'Copy',
        'copied' => 'Copied',
        'retry' => 'Try again',
        'reload' => 'Refresh page',
        'home' => 'Go to Dashboard',
        'partner_dashboard' => 'Partner\'s Dashboard',
        'back' => 'Go back',
        'code' => 'Error :status',
    ],

    'actions' => [
        'renew_package' => 'Renew Package',
        'upgrade_package' => 'Upgrade Package',
        'add_balance' => 'Add Balance',
        'verify_account' => 'Verify Account',
        'websites' => 'Manage Websites',
        'dashboard' => 'Go to Dashboard',
        'profile' => 'Go to Your Profile',
        'sign_in' => 'Sign In',
        'retry' => 'Try Again',
        'reload' => 'Refresh Page',
        'return_to_admin' => 'Return to Admin',
        'contact_support' => 'Contact Support',
    ],

    'retry_after' => '{1} You can try again in :seconds second.|[2,*] You can try again in :seconds seconds.',

    // Told instead of being moved to a dashboard (EnsureBusinessAccountIsActivated).
    'partner_page_as_staff' => 'You are signed in as Banij staff, and this page belongs to a Partner\'s business.',
    'partner_page_without_business' => 'That page is for a Partner with a business on Banij, and your sign-in does not belong to one.',

    'kinds' => [
        'package_expired' => [
            'title' => 'Your package has expired',
            'reason' => 'Your package has ended, so this feature is paused until it is renewed.',
            'solution' => 'Renew your package to carry on where you left off. Nothing has been deleted.',
        ],
        'package_feature' => [
            'title' => 'Not included in your package',
            'reason' => 'Your current package does not include this feature.',
            'solution' => 'Upgrade to a package that includes it, or contact support to find the right one.',
        ],
        'package_limit' => [
            'title' => 'Package limit reached',
            'reason' => 'You have used everything your package allows for this.',
            'solution' => 'Upgrade your package for a higher limit, or remove something you no longer need.',
        ],
        'wrong_account' => [
            'title' => 'Wrong account',
            'reason' => 'This page belongs to a different kind of account than the one you are signed in with.',
            'solution' => 'Sign in with the right account, or go back to your dashboard.',
        ],
        'permission' => [
            'title' => 'You don\'t have access',
            'reason' => 'Your role does not include permission for this page or action.',
            'solution' => 'Ask your account owner or administrator to give your role this permission.',
        ],
        'viewing_as_partner' => [
            'title' => 'You\'re viewing a partner\'s dashboard',
            'reason' => 'This browser is signed in as :name while you view their dashboard, so admin pages are closed.',
            'solution' => 'Return to admin to end the visit and open this page.',
        ],
        'account_inactive' => [
            'title' => 'Account not active',
            'reason' => 'This account is suspended or not active, so this action is not available.',
            'solution' => 'Contact support to find out why and how to restore the account.',
        ],
        'account_unverified' => [
            'title' => 'Verification needed',
            'reason' => 'Your account has to be verified before you can do this.',
            'solution' => 'Complete your account verification. You will be able to continue once it is approved.',
        ],
        'feature_restricted' => [
            'title' => 'Access Restricted',
            'reason' => 'Your access to this feature is currently restricted.',
            'solution' => 'Please open a support ticket for help. The rest of your account works as usual.',
        ],
        'supplier_not_approved' => [
            'title' => 'Vendor account not approved yet',
            'reason' => 'Your vendor account is not yet approved for this action.',
            'solution' => 'Complete your verification and wait for approval. We will let you know as soon as it is done.',
        ],
        'insufficient_balance' => [
            'title' => 'Not enough balance',
            'reason' => 'Your wallet does not have enough balance for this.',
            'solution' => 'Add balance to your wallet, then try again.',
        ],
        'website_expired' => [
            'title' => 'Website or domain expired',
            'reason' => 'The website or its domain has expired, so this is not available right now.',
            'solution' => 'Renew the website or its domain from your websites page.',
        ],
        'kyc' => [
            'title' => 'Verification incomplete',
            'reason' => 'Your verification documents are missing or not yet approved.',
            'solution' => 'Upload the documents asked for. You can carry on once they are approved.',
        ],
        'payment' => [
            'title' => 'Payment not completed',
            'reason' => 'The payment could not be completed.',
            'solution' => 'Check your payment details and try again. If money was taken, it will be settled automatically; contact support if it is not.',
        ],
        'integration' => [
            'title' => 'A connected service is not responding',
            'reason' => 'A service we work with (courier, SMS or payment provider) did not answer in time.',
            'solution' => 'Please try again in a few minutes. If it keeps happening, contact support with the reference below.',
        ],
        'refused' => [
            'title' => 'This can\'t be done',
            'reason' => 'This action is not allowed in the current situation.',
            'solution' => 'Check the details and try again, or contact support if you think it should work.',
        ],
        'validation' => [
            'title' => 'Please check the details',
            'reason' => 'Some of the information entered is missing or not valid.',
            'solution' => 'Correct the highlighted fields and try again.',
        ],
        'bad_request' => [
            'title' => 'Request not understood',
            'reason' => 'The request could not be understood.',
            'solution' => 'Refresh the page and try again.',
        ],
        'not_found' => [
            'title' => 'Page not found',
            'reason' => 'The page or item you are looking for does not exist, has been removed, or is not yours to see.',
            'solution' => 'Check the address, or go back to your dashboard and find it from there.',
        ],
        'method_not_allowed' => [
            'title' => 'Action not available here',
            'reason' => 'This action cannot be done from this page.',
            'solution' => 'Go back and use the buttons on the page.',
        ],
        'session_expired' => [
            'title' => 'Your session has expired',
            'reason' => 'The page was open for a long time, so it needs refreshing before it can save anything.',
            'solution' => 'Refresh the page and try again. If you were signed out, sign in again.',
        ],
        'too_many_requests' => [
            'title' => 'Too many attempts',
            'reason' => 'That was tried too many times in a short time.',
            'solution' => 'Wait a moment, then try again.',
        ],
        'payload_too_large' => [
            'title' => 'File too large',
            'reason' => 'What you sent is larger than allowed.',
            'solution' => 'Use a smaller file, or send fewer files at once.',
        ],
        'server' => [
            'title' => 'Something went wrong',
            'reason' => 'We hit an unexpected problem on our side. Nothing you did caused it, and it has been recorded.',
            'solution' => 'Please try again. If it keeps happening, contact support and quote the reference below.',
        ],
        'bad_gateway' => [
            'title' => 'Temporary connection problem',
            'reason' => 'Our server could not reach a service it needs.',
            'solution' => 'Please try again in a minute.',
        ],
        'unavailable' => [
            'title' => 'Temporarily unavailable',
            'reason' => 'We are doing maintenance or are very busy right now.',
            'solution' => 'Please try again in a few minutes.',
        ],
        'gateway_timeout' => [
            'title' => 'Taking too long',
            'reason' => 'The server took too long to answer.',
            'solution' => 'Please try again. Large reports or uploads may need a moment longer.',
        ],
        'http_version' => [
            'title' => 'Browser not supported',
            'reason' => 'Your browser used a connection type we do not support.',
            'solution' => 'Update your browser or try a different one.',
        ],
        'network' => [
            'title' => 'No connection',
            'reason' => 'We could not reach Banij. Your internet connection may have dropped.',
            'solution' => 'Check your connection, then try again.',
        ],
    ],

    // Admin → Error reports.
    'reports' => [
        'title' => 'Error reports',
        'description' => 'Technical errors people were shown a reference for. Search by the reference they quote.',
        'search' => 'Search by reference, page or error…',
        'empty' => 'No errors recorded. Good.',
        'no_matches' => 'No error matches that search.',
        'fields' => [
            'exception' => 'Error',
            'message' => 'Message',
            'location' => 'Where',
            'route' => 'Route',
            'url' => 'Page',
            'user' => 'Signed in as',
            'ip' => 'IP address',
            'trace' => 'Trace',
        ],
    ],
];
