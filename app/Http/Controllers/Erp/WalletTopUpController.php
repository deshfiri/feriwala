<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Domain\Billing\Actions\RecordPaymentLog;
use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLog;
use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Order\Queries\PartnerOwed;
use App\Domain\Order\Queries\WholesaleChangePanel;
use App\Domain\Wallet\Actions\CreditSettledPayment;
use App\Domain\Wallet\Actions\PlanWalletTopUp;
use App\Domain\Wallet\Actions\RecordTopUpPayment;
use App\Domain\Wallet\Models\Wallet;
use App\Http\Controllers\Controller;
use App\Integrations\Payment\Data\PaymentIntent;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Integrations\Payment\GatewayNavigation;
use App\Integrations\Payment\Gateways\GatewayCredentials;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Putting money into your own wallet (§24, §26.3, P2-19).
 *
 * Self-scoped like the rest of the wallet: the account comes from the
 * membership, so there is no identifier in any of these URLs to change (§31.3).
 *
 * The server decides everything that matters. The browser sends one number — how
 * much — and every other figure, including what that money would do and which
 * purpose it belongs to, is worked out here from the wallet's captured
 * obligation and sent back already decided (§36.1). A total calculated in a
 * browser is a total the ledger cannot vouch for.
 *
 * Settlement is not here and must not be: {@see SettlePayment}
 * is the only thing that decides a payment was made, and a top-up goes through
 * it exactly as an activation does.
 */
class WalletTopUpController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected PlanWalletTopUp $planner,
        protected RecordTopUpPayment $payments,
        protected RecordPaymentLog $paymentLogs,
    ) {}

    /**
     * The top-up screen: what is required, and what a payment would do.
     */
    public function create(Request $request, PaymentGatewayManager $gateways, CollectPayerAddress $payerAddress): Response|RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        // No billing address yet: it is given in Settings, which comes back here
        // once it is saved (owner, 2026-12-18: no address form on this page).
        if ($payerAddress->isNeeded($account)) {
            return $this->toBillingAddress('add_money');
        }

        $wallet = $this->walletFor($account);

        return Inertia::render('wallet/top-up', [
            'balances' => $wallet->toBalances(),
            'minimum' => $this->planner->minimumFor($wallet)->jsonSerialize(),

            /*
             * Suggested, not imposed. The shortfall is what the account needs to
             * get back to where it should be; anything above it is theirs to
             * decide.
             */
            'suggested' => $wallet->obligationShortfall()->jsonSerialize(),
            // A wholesale change waiting for this money, and what it still needs (D71).
            'change' => $this->waitingChange($request, $account),
            // What is owed, taken from this money as it arrives (D72).
            'owed' => app(PartnerOwed::class)->forWallet($account, $wallet),

            'gateways' => array_map(fn (string $gateway) => [
                'value' => $gateway,
                'label' => $gateway,
                'fx' => $gateways->conversionNotice($gateway, Currency::base()),
            ], $gateways->availableFor(Currency::base())),

            // One press puts an amount in (owner, 2026-12-18); the field starts empty.
            // Whole Taka, so the buttons read "৳1,000" (the amount itself is exact).
            'presets' => array_map(function (string $amount): array {
                $money = Money::fromDecimal($amount, Currency::base())->jsonSerialize();

                return [...$money, 'formatted' => Str::replaceLast('.00', '', $money['formatted'])];
            }, self::PRESETS),

        ]);
    }

    /**
     * Take the amount, decide what it does, and hand off to the gateway.
     */
    public function store(Request $request, PaymentGatewayManager $gateways, CollectPayerAddress $payerAddress): SymfonyResponse
    {
        $account = $this->businessAccountFor($request);
        $wallet = $this->walletFor($account);

        $validated = $request->validate([
            // Decimal Taka, like every other human-facing money field (§36.1)
            // — never minor units. `DecimalAmountRule` refuses anything that
            // is not an exact whole-or-two-decimal-place amount.
            'amount' => ['required', new DecimalAmountRule],
            'gateway' => ['required', 'string', Rule::in($gateways->availableFor(Currency::base()))],
        ]);

        // Every payment is made with a complete billing address, asked for once and kept.
        $payerAddress->requireFrom($account, $request);

        return $this->begin($account, $wallet, DecimalAmount::parse($validated['amount']), $validated['gateway'], $gateways);
    }

    /**
     * "Pay now" on what is owed (owner, 2026-12-18): the wallet pays first, as
     * far as it can, and what is left goes straight to the online payment as a
     * top-up, which is taken for what is owed the moment it arrives. With no
     * billing address yet, Settings opens to add it and comes back to the
     * wallet. Only where there is more than one way to pay does the Add money
     * page open, to choose.
     */
    public function payOwed(Request $request, RecoverOutstandingCharges $recover, PartnerOwed $owed, PaymentGatewayManager $gateways, CollectPayerAddress $payerAddress): SymfonyResponse
    {
        $account = $this->businessAccountFor($request);
        $user = $request->user();

        abort_unless($user instanceof User && ($user->accountRole()?->hasPermission(AccountPermission::UpdateAccount) ?? false), 403);

        $wallet = $this->walletFor($account);
        $currency = Currency::from($wallet->currency_code);
        $before = $owed->total($account->id, $currency);

        if (! $before->isPositive()) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('payables.flash.nothing_owed')]);

            return back();
        }

        // The wallet first: whatever it can pay is taken now, not at the next sweep.
        $recover->handle($account->id);
        $left = $owed->total($account->id, $currency);

        if (! $left->isPositive()) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('payables.flash.paid', ['amount' => $before->format()])]);

            return back();
        }

        $choices = $gateways->availableFor(Currency::base());

        // More than one way to pay is a choice for the payer: the page to make it.
        if (count($choices) !== 1) {
            return to_route('wallet.top-up.create');
        }

        // Every payment is made with a complete billing address (EPS opens no
        // session without): given once in Settings, which comes back to the wallet.
        if ($payerAddress->isNeeded($account)) {
            return $this->toBillingAddress('wallet');
        }

        return $this->begin($account, $wallet->refresh(), $owed->topUpFor($wallet, $left), $choices[0], $gateways);
    }

    /**
     * Decide what the money does, record the payment and hand off to the gateway.
     */
    protected function begin(BusinessAccount $account, Wallet $wallet, Money $amount, string $gateway, PaymentGatewayManager $gateways): SymfonyResponse
    {
        // The planner already reports against its own `amount` field, which
        // is this form's field too (D26), so no remapping is needed here.
        $plan = $this->planner->handle($wallet, $amount);

        $payment = $this->payments->handle($account, $plan);

        $driver = $gateways->driver($gateway);

        $payment->forceFill([
            'gateway' => $gateway,
            // Stamped now and never recalculated, so switching the gateway to
            // live later cannot reinterpret this top-up as real money (§26.4).
            'gateway_mode' => $driver->isSandbox()
                ? GatewayCredentials::SANDBOX
                : GatewayCredentials::LIVE,
        ])->save();

        try {
            $redirect = $driver->initiate(
                PaymentIntent::forPayment(
                    $payment,
                    // The same three endpoints the checkout uses: the gateway
                    // says which of the three happened rather than us reading it
                    // out of something the browser could have edited (§26.4).
                    successUrl: route('checkout.return'),
                    failUrl: route('checkout.failed'),
                    cancelUrl: route('checkout.cancelled'),
                    ipnUrl: route('webhooks.payment', $gateway),
                ),
            );

            // An address nobody can be sent to is a session that did not open.
            GatewayNavigation::ensureOpenable($redirect->url, $gateway);
        } catch (GatewayUnavailable $exception) {
            $this->paymentLogs->handle(
                gateway: $gateway,
                direction: PaymentLog::OUTBOUND,
                event: 'initiate',
                payment: $payment,
                outcome: 'unavailable',
                context: ['error' => $exception->getMessage()],
            );

            throw ValidationException::withMessages([
                'gateway' => __('wallet.top_up.errors.gateway_unavailable'),
            ]);
        }

        // Another origin: the browser goes there itself (§26.4).
        return GatewayNavigation::to($redirect->url, $gateway);
    }

    /** The amounts one press puts in on Add money (owner, 2026-12-18). */
    public const PRESETS = ['1000.00', '3000.00', '5000.00', '10000.00', '30000.00', '50000.00'];

    /** Settings → Billing address, coming back to `$then` once it is saved. */
    protected function toBillingAddress(string $then): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'info', 'message' => __('common.settings.billing_address.needed')]);

        return to_route('subscription.billing-address.edit', ['then' => $then]);
    }

    /** What the gateway's redirect may claim; display only, never a decision. */
    public const OUTCOMES = ['paid', 'checking', 'reconciling', 'failed', 'cancelled'];

    /**
     * The top-up's result, where the gateway's return lands.
     *
     * The payment decides what is shown. The `outcome` the return controller
     * passes along is only what the redirect claimed, and is used for one
     * thing: telling a payment that is still open because the person backed
     * out ("cancelled") from one still waiting on the gateway ("checking").
     * A redirect cannot make this page say a payment was made.
     *
     * Only the account's own wallet payments: anybody else's, or a payment for
     * something else, is not found (§31.3).
     */
    public function result(Request $request, Payment $payment): Response
    {
        $account = $this->businessAccountFor($request);

        abort_unless($payment->business_account_id === $account->id && $payment->purpose->fundsWallet(), 404);

        $claimed = $request->string('outcome')->toString();

        return Inertia::render('wallet/top-up-result', [
            'payment' => [
                'id' => $payment->public_id,
                'reference' => $payment->reference,
                'amount' => $payment->amount->jsonSerialize(),
                // What reaches the wallet: the amount asked for (D54).
                'credited' => CreditSettledPayment::creditedAmount($payment)->jsonSerialize(),
                'gateway' => $payment->gateway,
                'state' => $this->resultState($payment, in_array($claimed, self::OUTCOMES, true) ? $claimed : null),
                'paid_at' => $payment->completed_at?->toIso8601String(),
            ],
            'balances' => $this->walletFor($account)->toBalances(),
            'change' => $this->waitingChange($request, $account),
            'owed' => app(PartnerOwed::class)->forWallet($account, $this->walletFor($account)),
        ]);
    }

    /**
     * The wholesale change waiting for this money, with how much to add for it:
     * what is owed is taken first, so it is counted in (D71, D72).
     *
     * @return array{reference: string, url: string, shortfall: array<string, mixed>|null, top_up: array<string, mixed>|null, with_owed: bool}|null
     */
    protected function waitingChange(Request $request, BusinessAccount $account): ?array
    {
        $person = $request->user();
        $waiting = $person instanceof User ? app(WholesaleChangePanel::class)->waitingFor($account, $person) : null;

        if ($waiting === null) {
            return null;
        }

        $owed = app(PartnerOwed::class);
        $wallet = $this->walletFor($account);

        return [
            'reference' => $waiting['reference'],
            'url' => $waiting['url'],
            'shortfall' => $waiting['shortfall'],
            'top_up' => $waiting['due'] === null || $waiting['shortfall'] === null ? null : $owed->topUpWith($account, $wallet, $waiting['due'])->jsonSerialize(),
            'with_owed' => $owed->total($account->id, Currency::from($wallet->currency_code))->isPositive(),
        ];
    }

    /**
     * paid · reconciling · checking · cancelled · failed, from the payment.
     */
    protected function resultState(Payment $payment, ?string $claimed): string
    {
        $status = $payment->status;

        return match (true) {
            $status->isSettled() => 'paid',
            $status->needsReconciliation() => 'reconciling',
            in_array($status, PaymentStatus::open(), true) => match ($claimed) {
                'cancelled' => 'cancelled',
                'failed' => 'failed',
                default => 'checking',
            },
            default => 'failed',
        };
    }

    /**
     * The account's wallet.
     */
    protected function walletFor(BusinessAccount $account): Wallet
    {
        /** @var Wallet $wallet */
        $wallet = Wallet::query()
            ->where('business_account_id', $account->id)
            ->firstOrFail();

        return $wallet;
    }
}
