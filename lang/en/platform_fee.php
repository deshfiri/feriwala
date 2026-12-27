<?php

/*
 * The Platform fee (D140): Banij's share of what a sale's products come to.
 */
return [

    'categories' => [
        'partner_cod' => 'Partner Selling, cash on delivery',
        'partner_online' => 'Partner Selling, paid online',
        'wholesale' => 'Wholesale buying',
        'vendor' => 'Vendors',
    ],

    // Among an order's charges, on every page and its invoice.
    'line' => 'Platform fee (:percent%)',
    // In a payment or a refund that is partly the fee.
    'included' => 'Includes Platform fee',

    // Admin → Settings → Payments.
    'settings' => [
        'title' => 'Platform fee',
        'description' => 'Worked out on products only, after discounts. A new rate also applies to orders and vendor payables not paid yet.',
        'off' => 'Off',
        'example' => ':fee on :products of products',
        'percent' => 'Rate (%)',
        'switch' => 'Charge the Platform fee: :category',
        'percent_invalid' => 'Enter a rate from 0 to :max, with at most two decimals.',
        'saved' => 'Platform fee saved.',
        'history' => 'Change history',
        'started_at' => 'Started at :rate',
        'started_off' => 'Started switched off',
    ],

    // Admin → Finance → Platform fees.
    'report' => [
        'title' => 'Platform fees',
        'description' => 'What the Platform fee brought in, what was given back and what is still to come.',
        'collected' => 'Collected',
        'refunded' => 'Refunded',
        'net' => 'Net',
        'pending' => 'Pending (estimate)',
        'by_category' => 'By category',
        'category' => 'Category',
        'total' => 'Total',
        'records' => 'Platform fee records',
        'columns' => [
            'on' => 'Order or payable',
            'charged' => 'Paid by',
            'products' => 'Products',
            'percent' => 'Rate',
            'amount' => 'Platform fee',
            'type' => 'Record',
            'transaction' => 'Transaction',
        ],
        'filters' => [
            'title' => 'Narrow the report',
            'charged' => 'Partner or vendor',
            'everyone' => 'All partners and vendors',
            'clear' => 'Clear partner or vendor',
            'partner' => 'Partner',
            'vendor' => 'Vendor',
            'categories' => 'All categories',
            'method' => 'Payment method',
            'methods' => 'All payment methods',
            'stage' => 'Order status',
            'stages' => 'All order statuses',
            'types' => 'All records',
        ],
        'types' => [
            'collected' => 'Collected',
            'refunded' => 'Refunded',
            'pending' => 'Pending',
        ],
        'methods' => [
            'cod' => 'Cash on delivery',
            'online' => 'Paid online',
            'wallet' => 'Banij wallet',
            'wallet_online' => 'Wallet and online',
        ],
        // Why it was not simply taken as the order or the payable was paid.
        'causes' => [
            'changed' => 'Order changed',
            'returned' => 'Products came back',
            'cancelled' => 'Order cancelled',
            'reopened' => 'To be settled again',
            'exchanged' => 'Exchange',
            'receivable' => 'Partner\'s own gateway',
        ],
        'search' => 'Search order, partner or vendor',
        'empty' => 'No Platform fees yet',
        'empty_body' => 'They are listed here once an order or a vendor payable is charged one.',
        'empty_filtered' => 'Nothing matches these filters',
    ],

    // A wallet's history.
    'ledger' => [
        'returned' => 'Platform fee given back for order :order',
        'returned_reason' => 'Products of order :order came back, and their part of the Platform fee with them.',
    ],

    // A vendor's wallet, entry by entry.
    'vendor_ledger' => [
        'charged' => 'Platform fee',
        'given_back' => 'Platform fee given back',
    ],
];
