<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\ReservationWindows;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\ExchangePayments;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Integrations\Payment\Gateways\GatewayCredentials;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;

/**
 * The online payment for what a customer owes on an exchange (D35, amended
 * 2027-01-16): the dearer replacement's difference, and the delivery when it
 * is theirs.
 *
 * Made the first time a link is sent, through Banij's own gateway, and kept on
 * the case; the replacement order finds it ({@see Order::gatewayPayment()}),
 * so the payment link, the payment page and settlement all work as they do for
 * a storefront order. Not a sale: no invoice, no
 * stock, nothing earned by Banij here. One open payment at a time
 * ({@see ExchangePayments}): an open one for the same amount is used again; one
 * that has run out of time, or is for an amount the case no longer owes, is
 * closed and replaced. Never while one is with the gateway waiting for its
 * answer, never once money has arrived, and never for an exchange that was
 * called off.
 */
class OpenExchangePayment
{
    public function __construct(
        protected WebsiteCheckoutRules $rules,
        protected PaymentGatewayManager $gateways,
        protected DatabaseManager $database,
        protected ReservationWindows $windows,
        protected ExchangePayments $payments,
    ) {}

    /**
     * @return array{0: Order, 1: Payment} the replacement order and its payment
     *
     * @throws ReturnRefused
     */
    public function handle(OrderReturn $case): array
    {
        try {
            return $this->payments->underSettlementLocks($case, fn () => $this->open($case));
        } catch (LockTimeout) {
            // A settlement holds the payment: it is with the gateway right now.
            throw ReturnRefused::exchangePaymentInFlight();
        }
    }

    /**
     * @return array{0: Order, 1: Payment}
     */
    protected function open(OrderReturn $case): array
    {
        return $this->database->transaction(function () use ($case) {
            /** @var OrderReturn $locked */
            $locked = OrderReturn::query()->lockForUpdate()->findOrFail($case->id);
            $due = $locked->exchange_customer_due;

            if ($locked->exchange_payment_method !== ExchangePaymentMethod::Online
                || $locked->exchange_difference_state !== 'collection_pending'
                || $due === null || ! $due->isPositive()
                || $locked->exchange_order_id === null
                || $locked->isCalledOff()) {
                throw ReturnRefused::exchangeNotPayableOnline();
            }

            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail($locked->exchange_order_id);

            // Called off with the case: nobody pays for a replacement that will not come.
            if ($order->status === OrderStatus::Cancelled) {
                throw ReturnRefused::exchangeNotPayableOnline();
            }

            if ($this->payments->inFlight($locked)) {
                throw ReturnRefused::exchangePaymentInFlight();
            }

            if ($this->payments->received($locked)->isPositive()) {
                throw ReturnRefused::exchangeAlreadyPaid();
            }

            // The one open payment, if it is still for what is owed; every other
            // that could be paid is closed, so the customer can only pay that.
            $current = $this->payments->fitting($locked, $due);
            $this->payments->closeOpen($locked, $current);

            if ($current !== null) {
                return [$order, $current];
            }

            try {
                $gateway = $this->rules->gatewayFor(null, $due->currency);
            } catch (WebsiteOrderRefused) {
                throw ReturnRefused::exchangeGatewayUnavailable();
            }

            $attempt = $this->payments->of($locked)->count() + 1;

            $payment = new Payment([
                'business_account_id' => $order->business_account_id,
                'purpose' => PaymentPurpose::ExchangeDifference,
                'status' => PaymentStatus::Draft,
                'amount' => $due,
                // Nothing is earned by Banij here; the money is the exchange's.
                'revenue' => Money::zero($due->currency),
                'currency_code' => $due->currency->value,
                'idempotency_key' => 'exchange-payment:'.$locked->public_id.':'.$attempt,
                'gateway' => $gateway,
                'gateway_mode' => $this->gateways->driver($gateway)->isSandbox() ? GatewayCredentials::SANDBOX : GatewayCredentials::LIVE,
                'gateway_ownership' => GatewayOwnership::Platform,
                // Into Banij's account, for the storefront the exchange belongs to.
                'funds_destination' => 'platform',
                'website_id' => $order->website_id,
                // The same time to pay as a storefront order paid online: Banij's online
                // payment window, closing the same settlement margin before it. A link
                // that closes is replaced by a new one the next time it is sent.
                'expires_at' => $this->windows->expiryFor(ReservationKind::OnlinePayment)->subSeconds(PlaceWebsiteOrder::SETTLEMENT_MARGIN_SECONDS),
            ]);
            $payment->payable()->associate($locked);
            $payment->save();

            $payment->allocations()->create([
                'type' => AllocationType::WebsiteGoods,
                'currency_code' => $due->currency->value,
                'amount' => $due,
                'description' => __('cases.exchange_payment.allocation', ['reference' => $locked->reference]),
                'sort_order' => 0,
            ]);

            return [$order, $payment];
        });
    }
}
