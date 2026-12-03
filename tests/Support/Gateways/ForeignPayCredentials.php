<?php

namespace Tests\Support\Gateways;

use App\Integrations\Payment\Gateways\GatewayCredentials;

class ForeignPayCredentials extends GatewayCredentials
{
    public function gateway(): string
    {
        return 'foreignpay';
    }

    /**
     * @return array<int, string>
     */
    public function requiredKeys(): array
    {
        return ['secret_key'];
    }
}
