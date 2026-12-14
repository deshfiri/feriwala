<?php

namespace App\Integrations\Payment\Data;

use App\Domain\Billing\Actions\PreparePaymentAttempt;
use App\Domain\Billing\Actions\QuoteGatewayCharge;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Models\Order;
use App\Support\Money\Money;

/**
 * Everything a gateway needs to start a payment.
 *
 * Built from a stored {@see Payment} rather than from request input, so the
 * amount sent to the gateway is always the amount Banij calculated (§36.1).
 */
class PaymentIntent
{
    public function __construct(
        public readonly string $reference,
        public readonly Money $amount,
        public readonly string $customerName,
        public readonly string $customerEmail,
        public readonly ?string $customerMobile,
        public readonly string $successUrl,
        public readonly string $failUrl,
        public readonly string $cancelUrl,
        public readonly string $ipnUrl,
        public readonly string $description,
        public readonly ?PayerAddress $payerAddress = null,

        /**
         * The identifier this attempt is known by at a provider that wants one
         * of its own per attempt (EPS's merchantTransactionId). Already saved on
         * the payment when the gateway is called.
         */
        public readonly ?string $attemptReference = null,
        public readonly ?string $ipAddress = null,

        /** @var list<string> what the payer's best address still lacks, when none was complete */
        public readonly array $payerAddressMissing = [],

        /**
         * What the payer actually owes, in the platform's currency. `amount` is
         * what the gateway is asked to collect and equals this unless an
         * exchange rate was applied (D4, amended).
         */
        public readonly ?Money $originalAmount = null,
    ) {}

    public static function forPayment(
        Payment $payment,
        string $successUrl,
        string $failUrl,
        string $cancelUrl,
        string $ipnUrl,
    ): self {
        $user = $payment->businessAccount?->owner;

        // A storefront customer pays for their own order (D12), and for what they
        // owe on an exchange (D35, amended 2027-01-16): the gateway is told who
        // they are, not who runs the shop.
        $order = Order::forGatewayPayment($payment);
        $customer = $order?->isPaidByItsCustomer() === true ? $order->customer : null;

        $attempt = app(PreparePaymentAttempt::class)->handle($payment);

        // What this gateway is asked for: the Taka amount, or its equivalent at
        // the administrator's rate, stamped on the payment before the call.
        $charge = app(QuoteGatewayCharge::class)->handle($payment);

        return new self(
            reference: $payment->reference,
            amount: $charge,
            customerName: $customer !== null ? (string) ($customer['name'] ?? '') : (string) $user?->name,
            // A customer who gave no email is not given the shop owner's: the
            // gateway gets Banij's own sending address instead.
            customerEmail: $customer !== null ? (string) (($customer['email'] ?? null) ?: config('mail.from.address')) : (string) $user?->email,
            customerMobile: $customer !== null ? ($customer['mobile'] ?? null) : $user?->mobile,
            successUrl: $successUrl,
            failUrl: $failUrl,
            cancelUrl: $cancelUrl,
            ipnUrl: $ipnUrl,
            description: $payment->purpose->label(),
            payerAddress: $attempt['address'],
            attemptReference: $attempt['reference'],
            // Laravel's own resolution, which honours the trusted-proxy
            // configuration and never reads a raw client-supplied header.
            ipAddress: request()->ip(),
            payerAddressMissing: $attempt['missing'],
            originalAmount: $payment->amount,
        );
    }
}
