<?php

return [
    'title' => 'Partner storefront payments',
    'description' => 'Every partner website\'s online payment is taken by Banij through one gateway: customers choose "Online payment" and are sent from the shop straight to this gateway\'s checkout, then back to the shop.',
    'not_available' => 'Not available on this installation yet. It is switched on (PAYMENT_HUB_AVAILABLE) once the gateway has approved Banij collecting payments for several partner websites. Until then, storefront online payments work as before.',
    'enabled' => 'Take storefront online payments through the hub',
    'default_gateway' => 'Default gateway',
    'default_hint' => 'New payment attempts use it; a payment already sent to a gateway keeps that gateway. There is no automatic switch to another gateway: if this one stops taking payments, storefronts stop offering online payment.',
    'not_ready' => 'not switched on or missing credentials',
    'choose' => 'Choose a gateway',
    'save' => 'Save',
    'saved' => 'Storefront payment settings saved.',
    'status_on' => 'On',
    'status_off' => 'Off',
    'default_missing' => 'The default gateway cannot take payments right now, so storefronts are not offering online payment.',
    'refused' => [
        'not_supported' => 'The payment hub cannot use that gateway.',
        'not_ready' => 'That gateway is not switched on, or its credentials are incomplete. Set it up first.',
        'not_available' => 'The payment hub is not available on this installation yet.',
        'not_https' => 'Banij\'s address (APP_URL) must start with https:// before storefronts can send customers to it to pay.',
        'no_default' => 'Choose a default gateway that can take payments before switching the hub on.',
        'default_in_use' => 'This gateway takes every storefront\'s online payments. Choose another default, or switch the hub off, before switching it off.',
    ],
    'link' => [
        'invalid' => 'This payment link is not valid. Please go back to the shop and try again.',
    ],
    'website' => [
        'title' => 'Online payment',
        'description' => 'Whether customers of this shop can pay online. Cash on delivery is not affected.',
        'enabled' => 'Offer online payment at checkout',
        'saved' => 'Online payment setting saved.',
        'unavailable' => 'Banij has no online gateway taking payments right now, so the checkout will not offer it either way.',
    ],
];
