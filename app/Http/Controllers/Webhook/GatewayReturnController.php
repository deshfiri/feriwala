<?php

namespace App\Http\Controllers\Webhook;

use App\Domain\Billing\Actions\RecordPaymentLog;
use App\Domain\Billing\Actions\VerifyGatewayReturn;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLog;
use App\Domain\Billing\PartnerGatewayResolver;
use App\Domain\Billing\Queries\ResolveNotifiedPayment;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Domain\Order\WebsiteOrderLanding;
use App\Domain\Website\WebsiteAddresses;
use App\Http\Controllers\Controller;
use App\Integrations\Payment\Data\GatewayCapability;
use App\Integrations\Payment\Data\GatewayResult;
use App\Integrations\Payment\PaymentGatewayManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * A gateway posting the payer's browser back to us (§26.4, §36).
 *
 * SSLCommerz returns the person by a form POST from its own site.
 * That request carries no session cookie (the cookie is `SameSite=Lax`) and no
 * CSRF token, so it cannot reach the signed-in return pages. It lands here
 * instead — **outside the web middleware entirely**: no session is started, no
 * cookie is written (an empty session cookie in this response would sign the
 * person out), and no CSRF check runs. Only these exact POST routes are like
 * this; every page and every action a person takes stays inside the session and
 * behind the token.
 *
 * What it does is deliberately little:
 *
 *   - works out which payment the gateway named, through each driver's own
 *     reading of the request, as the IPN does;
 *   - writes the return to the payment log;
 *   - asks for verification only when {@see VerifyGatewayReturn} allows it —
 *     a valid provider signature, or an identifier we already hold;
 *   - and sends the browser on, with **one identical 303**, to the signed-in
 *     page for the same address, which reads the payment as it now stands.
 *
 * Nothing here settles, closes or cancels a payment, and the reply says nothing
 * about what was found.
 */
class GatewayReturnController extends Controller
{
    public function __construct(
        protected PaymentGatewayManager $gateways,
        protected PartnerGatewayResolver $partnerGateways,
        protected ResolveNotifiedPayment $payments,
        protected VerifyGatewayReturn $verify,
        protected RecordPaymentLog $logs,
        protected WebsiteAddresses $addresses,
    ) {}

    public function checkoutReturn(Request $request): RedirectResponse
    {
        return $this->receive($request, 'return', route('checkout.return'));
    }

    public function checkoutCancelled(Request $request): RedirectResponse
    {
        return $this->receive($request, 'cancel', route('checkout.cancelled'));
    }

    public function checkoutFailed(Request $request): RedirectResponse
    {
        return $this->receive($request, 'fail', route('checkout.failed'));
    }

    public function orderReturn(Request $request, string $order): RedirectResponse
    {
        return $this->receive($request, 'return', route('wholesale.orders.payment.return', $order), $order);
    }

    public function orderCancelled(Request $request, string $order): RedirectResponse
    {
        return $this->receive($request, 'cancel', route('wholesale.orders.payment.cancelled', $order), $order);
    }

    public function orderFailed(Request $request, string $order): RedirectResponse
    {
        return $this->receive($request, 'fail', route('wholesale.orders.payment.failed', $order), $order);
    }

    /** For the payment of a change to a paid wholesale order (D70). */
    public function changeReturn(Request $request, string $order, string $change): RedirectResponse
    {
        return $this->receive($request, 'return', route('wholesale.orders.changes.payment.return', [$order, $change]), change: $change);
    }

    public function changeCancelled(Request $request, string $order, string $change): RedirectResponse
    {
        return $this->receive($request, 'cancel', route('wholesale.orders.changes.payment.cancelled', [$order, $change]), change: $change);
    }

    public function changeFailed(Request $request, string $order, string $change): RedirectResponse
    {
        return $this->receive($request, 'fail', route('wholesale.orders.changes.payment.failed', [$order, $change]), change: $change);
    }

    public function websiteOrderReturn(Request $request, string $order): RedirectResponse
    {
        return $this->receiveForWebsite($request, 'return', $order);
    }

    public function websiteOrderCancelled(Request $request, string $order): RedirectResponse
    {
        return $this->receiveForWebsite($request, 'cancel', $order);
    }

    public function websiteOrderFailed(Request $request, string $order): RedirectResponse
    {
        return $this->receiveForWebsite($request, 'fail', $order);
    }

    /**
     * A website's customer coming back from the gateway (contract §6.1, D12).
     *
     * Banij owns the gateway, so the customer returns here — and is sent on
     * to the storefront they came from, to the address that shop asked for when
     * it submitted the order, or its home page. **Only ever to that shop**: the
     * address was checked when the order was taken and is checked again here,
     * against the domains the website holds *now*, so a domain that has since
     * lapsed or moved — or an address stored before the rule tightened (H8) —
     * sends the customer to the shop's home page instead.
     *
     * Nothing is settled here either; the order's own status is what the
     * storefront reads back afterwards.
     *
     * An exchange's replacement comes back the same way: its customer paid
     * what they owed for the exchange, and goes back to the same shop (D35,
     * amended 2027-01-16).
     */
    protected function receiveForWebsite(Request $request, string $event, string $order): RedirectResponse
    {
        /** @var Order|null $record */
        $record = Order::query()
            ->where('public_id', $order)
            ->whereIn('source', [OrderSource::Website, OrderSource::Exchange])
            ->with('website')
            ->first();

        [$payment, $result] = $this->namedForWebsiteOrder($request, $record);

        $this->logs->handle(
            gateway: $payment !== null && is_string($payment->gateway) && $payment->gateway !== '' ? $payment->gateway : 'unknown',
            direction: PaymentLog::INBOUND,
            event: $event,
            payment: $payment,
            reference: $result?->reference,
            gatewayReference: $result?->gatewayReference,
            outcome: $result?->outcome->value,
            context: [...$request->all(), 'channel' => 'browser_post', 'order' => $record?->reference],
            request: $request,
        );

        $lastLogBefore = $payment === null ? 0 : (int) PaymentLog::query()->where('payment_id', $payment->id)->max('id');

        if ($payment !== null && $result !== null) {
            $this->verify->handle($payment, $request, $result, $event);
        }

        return redirect()->away($this->storefrontLanding($record, $this->verifiedOutcome($payment, $event, $lastLogBefore)), 303);
    }

    /**
     * What the customer is told, by what the gateway confirmed rather than by
     * which of its return addresses the browser came back through: paid or
     * being confirmed is `return`, whatever the address; a verified "not paid"
     * is `fail` (or `cancel`). With no verified answer the address's own word
     * stands, and the storefront reads the order back before it says anything.
     */
    protected function verifiedOutcome(?Payment $payment, string $event, int $lastLogBefore): string
    {
        if ($payment === null) {
            return $event;
        }

        $payment->refresh();

        if ($payment->status->isSettled() || $payment->status === PaymentStatus::Pending) {
            return 'return';
        }

        // The gateway's own answer, asked during this return.
        $answer = PaymentLog::query()
            ->where('payment_id', $payment->id)
            ->where('id', '>', $lastLogBefore)
            ->where('event', 'verify')
            ->orderByDesc('id')
            ->value('outcome');

        if (in_array($answer, ['failed', 'cancelled'], true) || $payment->status === PaymentStatus::Failed || $payment->status === PaymentStatus::Cancelled) {
            return $event === 'cancel' ? 'cancel' : 'fail';
        }

        return $event;
    }

    /**
     * Where the customer is sent on to, with what happened in the query so the
     * storefront can greet them before it reads the order back.
     */
    protected function storefrontLanding(?Order $order, string $event): string
    {
        return app(WebsiteOrderLanding::class)->for($order, $event);
    }

    /**
     * The website order's own payment — or a replacement's exchange payment,
     * which the order finds through its case — and only if the gateway named
     * exactly it.
     *
     * @return array{0: Payment|null, 1: GatewayResult|null}
     */
    protected function namedForWebsiteOrder(Request $request, ?Order $order): array
    {
        $payment = $order?->gatewayPayment();

        if ($payment === null || ! is_string($payment->gateway) || $payment->gateway === '') {
            return [null, null];
        }

        // Read the way the payment's own gateway reads it: a Partner-owned
        // payment with the credentials it was started with (D36).
        $result = $this->readFor($payment, $request);

        if ($result === null || $this->payments->handle($payment->gateway, $result)?->id !== $payment->id) {
            return [null, $result];
        }

        return [$payment, $result];
    }

    protected function receive(Request $request, string $event, string $landing, ?string $order = null, ?string $change = null): RedirectResponse
    {
        [$payment, $result] = match (true) {
            $change !== null => $this->namedForChange($request, $change),
            $order !== null => $this->namedForOrder($request, $order),
            default => $this->namedByAnyGateway($request),
        };

        $gateway = $payment !== null && is_string($payment->gateway) && $payment->gateway !== ''
            ? $payment->gateway
            : 'unknown';

        $this->logs->handle(
            gateway: $gateway,
            direction: PaymentLog::INBOUND,
            event: $event,
            payment: $payment,
            reference: $result?->reference,
            gatewayReference: $result?->gatewayReference,
            outcome: $result?->outcome->value,
            context: [...$request->all(), 'channel' => 'browser_post'],
            request: $request,
        );

        if ($payment !== null && $result !== null) {
            $this->verify->handle($payment, $request, $result, $event);
        }

        return redirect()->to($landing, 303);
    }

    /**
     * The payment a checkout return names, asked of every gateway that can verify.
     *
     * The shared checkout addresses do not say which gateway sent the person, so
     * each driver reads the request its own way; the payment found must belong to
     * that gateway, as a notification's must. An order's payment, and a
     * customer's for an exchange, has return addresses of its own and is
     * never matched here.
     *
     * @return array{0: Payment|null, 1: GatewayResult|null}
     */
    protected function namedByAnyGateway(Request $request): array
    {
        foreach ($this->gateways->implemented() as $name) {
            $driver = $this->gateways->driver($name);

            if (! $driver->supports(GatewayCapability::Verify)) {
                continue;
            }

            $result = $this->read($name, $request);
            $payment = $result === null ? null : $this->payments->handle($name, $result);

            if ($payment !== null && $payment->purpose->isAccountCheckout()) {
                return [$payment, $result];
            }
        }

        return [null, null];
    }

    /**
     * The order's own payment, and only if the gateway named exactly that one.
     *
     * @return array{0: Payment|null, 1: GatewayResult|null}
     */
    protected function namedForOrder(Request $request, string $order): array
    {
        return $this->namedExactly($request, Order::query()
            ->where('public_id', $order)
            ->where('source', OrderSource::ErpWholesale)
            ->first()
            ?->payment);
    }

    /**
     * The payment of one change to a paid wholesale order (D70), the same way.
     *
     * @return array{0: Payment|null, 1: GatewayResult|null}
     */
    protected function namedForChange(Request $request, string $change): array
    {
        return $this->namedExactly($request, WholesaleChangeRequest::query()->where('public_id', $change)->first()?->payment);
    }

    /**
     * @return array{0: Payment|null, 1: GatewayResult|null}
     */
    protected function namedExactly(Request $request, ?Payment $payment): array
    {
        if ($payment === null || ! is_string($payment->gateway) || $payment->gateway === '') {
            return [null, null];
        }

        $result = $this->read($payment->gateway, $request);

        if ($result === null || $this->payments->handle($payment->gateway, $result)?->id !== $payment->id) {
            return [null, $result];
        }

        return [$payment, $result];
    }

    protected function readFor(Payment $payment, Request $request): ?GatewayResult
    {
        try {
            return $this->partnerGateways->driverFor($payment)->handleCallback($request);
        } catch (Throwable) {
            return null;
        }
    }

    protected function read(string $gateway, Request $request): ?GatewayResult
    {
        try {
            return $this->gateways->driver($gateway)->handleCallback($request);
        } catch (Throwable) {
            return null;
        }
    }
}
