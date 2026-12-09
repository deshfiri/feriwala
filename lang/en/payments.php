<?php

return [
    'title' => 'Payments',
    'description' => 'Every payment and every exchange with a gateway behind it.',
    'nav' => 'Payments',
    'caption' => 'Payments, newest first',
    'search_placeholder' => 'Reference, gateway transaction, or account',

    'needs_attention' => ':count payment needs reconciliation|:count payments need reconciliation',
    'needs_attention_help' => 'Money arrived for a purchase that had already closed. Nothing was activated and nothing was refunded — these are waiting on a person.',
    'only_reconciliation' => 'Needs reconciliation',
    'all_statuses' => 'Any status',
    'all_gateways' => 'Any gateway',

    'columns' => [
        'reference' => 'Payment',
        'account' => 'Account',
        'gateway' => 'Gateway',
        'gateway_reference' => 'Gateway transaction',
        'amount' => 'Amount',
        'status' => 'Status',
        'created' => 'Started',
        'completed' => 'Completed',
    ],

    'empty_title' => 'No payments yet',
    'empty_description' => 'They appear here as soon as somebody starts a checkout.',

    'open' => 'Open',
    'back' => 'Back to payments',

    'detail' => [
        'summary' => 'Payment',
        'purpose' => 'For',
        'invoice' => 'Invoice',
        'settled' => 'Settled amount',
        'initiated' => 'Sent to gateway',
        'expires' => 'Deadline',
        'failed' => 'Failed',
        'cancelled' => 'Cancelled',
        'failure_reason' => 'Failure reason',
        'none' => '—',
    ],

    'reconciliation' => [
        'title' => 'Needs reconciliation',
        'flagged' => 'Flagged :date',
        'help' => 'The gateway confirmed this payment after the checkout had closed. The account was not activated and the invoice was not changed. Refund or reconcile it with the provider, then record what was done.',
    ],

    'manual' => [
        'title' => 'Mark as paid',
        'help' => 'Use this when the customer paid at the gateway but the payment still reads failed, cancelled or stuck here. The gateway is asked to confirm the transaction first. Everything the payment unlocks then happens exactly as if the gateway had confirmed it, and your name and reason are recorded.',
        'confirm_first' => 'Marking a payment as paid needs your password again. Confirm it, and you will come back here.',
        'confirm' => 'Confirm your password',
        'reference' => 'Gateway transaction ID',
        'reference_hint' => 'The provider\'s own transaction or validation ID, from the gateway dashboard or the customer\'s receipt.',
        'reason' => 'Why you are marking it paid',
        'override' => 'The gateway could not confirm it, but I have seen the money arrive another way. Mark it paid anyway.',
        'confirm_box' => 'I confirm this money has really been received.',
        'submit' => 'Mark as paid',
        'done' => 'Payment :reference has been marked as paid.',
        'already' => 'Payment :reference was already paid. Nothing was changed.',
    ],

    'log' => [
        'title' => 'Gateway trail',
        'description' => 'Redacted before it was stored, and again before it was sent here: no credentials, no signatures, no unmasked personal data.',
        'empty' => 'Nothing has been exchanged with a gateway for this payment.',
        'inbound' => 'Received',
        'outbound' => 'Sent',
        'at' => 'When',
        'event' => 'Event',
        'outcome' => 'Outcome',
        'from' => 'From :ip',
        'show_payload' => 'Show payload',
        'hide_payload' => 'Hide payload',
        'withheld' => ':count field was withheld and is not shown here.|:count fields were withheld and are not shown here.',
    ],

    /*
     * The payment gateway fee (D54), in Admin → Settings → Payments.
     */
    'gateway_fee' => [
        'title' => 'Payment gateway fee',
        'description' => 'Charged on money paid through Banij\'s payment gateway: storefront orders paid online (instead of the COD fee) and Banij Hub balance top-ups.',
        'percent' => 'Fee (%)',
        'topup' => 'Banij Hub balance top-ups',
        'topup_partner' => 'Partner pays',
        'topup_partner_help' => 'The :percent% fee is added on top: a :amount top-up costs :total, and :amount is credited.',
        'topup_banij' => 'Banij pays (bonus)',
        'topup_banij_help' => 'Banij covers the :fee fee as a benefit: the partner pays :amount and is credited :amount.',
        'storefront' => 'Storefront online orders',
        'storefront_note' => 'Each partner chooses for their own storefront. By default the partner pays it from the order\'s settlement.',
        'website_title' => 'Payment gateway fee',
        'website_description' => 'Orders paid online carry a :percent% payment gateway fee instead of the COD fee. Choose who covers it.',
        'website_label' => 'Who pays',
        'website_off' => 'You pay it from the order\'s settlement (:percent%)',
        'website_on' => 'Your customer pays it, included in their total (:percent%)',
        'website_switch' => 'Customer pays the payment gateway fee',
        'website_switch_help' => 'On: :percent% is added to what the customer pays online (shown as part of the total, not as a separate fee). Off: the customer pays the order total and :percent% is taken from your settlement.',
        'website_partner_pays' => 'You pay (default)',
        'website_partner_pays_help' => 'Taken from the order\'s settlement. On a :amount order: your customer pays :customer, you receive :partner.',
        'website_customer_pays' => 'Customer pays',
        'website_customer_pays_help' => 'Added to your customer\'s total, never shown as a separate fee. On a :amount order: your customer pays :customer, you receive :partner.',
        'website_saved' => 'Payment gateway fee setting saved. New online orders use it.',
        'saved' => 'Payment gateway fee saved. New orders and top-ups use it from now on.',
    ],
];
