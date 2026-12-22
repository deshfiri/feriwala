<?php

return [
    'title' => 'Messaging',

    'mail' => [
        'title' => 'Banij email server (SMTP)',
        'description' => 'For Banij\'s own email: account emails, staff alerts, partner updates and contact-form messages. Until it is switched on, mail is sent as the server configuration says.',
        'storefront_title' => 'Storefront email server (SMTP)',
        'storefront_description' => 'For what partners\' storefronts send their shoppers: order updates, password resets and verification codes, in each shop\'s own name and design. Until it is switched on, storefront email goes out through the Banij email server.',
        'enable_first' => 'Switch this server on and save it first. A test only checks a server that is switched on.',
        'not_delivering' => 'Email is not being delivered: it is only written to the server log (:transport). Fill in this server, switch it on and send a test.',
        'delivering' => 'Delivering through :transport.',
        'borrowing' => 'Not set up: storefront email goes out through the Banij email server.',
        'enabled' => 'Send email through this SMTP server',
        'host' => 'SMTP host',
        'port' => 'Port',
        'encryption' => 'Encryption',
        'encryption_tls' => 'TLS (STARTTLS)',
        'encryption_ssl' => 'SSL',
        'encryption_none' => 'None',
        'username' => 'Username',
        'password' => 'Password',
        'password_saved' => 'A password is saved. Leave empty to keep it.',
        'from_address' => 'From address',
        'from_name' => 'From name',
        'save' => 'Save email settings',
        'saved' => 'Email settings saved.',
        'test_to' => 'Send a test email to',
        'test' => 'Send test email',
        'test_sent' => 'A test email was sent to :email.',
        'test_failed' => 'The test email could not be sent: :error',
        'test_subject' => 'Banij test email',
        'test_body' => 'This is a test email from Banij. If you are reading it, the SMTP settings work.',
    ],

    'price' => [
        'title' => 'Website SMS price',
        'description' => 'What one SMS costs a partner when their website texts its customers, per SMS part (160 characters in English, 70 in Bangla). Charged after the SMS is sent; when the partner\'s wallet is empty the SMS still goes, and the charge is taken from the next money that arrives. Email is free. ৳0 charges nothing.',
        'label' => 'Price per SMS (৳)',
        'save' => 'Save price',
        'saved' => 'Website SMS price saved.',
    ],

    'website' => [
        'title' => 'Customer notifications',
        'description' => 'Tell your customers where their order stands. Email is free.',
        'email' => 'Email notifications (free)',
        'sms' => 'SMS notifications (:price per SMS)',
        'sms_terms' => 'Each SMS costs :price and is charged to your Banij wallet after it is sent. If your wallet has no money, your SMS still go out: the charges are taken together from the next money that comes in — a top-up, a profit or a sale.',
        'events_label' => 'Send for',
        'save' => 'Save notification settings',
        'saved' => 'Notification settings saved.',
        'owed' => 'SMS charges owed: :count SMS, :amount — taken from the next money in your wallet.',
        'charged_month' => 'SMS this month: :count, :amount',
        // Customer codes are always sent and charged to the shop (D53).
        'mandatory' => 'Sign-up and password-reset codes for your customers are always sent by SMS, even when your wallet is empty, and charged like your other SMS. They cannot be switched off.',
        'history' => [
            'title' => 'Recent SMS charges',
            'empty' => 'No SMS charged yet.',
            'parts' => ':count SMS parts',
            'paid' => 'Paid',
            'pending' => 'Waiting for balance',
            'kinds' => [
                'order_update' => 'Order update',
                'customer_code' => 'Customer code',
                'password_reset' => 'Password reset',
                'unfinished_order' => 'Unfinished order',
                'other' => 'SMS',
            ],
        ],
        'events' => [
            'order_confirmed' => 'Order confirmed',
            'payment_received' => 'Payment received',
            'order_dispatched' => 'Order dispatched',
            'order_delivered' => 'Order delivered',
            'order_cancelled' => 'Order cancelled',
        ],
        'ledger' => [
            'charge' => '{1} SMS notifications: 1 SMS|[2,*] SMS notifications: :count SMS',
        ],
        'customer' => 'Customer',
        'greeting' => 'Hello :name,',
        'view_order' => 'Track your order',
        'signature' => 'Thank you, :shop',
        'order_confirmed' => [
            'subject' => 'Your order :order is confirmed',
            'body' => 'Thank you for shopping with :shop. Your order :order is confirmed and we are getting it ready.',
            'sms' => ':shop: your order :order is confirmed. Thank you!',
        ],
        'payment_received' => [
            'subject' => 'Payment received for order :order',
            'body' => 'We have received your payment for order :order. We are getting it ready.',
            'sms' => ':shop: payment received for order :order. Thank you!',
        ],
        'order_dispatched' => [
            'subject' => 'Your order :order is on its way',
            'body' => 'Good news: your order :order has been handed to the courier and is on its way to you.',
            'sms' => ':shop: your order :order is on its way.',
        ],
        'order_delivered' => [
            'subject' => 'Your order :order was delivered',
            'body' => 'Your order :order has been delivered. We hope you enjoy it.',
            'sms' => ':shop: your order :order was delivered. Thank you!',
        ],
        'order_cancelled' => [
            'subject' => 'Your order :order was cancelled',
            'body' => 'Your order :order has been cancelled. If you paid for it, your refund is on its way.',
            'sms' => ':shop: your order :order was cancelled.',
        ],
        'unfinished_order' => [
            'sms' => ':shop: your cart is waiting. Finish your order: :url',
            'whatsapp' => 'Hello :name, this is :shop. You left some items in your cart. You can finish your order here: :url',
        ],
        'payment_link' => [
            'subject' => 'Pay for your order :order',
            'body' => ':shop has taken your order :order. The total is :amount. Pay securely online with the button below.',
            'button' => 'Pay :amount now',
            'deadline' => 'Please pay by :deadline. After that the order is cancelled.',
            'sms' => ':shop: pay :amount for order :order by :deadline: :url',
        ],
    ],

    /*
     * The storefront email design (resources/views/mail/storefront.blade.php):
     * the labels around an order, in the shop's name.
     */
    'storefront_mail' => [
        'order_number' => 'Order :reference',
        'placed_on' => 'Placed :date',
        'items' => 'Your order',
        'quantity' => 'Qty :quantity',
        'totals' => [
            'subtotal' => 'Subtotal',
            'discount' => 'Discount',
            'delivery' => 'Delivery',
            'total' => 'Total',
        ],
        'deliver_to' => 'Delivering to',
        'payment' => 'Payment',
        'payments' => [
            'cod' => 'Cash on delivery',
            'online' => 'Paid online',
            'online_due' => 'To pay online',
        ],
        'visit_shop' => 'Visit our shop',
        'badges' => [
            'order_confirmed' => 'Order confirmed',
            'payment_received' => 'Payment received',
            'order_dispatched' => 'On its way',
            'order_delivered' => 'Delivered',
            'order_cancelled' => 'Order cancelled',
            'payment_link' => 'Payment requested',
        ],
    ],
];
