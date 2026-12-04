<?php

use App\Domain\Courier\Enums\CourierProviderCode;
use App\Integrations\Courier\Drivers\CarrybeeCourierDriver;
use App\Integrations\Courier\Drivers\ManualCourierDriver;
use App\Integrations\Courier\Drivers\PathaoCourierDriver;
use App\Integrations\Courier\Drivers\RedxCourierDriver;
use App\Integrations\Courier\Drivers\SteadfastCourierDriver;

return [

    /*
    |--------------------------------------------------------------------------
    | Courier drivers
    |--------------------------------------------------------------------------
    |
    | Every CourierProviderCode this application knows about, and the driver
    | class behind it. Only `manual` has one in this batch (D8) -- Steadfast
    | and Pathao are seeded as disabled, credential-less `courier_providers`
    | rows (see the create_courier_providers migration) with no entry here,
    | so CourierManager::isImplemented() answers false for them honestly
    | rather than pointing at a class that does not exist.
    |
    */

    'drivers' => [
        CourierProviderCode::Manual->value => ManualCourierDriver::class,
        CourierProviderCode::Steadfast->value => SteadfastCourierDriver::class,
        CourierProviderCode::Pathao->value => PathaoCourierDriver::class,
        CourierProviderCode::Redx->value => RedxCourierDriver::class,
        CourierProviderCode::Carrybee->value => CarrybeeCourierDriver::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Steadfast
    |--------------------------------------------------------------------------
    |
    | Credentials are never configured here: they live encrypted in settings
    | (`courier.steadfast.*`). This block holds only what is not secret.
    |
    | `default_base_url` is the host Steadfast's own maintained package documents
    | in its README. The package's config file ships a different default
    | (portal.packzy.com); Steadfast serves the same API from both hosts, so
    | both are allowed and an administrator can choose either.
    |
    | In production the base address must be https and its host must be listed in
    | `allowed_hosts` -- the API key travels in every request, so an address an
    | administrator can type must not be able to point it somewhere else.
    |
    */

    'steadfast' => [
        'default_base_url' => 'https://portal.steadfast.com.bd/api/v1',
        'allowed_hosts' => ['portal.steadfast.com.bd', 'portal.packzy.com'],
        'connect_timeout' => 5,
        'timeout' => 20,

        // The scheduled status check: how many parcels per run, and how long to
        // leave one alone before asking again -- longer after a failed check.
        'poll' => [
            'batch' => 50,
            'interval' => 600,
            'error_interval' => 1800,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pathao, RedX and Carrybee
    |--------------------------------------------------------------------------
    |
    | Their keys are never here: they live encrypted in settings
    | (`courier.<code>.*`, Settings → Couriers). Only the fixed addresses of
    | each courier's own API, live and test ("sandbox"), so a typed address can
    | never send a key somewhere else.
    |
    */
    'apis' => [
        'pathao' => [
            'live' => 'https://api-hermes.pathao.com',
            'sandbox' => 'https://courier-api-sandbox.pathao.com',
        ],
        'redx' => [
            'live' => 'https://openapi.redx.com.bd/v1.0.0-beta',
            'sandbox' => 'https://sandbox.redx.com.bd/v1.0.0-beta',
        ],
        'carrybee' => [
            'live' => 'https://developers.carrybee.com',
            'sandbox' => 'https://stage-sandbox.carrybee.com',
        ],
    ],
    'api_connect_timeout' => 5,
    'api_timeout' => 25,
    // How long a courier's list of cities and areas is kept before asking again.
    'area_list_hours' => 24,
    // The weight sent when Banij does not know a parcel's own (kg).
    'default_weight_kg' => 0.5,
];
