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
