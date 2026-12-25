<?php

return [
    'title' => 'SMS & Email',
    'description' => 'Text messages and email: whether they go out, through which SMS provider and mail server, and what a website SMS costs.',
    'nav' => 'SMS & Email',

    'saved' => 'SMS settings saved.',
    'credentials_saved' => 'SMS provider credentials saved.',

    'switch' => [
        'title' => 'Sending',
        'description' => 'With this off, no text message is sent at all.',
        'enabled' => 'Send text messages',
        'disabled_notice' => 'SMS is switched off. Messages are recorded as suppressed rather than queued.',
        'unavailable_notice' => 'The selected provider is not set up yet, so nothing can be sent.',
    ],

    'providers' => [
        'title' => 'Providers',
        'description' => 'The companies that can send your text messages.',
        'active' => 'In use',
        'not_implemented' => 'Not built yet',
        'not_configured' => 'Needs credentials',
        'available' => 'Available',
        'choose' => 'Provider',
        'submit' => 'Save',
    ],

    'balance' => [
        'check' => 'Check balance',
        'result' => 'Balance: :balance',
        'not_reported' => 'This provider does not report a balance.',
    ],

    'test' => [
        'title' => 'Send a test message',
        'recipient' => 'Mobile number',
        'submit' => 'Send test',
        'body' => 'Banij test message: this SMS provider is working.',
        'sent' => 'The provider accepted the test message.',
        'failed' => 'The test message was not sent: :reason',
        'unavailable' => 'That SMS provider has no driver, so it cannot be tested.',
        'not_configured' => 'Save this provider\'s credentials before testing it.',
    ],

    'credentials' => [
        'set' => 'Saved',
        'missing' => 'Not set',
        'blank_help' => 'Stored encrypted. Leave a field blank to keep the stored value.',
        'submit' => 'Save credentials',
        'fields' => [
            'base_url' => 'API base address (https)',
            'api_token' => 'API token',
            'sid' => 'Sender ID (SID)',
        ],
    ],

    /*
     * Message bodies (§30.2). Kept short on purpose: Bangla is encoded as UCS-2,
     * so a segment is 70 characters rather than 160, and a template that reads
     * as one message in English can quietly cost three in Bangla.
     */
    'templates' => [
        'supplier_order_allocated' => 'Banij: new order :reference for you to supply, :quantity unit(s). Open your vendor panel to see it.',
        'mobile_verification' => 'Your Banij verification code is :code. It expires in 5 minutes. Do not share it with anyone.',
        'cod_confirmation' => 'Your code to confirm order :reference is :code. It expires in 5 minutes. Do not share it with anyone.',
        'storefront_password_reset' => ':shop: reset your password here: :url (valid :minutes minutes). Ignore this if you did not ask.',
        'storefront_customer_verification' => ':shop: your code is :code. It expires in :minutes minutes. Do not share it.',
        'kyc_deadline_missed' => 'Your Banij verification deadline has passed. Send your documents to restore your account.',
        'account_activated' => 'Your Banij account is now active. You can sign in and start trading.',
        'payment_received' => 'Banij received your payment of :amount. Reference :reference.',
        'payment_received_subject' => 'We received your payment',
    ],

    /*
     * Keyed by the raw event string, which contains dots — fetch the array
     * whole and index it (`SmsEvent::describe()`), never path into it.
     */
    'events' => [
        'supplier_order_allocated' => [
            'title' => 'New order for a vendor',
            'description' => 'Tells a vendor that Banij gave it an order line to supply, with the order number.',
        ],
        'account.activated' => [
            'title' => 'Account activated',
            'description' => 'Sent when a business account is approved and can start trading.',
        ],
        'payment.received' => [
            'title' => 'Payment received',
            'description' => 'Sent when a payment is confirmed, with its amount and reference.',
        ],
        'wallet.balance_low' => [
            'title' => 'Wallet balance low',
            'description' => 'Sent when a wallet drops below its low-balance threshold.',
        ],
        'kyc_deadline_missed' => [
            'title' => 'KYC deadline missed',
            'description' => 'Sent when an account misses its verification deadline.',
        ],
        'mobile_verification' => [
            'title' => 'Mobile verification code',
            'description' => 'The one-time code a customer enters to verify their mobile number.',
        ],
        'supplier_mobile_verification' => [
            'title' => 'Vendor mobile verification code',
            'description' => 'The one-time code a vendor enters to verify their mobile number.',
        ],
        'cod_confirmation' => [
            'title' => 'Cash on delivery confirmation code',
            'description' => 'The one-time code a buyer enters to confirm a cash-on-delivery order.',
        ],
        'unfinished_order_reminder' => [
            'title' => 'Unfinished order reminder',
            'description' => 'Sent to a shopper who left a website\'s checkout without ordering, by the partner or by itself. Charged to the shop owner\'s wallet.',
        ],
        'website_payment_link' => [
            'title' => 'Payment links for partner orders',
            'description' => 'The link a customer pays from when a partner takes an order for them to be paid online. Sent when the order is placed and whenever the partner sends it again. Charged to the shop owner\'s wallet.',
        ],
        'website_order_update' => [
            'title' => 'Website order updates',
            'description' => 'What a partner website tells its customer about their order (confirmed, paid, dispatched, delivered, cancelled), when the shop has switched SMS on. Charged to the shop owner\'s wallet.',
        ],
        'partner_announcement' => [
            'title' => 'Partner notifications',
            'description' => 'Notifications Banij sends its partners from Admin → Notifications → Partner Notifications, to verified Bangladeshi mobiles only.',
        ],
        'vendor_announcement' => [
            'title' => 'Vendor notifications',
            'description' => 'Notifications Banij sends its vendors from Admin → Notifications → Vendor Notifications, to Bangladeshi mobiles only.',
        ],
        'support_ticket_update' => [
            'title' => 'Support ticket updates',
            'description' => 'Tells a partner their support ticket was answered or changed, with a short link to it. Sent only while SMS is switched on under Admin → Support → Settings.',
        ],
        'storefront_password_reset' => [
            'title' => 'Website password reset link',
            'description' => 'The link a partner website\'s customer opens to choose a new password, when they ask by mobile number.',
        ],
        'storefront_customer_verification' => [
            'title' => 'Website account verification code',
            'description' => 'The one-time code a partner website\'s customer enters to prove their mobile number when opening or using their account. Charged to the shop owner\'s wallet.',
        ],
    ],

    'event_switch' => [
        'title' => 'Messages by event',
        'description' => 'Turn text messages on or off for each event. Switching one off also stops its messages already waiting in the queue.',
        'toggle' => 'Send an SMS for :event',
        'code_warning' => 'One-time code. With this off, nobody receives it — they cannot finish verifying their mobile or confirm a cash-on-delivery order.',
        'confirm_code_off' => 'Switch off ":event"? Nobody will receive this code, so they will not be able to finish verifying their mobile or confirm a cash-on-delivery order until you switch it back on.',
        'code_off' => 'Verification codes by SMS are switched off right now, so no code can be sent. Please contact support.',
        'sent' => ':count sent',
        'global_off' => 'SMS is switched off above, so nothing is sent whatever these say.',
        'read_only' => 'You can see which events send SMS, but changing them needs the permission to manage SMS.',
        'enabled' => 'SMS for :event switched on.',
        'disabled' => 'SMS for :event switched off.',
    ],

    'history' => [
        'title' => 'Recent messages',
        'description' => 'Delivery status, and every message that failed.',
        'empty' => 'Nothing has been sent yet.',
        'event' => 'Event',
        'recipient' => 'To',
        'status' => 'Status',
        'segments' => ':count segment|:count segments',
        'attempts' => ':count attempt|:count attempts',
        'search' => 'Search by number',
        'all_statuses' => 'All statuses',
        'no_matches' => 'No message matches.',
        'sent_at' => 'Sent',
        'details' => 'Details',
    ],

    'storefront_verification' => [
        'title' => 'Storefront order confirmation',
        'description' => 'Cash-on-delivery customers confirm their order with an SMS code. Turn this on to require it for every storefront; otherwise each Partner decides for their own.',
        'label' => 'Require the SMS code on every storefront',
        'save' => 'Save',
        'saved' => 'Storefront order confirmation policy saved.',
    ],
];
