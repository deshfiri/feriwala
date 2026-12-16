<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Actions\RecordPaymentFromQuote;
use App\Domain\Billing\Actions\RecordPaymentLog;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLog;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\WholesaleChangePaymentQuote;
use App\Domain\Order\Enums\WholesaleChangeMethod;
use App\Domain\Order\Enums\WholesaleChangeStatus;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use App\Integrations\Payment\Data\PaymentIntent;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Integrations\Payment\GatewayNavigation;
use App\Integrations\Payment\Gateways\GatewayCredentials;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Models\User;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

/**
 * Keep a change a business asked for while it finds the money (D71): saved to
 * finish once its wallet can cover it, or sent to the payment gateway for all of
 * it, or for what the wallet does not have.
 *
 * Nothing on the order moves here, and no stock is held: the change is worked
 * out again from the beginning when it is finished
 * ({@see FinishWholesaleChange}). The part paid from the wallet is set aside, so
 * it cannot be spent twice while the person is at the gateway, and goes back if
 * they do not pay.
 *
 * One change waits on an order at a time: asking for another replaces it, unless
 * the gateway is already confirming its payment.
 */
class OpenWholesaleChange
{
    /** How long the gateway has to answer before the change is let go. */
    public const PAYMENT_MINUTES = 30;

    /** How long a saved change waits for the wallet. */
    public const SAVED_DAYS = 7;

    public function __construct(
        protected AmendWholesaleOrder $amend,
        protected CloseWholesaleChange $close,
        protected RecordPaymentFromQuote $payments,
        protected RecordPaymentLog $logs,
        protected PaymentGatewayManager $gateways,
        protected WalletService $wallets,
        protected DatabaseManager $database,
        protected DistributedLock $lock,
    ) {}

    /**
     * @return array{change: WholesaleChangeRequest, redirect_url: string|null} where to send the person, when a gateway takes it from here
     *
     * @throws OrderRevisionRefused
     */
    public function handle(User $actor, Order $order, OrderAmendment $request, WholesaleChangeMethod $method, ?string $gateway = null): array
    {
        if (mb_strlen(trim($request->details->reason)) < ReviseOrderDetails::MINIMUM_REASON) {
            throw OrderRevisionRefused::because('reason_required', 'reason');
        }

        if ($method->usesGateway() && ! in_array($gateway, $this->gateways->availableFor($order->total->currency), true)) {
            throw OrderRevisionRefused::because('gateway_unavailable', 'gateway');
        }

        try {
            $change = $this->lock->run(
                key: 'wholesale-change:'.$order->id,
                callback: fn () => $this->open($actor, $order, $request, $method, $gateway),
                ttlSeconds: 30,
                waitSeconds: 10,
            );
        } catch (LockTimeout) {
            throw OrderRevisionRefused::busy();
        }

        return ['change' => $change, 'redirect_url' => $change->payment === null ? null : $this->toGateway($order, $change, $change->payment)];
    }

    /**
     * Back to the gateway for a change that is still waiting for its payment.
     *
     * @throws OrderRevisionRefused
     */
    public function resume(WholesaleChangeRequest $change): string
    {
        $payment = $change->payment;

        if ($change->status !== WholesaleChangeStatus::AwaitingPayment || $payment === null
            || ! in_array($payment->status, [PaymentStatus::Draft, PaymentStatus::Initiated], true)
            || $payment->expires_at?->isFuture() !== true
            // The order has changed since: it can no longer be made, so nobody is sent to pay for it.
            || $change->base_revision !== $change->order->revision_number) {
            throw OrderRevisionRefused::because('change_not_open');
        }

        return $this->toGateway($change->order, $change, $payment);
    }

    protected function open(User $actor, Order $order, OrderAmendment $request, WholesaleChangeMethod $method, ?string $gateway): WholesaleChangeRequest
    {
        // The same request sent twice is one change. The same key with something
        // else asked, or after the first was let go, is a change of its own.
        $key = 'wholesale-change:'.$order->public_id.':'.$method->value.':'.$request->details->idempotencyKey;
        $earlier = WholesaleChangeRequest::query()
            ->where('order_id', $order->id)
            ->where(fn (Builder $query) => $query->where('idempotency_key', $key)->orWhereLike('idempotency_key', addcslashes($key, '%_\\').':%', caseSensitive: true))
            ->orderBy('id')
            ->get();
        $same = $earlier->last();

        if ($same !== null && in_array($same->status->value, WholesaleChangeStatus::open(), true)
            && $same->asksFor($request)
            // One the order has moved past can no longer be made: nobody is sent to pay for it.
            && $same->base_revision === (int) Order::query()->whereKey($order->id)->value('revision_number')
            && $this->payableWith($same, $method, $gateway)) {
            return $same;
        }

        if ($earlier->isNotEmpty()) {
            $key .= ':'.($earlier->count() + 1);
        }

        // Refused here for the same reasons saving it would be.
        $funding = $this->amend->fundingForAccount($actor, $order, $request);

        if ($request->expectedTotal !== null && ! DecimalAmount::parse($request->expectedTotal, $funding->quote->total->currency)->equals($funding->quote->total)) {
            throw OrderRevisionRefused::because('change_repriced', 'lines');
        }

        if (! $funding->due->isPositive()) {
            throw OrderRevisionRefused::because('change_needs_no_payment', 'wallet');
        }

        if ($method === WholesaleChangeMethod::WalletAndOnline && (! $funding->available->isPositive() || $funding->isCovered())) {
            throw OrderRevisionRefused::because('change_split_not_needed', 'wallet');
        }

        $fromWallet = $method === WholesaleChangeMethod::WalletAndOnline ? $funding->available : Money::zero($funding->due->currency);
        $online = $method->usesGateway() ? $funding->due->minus($fromWallet) : Money::zero($funding->due->currency);

        return $this->database->transaction(function () use ($actor, $order, $request, $method, $gateway, $funding, $fromWallet, $online, $key): WholesaleChangeRequest {
            // The order first, as everything that changes it does.
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->revision_number !== $request->details->baseRevision) {
                throw OrderRevisionRefused::changed();
            }

            foreach (WholesaleChangeRequest::query()->open()->where('order_id', $order->id)->lockForUpdate()->get() as $earlier) {
                $this->close->replace($earlier);
            }

            $now = CarbonImmutable::now();
            $deadline = $method->usesGateway() ? $now->addMinutes(self::PAYMENT_MINUTES) : $now->addDays(self::SAVED_DAYS);

            $change = WholesaleChangeRequest::create([
                'order_id' => $order->id,
                'business_account_id' => $order->business_account_id,
                'requested_by' => $actor->id,
                'base_revision' => $request->details->baseRevision,
                'request' => $request->toSnapshot(),
                'reason' => trim($request->details->reason),
                'currency_code' => $order->currency_code,
                'total_before' => $order->total,
                'total_after' => $funding->quote->total,
                'amount_due' => $funding->due,
                'wallet_amount' => $fromWallet,
                'online_amount' => $online,
                'method' => $method,
                'status' => $method->usesGateway() ? WholesaleChangeStatus::AwaitingPayment : WholesaleChangeStatus::Saved,
                'idempotency_key' => $key,
                'expires_at' => $deadline,
            ]);

            if ($fromWallet->isPositive()) {
                $change->forceFill(['wallet_claim_id' => $this->setAside($order, $change, $fromWallet)])->save();
            }

            if ($method->usesGateway()) {
                $payment = $this->payments->handle(
                    account: $order->businessAccount,
                    quote: $fromWallet->isPositive()
                        ? WholesaleChangePaymentQuote::shared($funding->quote, $online, $fromWallet)['online']
                        : WholesaleChangePaymentQuote::between($funding->quote, $online),
                    purpose: PaymentPurpose::WholesaleAdjustment,
                    idempotencyKey: 'wholesale-change-payment:'.$change->public_id,
                    payable: $order,
                );
                $payment->forceFill([
                    'gateway' => $gateway,
                    // Stamped now and never recalculated, as every checkout does (§26.4).
                    'gateway_mode' => $this->gateways->driver((string) $gateway)->isSandbox() ? GatewayCredentials::SANDBOX : GatewayCredentials::LIVE,
                    'expires_at' => $deadline,
                ])->save();
                $change->forceFill(['payment_id' => $payment->id])->save();
            }

            return $change->load('payment');
        });
    }

    /** Whether the payment made for it is the one asked for now, and can still be paid. */
    protected function payableWith(WholesaleChangeRequest $change, WholesaleChangeMethod $method, ?string $gateway): bool
    {
        return ! $method->usesGateway() || ($change->payment !== null
            && $change->payment->gateway === $gateway
            && in_array($change->payment->status, [PaymentStatus::Draft, PaymentStatus::Initiated], true));
    }

    /**
     * @throws OrderRevisionRefused
     */
    protected function setAside(Order $order, WholesaleChangeRequest $change, Money $amount): int
    {
        $wallet = WalletPaymentMethod::walletFor($order->businessAccount);

        try {
            return $wallet === null
                ? throw OrderRevisionRefused::because('change_split_not_needed', 'wallet')
                : $this->wallets->reserve(
                    $wallet,
                    LedgerTransactionType::WholesaleOrderDebit,
                    $amount,
                    new PostingContext(
                        source: 'order',
                        description: __('wallet.pay.change_hold_description', ['order' => $order->reference]),
                        idempotencyKey: 'wholesale-change-claim:'.$change->public_id,
                    ),
                )->id;
        } catch (WalletOperationRefused) {
            throw OrderRevisionRefused::walletShort($change->amount_due, $amount);
        }
    }

    /**
     * @throws OrderRevisionRefused when the gateway cannot be reached; the change stays open to try again
     */
    protected function toGateway(Order $order, WholesaleChangeRequest $change, Payment $payment): string
    {
        $gateway = (string) $payment->gateway;
        $back = fn (string $outcome) => route('wholesale.orders.changes.payment.'.$outcome, [$order->public_id, $change->public_id]);

        try {
            $redirect = $this->gateways->driver($gateway)->initiate(PaymentIntent::forPayment(
                $payment,
                successUrl: $back('return'),
                failUrl: $back('failed'),
                cancelUrl: $back('cancelled'),
                ipnUrl: route('webhooks.payment', $gateway),
            ));
            GatewayNavigation::ensureOpenable($redirect->url, $gateway);
        } catch (GatewayUnavailable|ConnectionException $exception) {
            $this->logs->handle(
                gateway: $gateway,
                direction: PaymentLog::OUTBOUND,
                event: 'initiate',
                payment: $payment,
                amount: $payment->amount,
                outcome: 'unavailable',
                context: ['error' => Str::limit($exception->getMessage(), 250), 'order' => $order->reference],
            );

            throw OrderRevisionRefused::because('gateway_unavailable', 'gateway');
        }

        if ($payment->canTransitionTo(PaymentStatus::Initiated)) {
            $payment->transitionTo(PaymentStatus::Initiated);
            $payment->forceFill(['initiated_at' => CarbonImmutable::now()])->save();
        }

        return $redirect->url;
    }
}
