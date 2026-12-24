<?php

/*
 * What a Partner owes Banij: because a sale on their store came to less than the
 * product's wholesale price (D72), or a due Banij added by hand (D122).
 */
return [
    'title' => 'Pending payables',
    'description' => 'What you owe Banij. It is taken from your wallet as money arrives, oldest first.',
    'admin_title' => 'Partner payables',
    'admin_description' => 'What partners owe Banij, and how much has been recovered from their wallets.',
    'nav' => 'Payables',

    'totals' => [
        'original' => 'Total due',
        'outstanding' => 'Remaining due',
        'recovered' => 'Recovered',
        'reversed' => 'Cancelled or reversed',
        'open' => 'Open records',
    ],

    'fields' => [
        'reference' => 'Reference',
        'partner' => 'Partner',
        'order' => 'Order',
        'for' => 'For',
        'reason' => 'Reason',
        'staff_reference' => 'Reference',
        'added_by' => 'Added by',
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
        'increased' => 'Raised by Banij',
        'amount' => 'Amount',
        'reversed_staff' => 'Lowered, refunded or cancelled',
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

    'search_staff' => 'Search partner, order, reference or transaction',
    'search_partner' => 'Search order, reference or transaction',
    'all_statuses' => 'All statuses',
    'more_products' => 'and :count more',
    'each' => ':price each',
    'view' => 'View',
    'back' => 'Back to payables',
    'back_to_wallet' => 'Back to wallet',
    'summary_title' => 'Summary',
    'empty' => 'Nothing owed',
    'empty_body' => 'Anything you owe Banij is listed here.',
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
        'reversed_by_staff' => 'Lowered by Banij',
        'increased_by_staff' => 'Raised by Banij',
        'returned_by_staff' => 'Refunded to the wallet by Banij',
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
        'manual_recovered' => 'Due :reference',
        'manual_returned' => 'Due :reference given back',
        'adjusted' => 'Payable :reference adjusted by Banij, given back',
    ],

    'manual' => [
        'label' => 'Due added by Banij',
        'by_banij' => 'Banij',
        'reason_title' => 'Why this is owed',

        'add_button' => 'Add due',
        'add_title' => 'Add a due',
        'add_description' => 'It is taken from the partner\'s wallet now if there is money, and from money that arrives later until it is paid.',
        'partner' => 'Partner',
        'partner_placeholder' => 'Choose a partner',
        'partners_loading' => 'Loading partners',
        'amount' => 'Amount',
        'reason' => 'Reason',
        'reason_help' => 'The partner sees this.',
        'staff_reference' => 'Reference',
        'staff_reference_help' => 'Optional. An invoice or case number, for example.',
        'submit' => 'Add due',

        'errors' => [
            'partner' => 'Choose a partner.',
            'amount' => 'Enter an amount above zero.',
        ],

        'flash' => [
            'added' => 'Due :reference of :amount added.',
        ],
    ],

    'adjust' => [
        'button' => 'Adjust amount',
        'title' => 'Adjust amount',
        'description' => 'Set what this payable should be. Paying more is taken from the wallet as money arrives; anything paid above the new amount goes back to the wallet.',
        'cancel_button' => 'Cancel payable',
        'cancel_title' => 'Cancel this payable',
        'cancel_description' => 'Everything paid goes back to the wallet, nothing more is owed, and it cannot be adjusted again.',
        'cancel_submit' => 'Cancel payable',
        'submit' => 'Adjust amount',
        'confirm' => 'Set this payable to :amount?',
        'confirm_refund' => ':refund goes back to the partner\'s wallet.',
        'confirm_cancel' => 'Cancel :reference?',
        'now' => 'Now',
        'amount' => 'Amount',
        'new_amount' => 'New amount',
        'paid' => 'Paid',
        'outstanding' => 'Outstanding',
        'reason' => 'Reason',
        'reason_help' => 'The partner sees this.',
        'breakdown' => 'What this does',
        'breakdown_wait' => 'Working out the figures…',
        'change' => 'Change',
        'to_collect' => 'Added to collect',
        'let_go' => 'No longer owed',
        'refund' => 'Back to the wallet',
        'outstanding_after' => 'Outstanding after',
        'status_after' => 'Status after',
        'zero_status' => 'Adjusted to zero',
        'errors' => [
            'amount' => 'Enter zero or more.',
            'same' => 'It already stands at :amount.',
            'cancelled' => 'This payable is cancelled and cannot be changed.',
            'used' => 'This form was already used. Open it again.',
        ],
        'flash' => [
            'adjusted' => 'The payable now stands at :amount.',
            'adjusted_refunded' => 'The payable now stands at :amount. :refund went back to the wallet.',
            'cancelled' => 'The payable is cancelled. :refund went back to the wallet.',
        ],
    ],

    'pay_now' => 'Pay now',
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
