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
 * A second Taka gateway for tests: it signs nothing, offers no status lookup
 * and no refund, and is verified by our own reference.
 */
class TestPayGateway extends Gateway
{
    public const HOST = 'https://testpay.example.test';

    public function __construct(
        protected HttpClient $http,
        protected TestPayCredentials $credentials,
    ) {}

    /**
     * Offer it alongside the real ones for this test.
     */
    public static function register(): void
    {
        config()->set('payment.gateways.testpay', [
            'checkout_hosts' => ['testpay.example.test'],
            'driver' => self::class,
            'enabled' => false,
            'label' => 'TestPay',
        ]);
    }

    public function capabilities(): array
    {
        return [GatewayCapability::Initiate, GatewayCapability::Verify];
    }

    public function initiate(PaymentIntent $intent): GatewayRedirect
    {
        $this->requireConfigured();
        $body = $this->http->asJson()->post(self::HOST.'/jsonpost.php', ['tran_id' => $intent->reference])->json();

        return new GatewayRedirect(url: (string) ($body['payment_url'] ?? self::HOST.'/pay'), gatewayReference: null);
    }

    public function handleCallback(Request $request): GatewayResult
    {
        $reference = $request->input('mer_txnid');

        if (! is_string($reference) || $reference === '') {
            return GatewayResult::failed(reference: null, error: 'The gateway returned without naming a transaction.', raw: $request->all());
        }

        return GatewayResult::pending(reference: $reference, gatewayReference: $reference, raw: $request->all());
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        return false;
    }

    public function verify(string $gatewayReference): GatewayResult
    {
        $this->requireConfigured();
        $body = $this->http->get(self::HOST.'/trxcheck', ['request_id' => $gatewayReference])->json() ?? [];

        if (strtolower((string) ($body['pay_status'] ?? '')) !== 'successful') {
            return GatewayResult::pending($gatewayReference, $gatewayReference, $body);
        }

        return GatewayResult::paid(
            reference: (string) ($body['mer_txnid'] ?? $gatewayReference),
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
