<?php

namespace Tests\Support\Gateways;

use App\Integrations\Payment\Data\GatewayCapability;
use App\Integrations\Payment\Data\GatewayRedirect;
use App\Integrations\Payment\Data\GatewayResult;
use App\Integrations\Payment\Data\PaymentIntent;
use App\Integrations\Payment\Gateways\Gateway;
use App\Integrations\Payment\Gateways\GatewayCredentials;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Http\Client\Factory as HttpClient;
use Illuminate\Http\Request;

/**
 * A gateway for tests that cannot take Taka, so a Taka payment through it is
 * converted at the administrator's rate (D4).
 */
class ForeignPayGateway extends Gateway
{
    public const HOST = 'https://foreignpay.example.test';

    public function __construct(
        protected HttpClient $http,
        protected ForeignPayCredentials $credentials,
    ) {}

    /**
     * Offer it alongside the real ones for this test.
     */
    public static function register(): void
    {
        config()->set('payment.gateways.foreignpay', [
            'checkout_hosts' => ['foreignpay.example.test'],
            'driver' => self::class,
            'enabled' => false,
            'label' => 'ForeignPay',
        ]);
    }

    public function capabilities(): array
    {
        return [GatewayCapability::Initiate, GatewayCapability::Verify];
    }

    public function supportedCurrencies(): array
    {
        return [Currency::USD, Currency::EUR, Currency::GBP];
    }

    public function initiate(PaymentIntent $intent): GatewayRedirect
    {
        $this->requireConfigured();

        return new GatewayRedirect(url: self::HOST.'/pay', gatewayReference: null);
    }

    public function handleCallback(Request $request): GatewayResult
    {
        return GatewayResult::failed(reference: null, error: 'No transaction named.', raw: $request->all());
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        return false;
    }

    public function verify(string $gatewayReference): GatewayResult
    {
        $this->requireConfigured();
        $body = $this->http->get(self::HOST.'/sessions/'.$gatewayReference)->json() ?? [];

        return GatewayResult::paid(
            reference: (string) $body['reference'],
            gatewayReference: $gatewayReference,
            amount: Money::fromDecimal((string) $body['amount'], Currency::from((string) $body['currency'])),
            raw: $body,
        );
    }

    protected function credentials(): GatewayCredentials
    {
        return $this->credentials;
    }
}
