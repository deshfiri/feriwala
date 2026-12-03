<?php

namespace Tests\Support\Gateways;

use App\Integrations\Payment\Gateways\GatewayCredentials;

class TestPayCredentials extends GatewayCredentials
{
    public function gateway(): string
    {
        return 'testpay';
    }

    /**
     * @return array<int, string>
     */
    public function requiredKeys(): array
    {
        return ['store_id', 'signature_key'];
    }
}
