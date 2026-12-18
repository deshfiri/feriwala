<?php

/*
 * What a Partner owes Banij because a sale on their store came to less than the
 * product's wholesale price (D72).
 */
return [
    'title' => 'Pending payables',
    'description' => 'What you owe Banij for sales that came to less than the wholesale price. It is taken from your wallet as money arrives, oldest first.',
    'admin_title' => 'Partner payables',
    'admin_description' => 'What partners owe for sales that came to less than the wholesale price, and how much has been recovered.',
    'nav' => 'Payables',

    'totals' => [
        'outstanding' => 'Still owed',
        'recovered' => 'Recovered',
        'reversed' => 'Reversed',
        'open' => 'Open records',
    ],

    'fields' => [
        'reference' => 'Reference',
        'partner' => 'Partner',
        'order' => 'Order',
        'product' => 'Product',
        'variant' => 'Variant',
        'quantity' => 'Quantity',
        'selling_price' => 'Selling price',
        'wholesale_price' => 'Wholesale price',
        'wholesale_when_sold' => 'Wholesale price when sold',
        'sold_for' => 'Sold for',
        'wholesale_total' => 'Wholesale total',
        'shortfall' => 'Short by',
        'original' => 'Original amount',
        'recovered' => 'Recovered',
        'reversed' => 'Reversed',
        'remaining' => 'Remaining',
        'status' => 'Status',
        'created_at' => 'Created',
        'settled_at' => 'Settled',
        'reversed_at' => 'Reversed on',
        'transaction' => 'Wallet transaction',
        'from' => 'From',
        'to' => 'To',
    ],

    'search_staff' => 'Search partner, order or transaction',
    'search_partner' => 'Search order or transaction',
    'all_statuses' => 'All statuses',
    'more_products' => 'and :count more',
    'each' => ':price each',
    'view' => 'View',
    'back' => 'Back to payables',
    'back_to_wallet' => 'Back to wallet',
    'summary_title' => 'Summary',
    'empty' => 'Nothing owed',
    'empty_body' => 'When a sale comes to less than the wholesale price, what is missing is listed here.',
    'empty_filtered' => 'No records match your filters.',

    'reason_title' => 'Why this is owed',
    'reason_body' => 'The order sold for less than the wholesale price that applied when its profit was due. Banij paid the difference, so it is owed back.',
    'breakdown' => [
        'below_wholesale' => 'Below the wholesale price',
        'fees' => 'Cash on delivery or gateway charge',
        'earned' => 'Earned on the other products',
        'total' => 'Owed for this order',
    ],

    'history_title' => 'Recovery history',
    'history_empty' => 'Nothing has been taken yet.',
    'entries' => [
        'recovered_automatic' => 'Taken from the wallet',
        'recovered_by_partner' => 'Paid from the wallet by the partner',
        'returned' => 'Given back to the wallet',
        'reversed' => 'No longer owed',
    ],
    'by' => 'By :name',

    'settle' => [
        'button' => 'Settle payable',
        'title' => 'Settle what you owe',
        'body' => 'You owe :amount. Choose how to pay.',
        'wallet' => 'Pay from wallet',
        'wallet_full' => ':amount will be taken from your wallet.',
        'wallet_part' => ':amount will be taken from your wallet now. The rest stays owed until you add money.',
        'wallet_empty' => 'Your wallet has no money to spend right now.',
        'online' => 'Pay online',
        'online_body' => 'Add :amount to your wallet. What you owe is taken from it as soon as the payment arrives.',
        'pay_wallet' => 'Pay :amount',
        'pay_online' => 'Continue to payment',
    ],

    'wallet_notice' => [
        'title' => 'You owe :amount',
        'body' => 'Some sales came to less than the wholesale price. It is taken from your wallet as money arrives.',
        'top_up_body' => 'Add :amount to pay all of it. It is taken as soon as your payment arrives.',
        'top_up_body_with_charges' => 'Add :amount to pay all of it, with the delivery and return charges you still owe. It is taken as soon as your payment arrives.',
        'left' => 'You still owe :amount.',
        'view' => 'See what is owed',
    ],

    'reasons' => [
        'cancelled' => 'Order :order was cancelled.',
        'returned' => 'Products of order :order came back.',
    ],

    'ledger' => [
        'recovered' => 'Wholesale price shortfall :reference, order :order',
        'returned' => 'Wholesale price shortfall :reference given back, order :order',
    ],

    'pay_now' => 'Pay now',
    'pay_address_help' => 'Online payments are made with your billing address. Add it once: it is kept for every payment after.',
    'owed_label' => 'Amount due',

    'errors' => [
        'nothing_owed' => 'Nothing is owed any more.',
        'wallet_empty' => 'Your wallet has no money to spend right now. Add money to pay this.',
        'pay_failed' => 'The payment could not start. Please try again.',
    ],

    'flash' => [
        'paid' => ':amount paid from your wallet.',
        'nothing_owed' => 'You owe Banij nothing.',
    ],
];
