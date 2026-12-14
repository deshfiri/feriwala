<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLinkToken;
use App\Domain\Order\Models\Order;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Issues and resolves Banij payment hub links (D41).
 *
 * A token is 32 random bytes, base64url — unguessable, opaque, carrying
 * nothing. Only its SHA-256 is stored, so the table cannot be turned back
 * into working links. A link lives for `payment.storefront_hub.token_ttl`
 * seconds (15 minutes by default), never past the payment's own window.
 */
class PaymentLinkTokens
{
    /**
     * A fresh link for the order's payment.
     *
     * `$until` is for a link sent to the customer rather than opened at a
     * checkout (D68): it lasts until then — still never past the payment's own
     * window — instead of the hub's few minutes.
     *
     * @return array{token: string, url: string, expires_at: CarbonImmutable, record: PaymentLinkToken}
     */
    public function issue(Order $order, Payment $payment, ?CarbonImmutable $until = null): array
    {
        if ($order->website_id === null || $order->gatewayPayment()?->id !== $payment->id) {
            throw new LogicException('A payment link is issued for a website order\'s own payment.');
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $ttl = max(60, (int) config('payment.storefront_hub.token_ttl', 900));
        $expiresAt = $until ?? CarbonImmutable::now()->addSeconds($ttl);

        if ($payment->expires_at !== null && $payment->expires_at->lessThan($expiresAt)) {
            $expiresAt = $payment->expires_at;
        }

        $record = PaymentLinkToken::query()->create([
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'website_id' => $order->website_id,
            'token_hash' => self::hash($token),
            'expires_at' => $expiresAt,
        ]);

        return [
            'token' => $token,
            // Always on the registered Banij domain (APP_URL), whichever host the API was called on.
            'url' => rtrim((string) config('app.url'), '/').route('payments.link', $token, false),
            'expires_at' => $expiresAt,
            'record' => $record,
        ];
    }

    /** The link a token names, expired or not; null for a token never issued. */
    public function find(string $token): ?PaymentLinkToken
    {
        if (preg_match('/^[A-Za-z0-9_-]{32,64}$/', $token) !== 1) {
            return null;
        }

        /** @var PaymentLinkToken|null $record */
        $record = PaymentLinkToken::query()->where('token_hash', self::hash($token))->first();

        return $record;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
