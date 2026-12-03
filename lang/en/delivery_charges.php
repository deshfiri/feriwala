<?php

return [
    'rates' => [
        'inside_dhaka' => [
            'title' => 'Inside Dhaka',
            'description' => 'Customer orders delivered to an area in the Inside Dhaka zone.',
        ],
        'sub_dhaka' => [
            'title' => 'Sub-Dhaka',
            'description' => 'Customer orders delivered to an area in the Sub-Dhaka zone.',
        ],
        'outside_dhaka' => [
            'title' => 'Outside Dhaka',
            'description' => 'Customer orders delivered to an area in the Outside Dhaka zone.',
        ],
        'wholesale' => [
            'title' => 'Wholesale purchases',
            'description' => 'A partner buying products for themselves from the ERP. One charge per order.',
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
        'amount_help' => 'In Taka. Enter 0 for free delivery.',
        'note' => 'Note',
        'note_help' => 'Optional. Recorded in the audit log.',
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
