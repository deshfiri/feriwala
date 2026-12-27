<?php

namespace App\Domain\Order\Queries;

use App\Domain\Billing\Models\Payment;
use App\Integrations\Payment\Data\GatewayCapability;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Integrations\Payment\PaymentGatewayManager;

/**
 * Ask the gateway a payment was started at whether its payer in fact paid there, before
 * that attempt is given up for another: money is never taken twice.
 */
class PaidAtGateway
{
    public function __construct(protected PaymentGatewayManager $gateways) {}

    /**
     * @return string|null the gateway's reference for the payment when it says it was paid
     */
    public function reference(Payment $payment): ?string
    {
        try {
            return $this->answer($payment);
        } catch (GatewayUnavailable) {
            // It cannot say — and a gateway that is down is often why the payer is here.
            return null;
        }
    }

    /**
     * The same, for a caller that may not go on without an answer.
     *
     * @return string|null the gateway's reference when it was paid, null only when it was not
     *
     * @throws GatewayUnavailable when the gateway cannot say
     */
    public function answer(Payment $payment): ?string
    {
        $gateway = (string) $payment->gateway;

        if ($gateway === '' || ! $this->gateways->isImplemented($gateway)) {
            return null;
        }

        $driver = $this->gateways->driver($gateway);

        if (! $driver->supports(GatewayCapability::StatusQuery)) {
            return null;
        }

        $result = $driver->status((string) ($payment->gateway_reference ?: $payment->reference));

        return $result->isPaid() ? $result->gatewayReference : null;
    }
}
