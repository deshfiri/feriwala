<?php

/*
 * The Platform fee (D140): Banij's share of what a sale's products come to.
 */
return [

    'categories' => [
        'partner_cod' => 'Partner Selling, cash on delivery',
        'partner_online' => 'Partner Selling, paid online',
    ],

    // Admin → Settings → Payments.
    'settings' => [
        'title' => 'Platform fee',
        'description' => 'A share of the product price after discounts. Delivery, tax and other fees never count. A change is for new orders only; orders already placed keep their rate.',
        'off' => 'Off',
        'example' => ':fee on :products of products',
        'percent' => 'Rate (%)',
        'switch' => 'Charge the Platform fee: :category',
        'percent_invalid' => 'Enter a rate from 0 to :max, with at most two decimals.',
        'saved' => 'Platform fee saved.',
        'history' => 'Change history',
        'started_at' => 'Started at :rate',
    ],

    // A wallet's history.
    'ledger' => [
        'returned' => 'Platform fee given back for order :order',
        'returned_reason' => 'Products of order :order came back, and their part of the Platform fee with them.',
    ],
];
