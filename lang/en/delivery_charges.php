<?php

return [
    'rates' => [
        'inside_dhaka' => [
            'title' => 'Inside Dhaka',
        ],
        'sub_dhaka' => [
            'title' => 'Sub-Dhaka',
        ],
        'outside_dhaka' => [
            'title' => 'Outside Dhaka',
        ],
        'wholesale' => [
            'title' => 'Wholesale purchases',
            'description' => 'For a partner buying for themselves. Charged once per order.',
        ],
    ],

    'free' => 'Free delivery',
    'not_set' => 'Not set',
    'customer_not_ready' => 'Customers cannot check out until every zone (Inside Dhaka, Sub-Dhaka and Outside Dhaka) has a delivery charge.',

    'actions' => [
        'deactivate' => 'Deactivate',
        'deactivate_confirm' => 'Deactivate this delivery charge? Customers will not be able to order to this area until a new charge is set.',
    ],

    'form' => [
        'amount' => 'Delivery charge per order',
        'amount_help' => 'In Taka. 0 is free delivery.',
        'note' => 'Note',
        'save' => 'Save',
    ],

    'preview' => [
        'delivery_tax' => 'Delivery tax (:label)',
        'delivery_tax_included' => 'Included in the delivery charge',
    ],

    'flash' => [
        'saved' => 'Delivery charge saved. It applies to new orders.',
        'deactivated' => 'Delivery charge deactivated.',
    ],
];
