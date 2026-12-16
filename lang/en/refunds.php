<?php

return [
    'title' => 'Refunds',
    'description' => 'Approve or reject each refund, then give the money back.',
    'nav' => 'Refunds',
    'back' => 'All refunds',
    'view' => 'View',
    'search' => 'Order, payment, business or RFD code',
    'all' => 'All refunds',
    'to_send' => 'To be sent',
    'in_flight' => 'With the gateway',
    'empty' => 'No refunds yet',
    'empty_body' => 'A refund appears here when an order paid online has to be given money back.',
    'empty_filtered' => 'No refund matches',

    'totals' => [
        'requested' => 'Waiting for a decision',
        'to_send' => 'Approved, to be sent',
        'count' => 'Refunds: :count',
    ],

    'fields' => [
        'refund' => 'Refund',
        'for' => 'For',
        'business' => 'Business',
        'amount' => 'Amount',
        'status' => 'Status',
        'order' => 'Order',
        'case' => 'Return case',
        'customer' => 'Customer',
        'phone' => 'Phone',
        'reason' => 'Reason',
        'component' => 'Paid for',
        'payment' => 'Payment',
        'method' => 'Paid with',
        'gateway_reference' => 'Gateway reference',
        'paid' => 'Paid in total',
        'refunded' => 'Other refunds',
        'remaining' => 'Left to refund',
        'decision_note' => 'Note',
        'how' => 'How it was given back',
        'refund_reference' => 'Refund reference',
    ],

    'kinds' => [
        'partial_delivery' => 'Partial delivery',
        'undelivered' => 'Not delivered',
        'return' => 'Returned goods',
        'order_changed' => 'Order changed',
        'order' => 'Order',
        'cancelled' => 'Cancelled order',
        'fee' => 'Fee or top-up',
    ],

    'sections' => [
        'about' => 'What it is for',
        'money' => 'The payment',
        'steps' => 'History',
        'decide' => 'Decision',
        'give_back' => 'Give the money back',
    ],

    'steps' => [
        'requested' => 'Requested',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'sent' => 'Money sent back',
        'recorded' => 'Recorded as given back by hand',
        'by' => 'by :name',
    ],

    'decide' => [
        'help' => 'Approving moves no money yet: it is given back in the next step. Until then it can still be rejected.',
        'withdraw_help' => 'Not to be given back after all? It can still be rejected, because no money has moved.',
        'approve' => 'Approve',
        'reject' => 'Reject',
        'approve_title' => 'Approve this refund?',
        'reject_title' => 'Reject this refund?',
        'reject_body' => 'The customer is not refunded, and this request cannot be opened again.',
        'note' => 'Note (optional)',
        'why' => 'Why it is rejected',
    ],

    'send' => [
        'help' => ':method sends the money back to the customer.',
        'wallet_help' => 'The money goes back to the business\'s wallet.',
        'button' => 'Send refund',
        'title' => 'Send this refund?',
        'unanswered' => 'It was sent once and the gateway did not answer. Sending it again cannot pay twice.',
        'in_flight' => ':method has the refund and has not confirmed it yet. Banij checks again by itself.',
        'failed' => 'The last try failed: :reason',
    ],

    'record' => [
        'help' => ':method cannot be told to refund from here. Give the money back yourself, in its own panel or by a transfer, then record it.',
        'help_failed' => 'If you gave the money back another way, record it here.',
        'button' => 'Record as given back',
        'title' => 'Record this refund as given back',
        'body' => 'Only after the customer has the money. It cannot be changed afterwards.',
        'how' => 'How was it given back?',
        'how_hint' => 'For example: bKash to the customer\'s number, or refunded in the gateway\'s panel.',
        'reference' => 'Transaction number (optional)',
    ],

    'security' => [
        'password' => 'Confirm your password first. You come straight back here.',
        'password_button' => 'Confirm password',
        'two_factor' => 'Giving money back needs two-factor sign-in on your account.',
        'two_factor_button' => 'Turn on two-factor',
    ],

    'waiting' => [
        'requested' => 'A refund is waiting for a decision',
        'approved' => 'A refund is approved and not given back yet',
        'failed' => 'A refund could not be sent',
        'in_flight' => 'A refund is with the gateway',
        'open' => 'Open refund',
    ],

    'joined_instead' => 'Closed: refunded together with what the customer did not keep of the delivery.',
    'cancelled_instead' => 'Closed: the order was cancelled, and all of it is refunded instead.',
    'cancelled_reason' => 'Order :order was cancelled: :reason',
    'order_refunded' => 'All of the customer\'s money was given back.',

    'reopen' => [
        'title' => 'Refund it after all',
        'help' => 'This order was cancelled and the customer was told they would be refunded. Nothing is open for it now.',
        'button' => 'Open a new refund',
    ],

    'refused' => [
        'nothing_to_reopen' => 'There is nothing left to refund here, or a new request is already open.',
        'being_sent' => 'Somebody sent this refund a moment ago. Wait for the gateway\'s answer.',
        'send_instead' => 'This refund can be sent from here. Send it instead of recording it.',
        'in_flight' => 'The gateway already has this refund and has not answered yet. Recording it by hand could pay the customer twice.',
        'reference_used' => 'This transaction number is already on another refund. Check it.',
    ],

    'flash' => [
        'reopened' => 'A new refund request is open.',
        'sent' => 'Refund sent: the money is back.',
        'with_gateway' => 'Refund sent. The gateway confirms it later.',
        'unanswered' => 'The gateway did not answer, so the refund may not have gone. You can send it again.',
        'approved' => 'Refund approved. Give the money back next.',
        'rejected' => 'Refund rejected.',
        'recorded' => 'Refund recorded as given back.',
    ],
];
