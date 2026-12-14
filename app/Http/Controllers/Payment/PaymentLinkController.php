<?php

namespace App\Http\Controllers\Payment;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLinkToken;
use App\Domain\Billing\PaymentLinkTokens;
use App\Domain\Billing\StorefrontPaymentHub;
use App\Domain\Order\Actions\InitiateOrderPayment;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\WebsiteOrderLanding;
use App\Http\Controllers\Controller;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Integrations\Payment\Gateways\GatewayCredentials;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * `GET /pay/{token}` — the Banij payment hub link a storefront sends its
 * customer to (D41).
 *
 * No page of Banij's is ever shown on the way: the link is checked, the
 * payment's gateway is settled (the hub's default, on the first attempt),
 * the gateway's hosted checkout is opened and the browser is redirected
 * straight to it. Anything that stops that sends the customer back to the
 * shop they came from, with the outcome in the address, where they can try
 * again — never to an address from the request.
 *
 * Opening the link again within a few minutes reuses the checkout it opened
 * rather than starting another session; after that, a new session for the
 * **same** payment (and so the same merchant reference) — never a second
 * payment. The browser coming back from the gateway is not proof of
 * anything: only the gateway's verified answer settles the payment.
 *
 * Every answer is `no-store` with `Referrer-Policy: no-referrer`, so the
 * token is not cached and not passed on to the gateway in a Referer.
 */
class PaymentLinkController extends Controller
{
    public function __construct(
        protected PaymentLinkTokens $tokens,
        protected StorefrontPaymentHub $hub,
        protected InitiateOrderPayment $sessions,
        protected PaymentGatewayManager $gateways,
        protected WebsiteOrderLanding $landing,
        protected DistributedLock $lock,
    ) {}

    public function __invoke(Request $request, string $token): RedirectResponse|Response
    {
        $link = $this->tokens->find($token);

        if ($link === null) {
            return $this->private(response(__('payment_hub.link.invalid'), 404)->header('Content-Type', 'text/plain; charset=utf-8'));
        }

        $order = $link->order;
        /** @var Payment $payment */
        $payment = $link->payment;

        // An exchange's link opens what its customer owes now: a payment closed
        // because the amount changed gives way to the one made in its place, never
        // to a second one at the old amount (D35, amended 2027-01-16).
        if ($order->source === OrderSource::Exchange) {
            $payment = $order->gatewayPayment() ?? $payment;
        }

        $outcome = match (true) {
            $payment->status->isSettled(), $payment->status === PaymentStatus::Pending => 'return',
            $link->hasExpired() => 'expired',
            ! $order->awaitsPayment() => 'fail',
            default => null,
        };

        if ($outcome !== null) {
            return $this->back($order, $outcome);
        }

        /*
         * One opening at a time per payment. A double click, a second tab, a
         * link-preview bot or another link for the same payment would each
         * otherwise open its own gateway session — with EPS, its own
         * transaction. The second waits, then reuses the checkout the first opened.
         */
        try {
            return $this->lock->run(
                key: 'payment:open:'.$payment->id,
                callback: fn () => $this->open($request, $link, $order, $payment),
                ttlSeconds: 60,
                waitSeconds: 20,
            );
        } catch (LockTimeout) {
            return $this->back($order, 'fail');
        }
    }

    protected function open(Request $request, PaymentLinkToken $link, Order $order, Payment $payment): RedirectResponse|Response
    {
        $link->refresh();
        $payment->refresh();

        // Settled or handed on while this request waited its turn.
        if ($payment->status->isSettled() || $payment->status === PaymentStatus::Pending) {
            return $this->back($order, 'return');
        }

        $now = CarbonImmutable::now();
        $link->forceFill([
            'open_count' => $link->open_count + 1,
            'first_opened_at' => $link->first_opened_at ?? $now,
            'last_opened_at' => $now,
        ])->save();

        // Opened again a moment later, by this link or another for the same
        // payment: the checkout already open.
        $open = $this->reusableCheckout($payment);

        if ($open !== null) {
            return $this->private(redirect()->away($open, 303));
        }

        try {
            $this->settleGateway($payment);
            $url = $this->sessions->handle($order->refresh(), $request);
        } catch (OrderRefused) {
            // Refused for what the payment is now: being confirmed (or paid)
            // means "come back and see", anything else that it can be tried again.
            $status = $payment->refresh()->status;

            return $this->back($order, $status === PaymentStatus::Pending || $status->isSettled() ? 'return' : 'fail');
        } catch (GatewayUnavailable|ConnectionException|LockTimeout) {
            return $this->back($order, 'fail');
        }

        $payment->refresh();
        $gateway = (string) $payment->gateway;

        if (! $this->hub->isCheckoutUrl($gateway, $url) && ! $this->isDevelopmentStub($gateway, $url)) {
            // Never sent anywhere the provider does not serve its checkout from.
            Log::warning('Payment hub: the gateway answered with a checkout address on a host it does not use.', [
                'gateway' => $gateway,
                'payment' => $payment->public_id,
                'host' => parse_url($url, PHP_URL_HOST),
            ]);

            return $this->back($order, 'fail');
        }

        $link->forceFill([
            'gateway' => $gateway,
            'checkout_url' => $url,
            'checkout_url_at' => $now,
        ])->save();

        return $this->private(redirect()->away($url, 303));
    }

    /**
     * The hub's default gateway becomes the payment's on its first attempt —
     * before any provider is called, under the payment's own settlement lock.
     * A payment already handed to a gateway keeps that gateway, its mode and
     * credentials, whatever the default is now; a Partner's own gateway (D36)
     * is never changed.
     *
     * @throws OrderRefused when the hub has no default that can take it
     */
    protected function settleGateway(Payment $payment): void
    {
        if (! $this->hub->enabled() || $payment->isPartnerOwned() || $payment->status !== PaymentStatus::Draft) {
            return;
        }

        $this->lock->run('payment:settle:'.$payment->id, function () use ($payment): void {
            $payment->refresh();

            if ($payment->status !== PaymentStatus::Draft) {
                return;
            }

            $default = $this->hub->defaultGateway($payment->amount->currency)
                ?? throw OrderRefused::paymentMethodUnavailable();

            if ($payment->gateway !== $default) {
                $payment->forceFill([
                    'gateway' => $default,
                    'gateway_mode' => $this->gateways->driver($default)->isSandbox() ? GatewayCredentials::SANDBOX : GatewayCredentials::LIVE,
                ])->save();
            }
        }, ttlSeconds: 30, waitSeconds: 10);
    }

    /**
     * The hosted checkout a link for this payment opened within the reuse
     * window, on the gateway the payment still has — or null.
     */
    protected function reusableCheckout(Payment $payment): ?string
    {
        $window = max(0, (int) config('payment.storefront_hub.session_reuse_seconds', 600));

        if ($payment->status !== PaymentStatus::Initiated || $window === 0) {
            return null;
        }

        $url = PaymentLinkToken::query()
            ->where('payment_id', $payment->id)
            ->where('gateway', $payment->gateway)
            ->whereNotNull('checkout_url')
            ->where('checkout_url_at', '>', CarbonImmutable::now()->subSeconds($window))
            ->orderByDesc('checkout_url_at')
            ->value('checkout_url');

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * A developer's local SSLCommerz stub (`PAYMENT_SSLCOMMERZ_SANDBOX_HOST`),
     * which the adapter itself only uses outside production.
     */
    protected function isDevelopmentStub(string $gateway, string $url): bool
    {
        $stub = config("payment.gateways.{$gateway}.sandbox_host");

        return ! app()->isProduction()
            && is_string($stub) && $stub !== ''
            && parse_url($url, PHP_URL_HOST) === parse_url($stub, PHP_URL_HOST);
    }

    protected function back(?Order $order, string $outcome): RedirectResponse
    {
        return $this->private(redirect()->away($this->landing->for($order, $outcome), 303));
    }

    /**
     * @template T of RedirectResponse|Response
     *
     * @param  T  $response
     * @return T
     */
    protected function private(RedirectResponse|Response $response): RedirectResponse|Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
