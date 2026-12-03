<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Fraud protection (D47)
    |--------------------------------------------------------------------------
    |
    | Only the addresses of the courier services asked about customers. Every
    | switch and limit is set by staff under Admin → Fraud protection, and the
    | details Banij signs in with are encrypted in settings, never here.
    |
    | Steadfast's address is its booking address (config/courier.php).
    |
    */

    'connect_timeout' => 5,
    'timeout' => 12,

    'pathao' => [
        'token_url' => 'https://api-hermes.pathao.com/aladdin/api/v1/issue-token',
        'history_url' => 'https://merchant.pathao.com/api/v1/user/success',
    ],

    'bdcourier' => [
        'url' => 'https://api.bdcourier.com/courier-check',
    ],

];
