<?php

use App\Integrations\Sms\Providers\GenNet\GenNetSmsProvider;
use App\Integrations\Sms\Providers\LogSmsProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Provider
    |--------------------------------------------------------------------------
    |
    | The `log` driver writes messages to the sms log channel instead of
    | sending them, so onboarding can be walked end to end before any merchant
    | account exists. Real providers arrive in Phase 8 (§30.1).
    |
    */

    'default' => env('SMS_PROVIDER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Global Switch
    |--------------------------------------------------------------------------
    |
    | §30 requires SMS to be disableable globally, by provider, and by event.
    | This is the global one; the finer controls live in settings so they can be
    | changed without a deploy.
    |
    */

    'enabled' => env('SMS_ENABLED', true),

    'providers' => [

        'log' => [
            'driver' => LogSmsProvider::class,
        ],

        // GenNet Push SMS (API v3.0.0). Its address, token and sender ID are
        // entered in the SMS settings screen and held encrypted; `timeout` is
        // the only thing read from here, in seconds.
        'gennet' => [
            'driver' => GenNetSmsProvider::class,
            'timeout' => (int) env('SMS_GENNET_TIMEOUT', 20),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | §30.2: delivery runs through queues so it never slows down the ERP.
    |
    */

    'queue' => env('SMS_QUEUE', 'sms'),

];
