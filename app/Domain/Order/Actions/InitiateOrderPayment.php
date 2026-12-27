<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Actions\RecordPaymentLog;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLog;
use App\Domain\Billing\PartnerGatewayResolver;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderPlatformReceivable;
use App\Domain\Order\Models\OrderReturn;
use App\Integrations\Payment\Data\PaymentIntent;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Integrations\Payment\GatewayNavigation;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use LogicException;

/**
 * Open a gateway session for an order's payment — ERP wholesale or website
 * (§14, §17, §26.4, P4-9, P5-23, D12).
 *
 * For the order's own payment and nothing else: the amount, reference and
 * gateway were fixed when the order was placed. Allowed while the order waits for
 * payment, the payment has not been handed to the gateway for confirmation, and
 * its window is still open — so "continue to payment" after a closed tab starts
 * a fresh session for the same payment rather than a second payment.
 *
 * The gateway sends the person back to return addresses that name the order, and
 * notifies the same IPN endpoint every checkout uses. A website order's customer
 * comes back to Banij first — Banij is merchant of record and owns the
 * gateway (D12) — and is sent on to their storefront from there.
 */
class InitiateOrderPayment
{
    public function __construct(
        protected PaymentGatewayManager $gateways,
        protected PartnerGatewayResolver $partnerGateways,
        protected RecordPaymentLog $logs,
        protected DistributedLock $lock,
        protected AssertPlatformFeeStands $platformFee,
    ) {}

    /**
     * @return string the gateway address to send the person to
     *
     * @throws OrderRefused
     * @throws GatewayUnavailable
     * @throws LockTimeout when a settlement is holding the payment
     */
    public function handle(Order $order, ?Request $request = null): string
    {
        $paymentId = $order->gatewayPayment()->id ?? throw new LogicException('An order paid through a gateway has a payment.');

        $this->platformFee->handle($order);

        // The settlement lock: a session is never opened for a payment that is
        // being confirmed or cancelled at the same moment.
        return $this->lock->run(
            key: 'payment:settle:'.$paymentId,
            callback: fn () => $this->initiate($order->refresh(), $request),
            ttlSeconds: 30,
            waitSeconds: 10,
        );
    }

    protected function initiate(Order $order, ?Request $request): string
    {
        /** @var Payment $payment */
        $payment = $order->gatewayPayment() ?? throw new LogicException('An order paid through a gateway has a payment.');

        if (! $order->awaitsPayment()) {
            throw OrderRefused::notAwaitingPayment();
        }

        if ($payment->status === PaymentStatus::Pending) {
            throw OrderRefused::paymentInFlight();
        }

        if (! in_array($payment->status, [PaymentStatus::Draft, PaymentStatus::Initiated], true)) {
            throw OrderRefused::notAwaitingPayment();
        }

        if ($payment->expires_at === null || ! $payment->expires_at->isFuture()) {
            throw OrderRefused::paymentWindowClosed($order);
        }

        // An exchange's customer pays what the case says they owe now, never an
        // amount it owed before who pays the delivery was changed (D35, amended
        // 2027-01-16). Such a payment is closed when it changes; this is the guard.
        if ($order->source === OrderSource::Exchange) {
            $due = OrderReturn::query()->find($order->exchange_return_id)?->exchange_customer_due;

            if ($due === null || ! $payment->amount->equals($due)) {
                throw OrderRefused::notAwaitingPayment();
            }
        }

        $gateway = (string) $payment->gateway;
        $partnerOwned = $payment->isPartnerOwned();

        if ($partnerOwned) {
            /*
             * Banij's receivable was frozen when the order was placed, or this
             * payment would never have been Partner-owned. If it is somehow not
             * there, the gateway is not contacted at all — and the payment is not
             * moved to Banij's gateway either: it stays what it was made.
             */
            if (! OrderPlatformReceivable::query()->where('order_id', $order->id)->exists()) {
                throw OrderRefused::partnerGatewayNotReady();
            }
        } elseif (! in_array($gateway, $this->gateways->switchedOnFor($payment->amount->currency), true)) {
            // An order placed before a default was chosen keeps its gateway.
            // A Partner payment keeps the version it was made with; whether
            // Banij's own gateway is on says nothing about it.
            throw OrderRefused::paymentMethodUnavailable();
        }

        try {
            $driver = $this->partnerGateways->driverFor($payment);

            $redirect = $this->partnerGateways->call($payment, fn () => $driver->initiate(
                PaymentIntent::forPayment(
                    $payment,
                    successUrl: route($this->returnRoute($order, 'return'), $order->public_id),
                    failUrl: route($this->returnRoute($order, 'failed'), $order->public_id),
                    cancelUrl: route($this->returnRoute($order, 'cancelled'), $order->public_id),
                    // A Partner's provider notifies an address that names the payment,
                    // because only the payment says whose credentials can verify it.
                    ipnUrl: $partnerOwned
                        ? route('webhooks.partner-payment', [$gateway, $payment->public_id])
                        : route('webhooks.payment', $gateway),
                ),
            ));
        } catch (GatewayUnavailable|ConnectionException $exception) {
            /*
             * Refused or unreachable, it is the same answer to the buyer: the
             * order is placed and can be paid again while its window is open.
             * An unreachable gateway is not allowed to become a server error
             * on a page that has already taken the order.
             */
            $this->logs->handle(
                gateway: $gateway,
                direction: PaymentLog::OUTBOUND,
                event: 'initiate',
                payment: $payment,
                amount: $payment->amount,
                outcome: 'unavailable',
                // What a transport error says can include the address it called,
                // and some providers take credentials in it: for a Partner's
                // gateway only our own wording is kept.
                context: [
                    'error' => $partnerOwned && ! $exception instanceof GatewayUnavailable
                        ? 'the gateway could not be reached'
                        : $exception->getMessage(),
                    'order' => $order->reference,
                ],
                request: $request,
            );

            throw $exception instanceof GatewayUnavailable
                ? $exception
                : GatewayUnavailable::forGateway($gateway, 'the gateway could not be reached');
        }

        $this->logs->handle(
            gateway: $gateway,
            direction: PaymentLog::OUTBOUND,
            event: 'initiate',
            payment: $payment,
            gatewayReference: $redirect->gatewayReference,
            amount: $payment->amount,
            outcome: 'session_created',
            context: ['order' => $order->reference],
            request: $request,
        );

        // An address nobody can be sent to is a gateway that did not open a
        // session, whatever it answered (§26.4).
        if (! GatewayNavigation::isOpenable($redirect->url)) {
            throw GatewayUnavailable::forGateway($gateway, 'it answered with an address that cannot be opened');
        }

        if ($payment->canTransitionTo(PaymentStatus::Initiated)) {
            $payment->transitionTo(PaymentStatus::Initiated);
            $payment->forceFill(['initiated_at' => CarbonImmutable::now()])->save();
        }

        return $redirect->url;
    }

    /**
     * Where the gateway sends the payer back: a wholesale buyer to their signed-in
     * order page, a website's customer — for their order, or for what they owe on
     * an exchange (D35, amended 2027-01-16) — to the address that forwards them
     * to their storefront. A shop's customer never sees a page of Banij's.
     */
    protected function returnRoute(Order $order, string $outcome): string
    {
        return $order->isPaidByItsCustomer()
            ? 'website-orders.payment.'.$outcome
            : 'wholesale.orders.payment.'.$outcome;
    }
}
