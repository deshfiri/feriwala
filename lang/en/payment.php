<?php

return [
    'refund' => [
        'recorded' => 'Refund :reference recorded — :status.',
    ],

    'return' => [
        'received' => 'Payment received. We are reviewing your application.',
        'checking' => 'We are confirming your payment. This page will update shortly.',
        'failed' => 'Your payment was not completed. You can try again.',
        'cancelled' => 'The payment was not completed at the gateway. You can try again.',
        'reconciling' => 'A payment reached us after this checkout expired. Our team is checking it — please do not pay again.',
    ],

    'checkout' => [
        'reconciling_title' => 'We are checking a payment',
        'reconciling_body' => 'A payment for this order reached us after the checkout expired. Do not pay again — our team will contact you once it has been sorted out.',
        'confirming' => 'Your last payment is still being confirmed. Wait for it before paying again.',
    ],
];
