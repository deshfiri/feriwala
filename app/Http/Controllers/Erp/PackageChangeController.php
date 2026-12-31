<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\CalculatePackageChangeQuote;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Domain\Billing\Actions\PayPaymentFromWallet;
use App\Domain\Billing\Actions\RecordPaymentFromQuote;
use App\Domain\Billing\Actions\ReserveCoupon;
use App\Domain\Billing\Actions\SettleWalletPart;
use App\Domain\Billing\CouponFinder;
use App\Domain\Billing\Data\ActivationQuote;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\PackagePurchase;
use App\Domain\Billing\Data\QuoteLine;
use App\Domain\Billing\Data\SplitPaymentQuote;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\PackageCouponPicker;
use App\Domain\Package\Actions\OpenPackageChange;
use App\Domain\Package\Data\PackageChangePlan;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Package\PackageCard;
use App\Domain\Package\PackageChangePlanner;
use App\Domain\Package\Queries\AccountHoldings;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Http\Controllers\Concerns\ChargesNoMoreThanShown;
use App\Http\Controllers\Controller;
use App\Integrations\Payment\Data\PaymentIntent;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Integrations\Payment\GatewayNavigation;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Exceptions\InvalidDecimalAmount;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Moving to another package (§8.3).
 *
 * Self-scoped: the account comes from the signed-in person's membership, never
 * from the URL (§31.3). Every figure is worked out server-side by
 * {@see PackageChangePlanner} and recalculated at payment; nothing about an
 * amount or an effective date comes from the browser (§36.1).
 *
 * The list shows what each move would actually do — up or down, what it costs
 * after the credit, when it applies, and what stands in the way — because §8.3
 * makes those the terms of the change and D16 makes the blockers something the
 * account holder is owed rather than a refusal.
 */
class PackageChangeController extends Controller
{
    use ChargesNoMoreThanShown;
    use ResolvesBusinessAccount;

    /** The checkout an upgrade's coupon is kept under (D124). */
    public const COUPON_CHECKOUT = 'upgrade';

    public function __construct(
        protected PackageChangePlanner $planner,
        protected OpenPackageChange $open,
        protected CalculatePackageChangeQuote $quotes,
        protected AccountHoldings $holdings,
        protected PackageCouponPicker $picker,
        protected CouponFinder $finder,
        protected ReserveCoupon $reserveCoupon,
        protected PackageCard $cards,
        protected PayPaymentFromWallet $payFromWallet,
        protected SettleWalletPart $walletParts,
    ) {}

    public function index(Request $request, PaymentGatewayManager $gateways, CollectPayerAddress $payerAddress): Response|RedirectResponse
    {
        $account = $this->businessAccountFor($request);
        $current = $this->currentTerm($account);

        if ($current === null) {
            return to_route('packages.index');
        }

        $counts = $this->holdings->counts($account);

        $options = Package::query()
            ->available()
            ->with(['features', 'charges', 'buildsOn'])
            ->whereKeyNot($current->package_id)
            ->orderBy('fee')
            ->get()
            ->map(fn (Package $package) => [$package, $this->planner->plan($current, $package, $counts)])
            // From a paid package the only way is up (D136).
            ->filter(fn (array $pair) => $pair[1]->isUpgrade() || ! $current->isPaidPackage())
            ->map(function (array $pair) use ($account, $request) {
                [$package, $plan] = $pair;
                // Each package's own coupon outcome: a code can be for one package and not another.
                $coupon = $this->couponOutcome($request, $account, $package, $plan);

                return array_merge($plan->toArray(), [
                    'slug' => $package->slug,
                    // What the package's card says (D136).
                    'card' => $this->cards->present($package),
                    'quote' => $this->quoteFor($plan, $account, $coupon)->toArray(),
                    'coupon' => $coupon?->toArray(),
                ]);
            })
            ->values()
            ->all();

        return Inertia::render('settings/package-change', [
            'current' => [
                'package' => $current->terms()?->name,
                'expires_at' => $current->expires_at?->toIso8601String(),
            ],
            'options' => $options,
            // The code typed for this change, if any (D124).
            'coupon_code' => $request->session()->get($this->picker->codeKey(self::COUPON_CHECKOUT)),
            'given_coupons' => $this->finder->givenTo($account, CouponModule::Package),
            'gateways' => array_map(fn (string $name) => [
                'name' => $name,
                'label' => config("payment.gateways.{$name}.label", $name),
                'fx' => $gateways->conversionNotice($name, Currency::base()),
            ], $gateways->availableFor(Currency::base())),

            // Asked for once, before the first payment, when none is on file.
            'payer_address' => $payerAddress->forCheckout($account, array_values($gateways->availableFor(Currency::base()))),
        ]);
    }

    /**
     * The checkout for moving to `$package` (D136): the same page as buying a
     * package, with the order line by line, the coupon, the total, how to pay
     * and the billing address. Only a move the account may make: from a paid
     * package, only up; a move it does not fit goes back to the list, which
     * says why.
     */
    public function checkout(Request $request, Package $package, PaymentGatewayManager $gateways, CollectPayerAddress $payerAddress): Response|RedirectResponse
    {
        $account = $this->businessAccountFor($request);
        $current = $this->currentTerm($account);

        if ($current === null) {
            return to_route('packages.index');
        }

        $package->loadMissing(['features', 'charges']);
        $plan = $package->isAvailable() && $package->id !== $current->package_id
            ? $this->planner->plan($current, $package, $this->holdings->counts($account))
            : null;

        if ($plan === null || ! $plan->isAllowed() || (! $plan->isUpgrade() && $current->isPaidPackage())) {
            return to_route('subscription.change.index');
        }

        $coupon = $this->couponOutcome($request, $account, $package, $plan);
        $quote = $this->quoteFor($plan, $account, $coupon);
        $available = $gateways->availableFor(Currency::base());

        return Inertia::render('settings/package-checkout', [
            'package' => [
                'slug' => $package->slug,
                'name' => $package->name,
            ],
            'current' => $current->terms()?->name,
            'effective_from' => $plan->effectiveFrom->toIso8601String(),
            'quote' => $quote->toArray(),
            'coupon' => $coupon?->toArray(),
            'coupon_code' => $request->session()->get($this->picker->codeKey(self::COUPON_CHECKOUT)),
            'given_coupons' => $this->finder->givenTo($account, CouponModule::Package),
            'gateways' => array_map(fn (string $name) => [
                'name' => $name,
                'label' => config("payment.gateways.{$name}.label", $name),
                'fx' => $gateways->conversionNotice($name, Currency::base()),
            ], $available),
            'payer_address' => $payerAddress->forCheckout($account, array_values($available)),

            // The wallet (D139): the whole price when it can, else a part of it
            // with the rest online. Never for a wallet deposit, which is money
            // going into the wallet.
            ...$this->walletChoice($account, $quote),
        ]);
    }

    /**
     * @return array{wallet: array<string, mixed>|null, wallet_part: array<string, mixed>|null}
     */
    protected function walletChoice(BusinessAccount $account, ActivationQuote $quote): array
    {
        if (! $quote->isPayable() || $this->carriesDeposit($quote)) {
            return ['wallet' => null, 'wallet_part' => null];
        }

        $offer = WalletPaymentMethod::offer($account, $quote->total());
        $part = WalletPaymentMethod::partOf($account, $quote->total());

        return [
            'wallet' => $offer,
            'wallet_part' => $part === null ? null : [
                'balance' => $offer['balance'],
                'wallet' => $part->jsonSerialize(),
                'online' => $quote->total()->minus($part)->jsonSerialize(),
            ],
        ];
    }

    /**
     * Give back the wallet money set aside for moves this account started and
     * did not pay for.
     */
    protected function releaseEarlierWalletParts(BusinessAccount $account): void
    {
        $changes = UserPackage::query()
            ->where('business_account_id', $account->id)
            ->where('status', UserPackageStatus::PendingPayment)
            ->whereIn('source', [SubscriptionSource::Upgrade, SubscriptionSource::Downgrade])
            ->get();

        foreach ($changes as $change) {
            Payment::query()
                ->where('payable_type', $change->getMorphClass())
                ->where('payable_id', $change->id)
                ->whereNull('wallet_part_of_payment_id')
                ->whereIn('status', [PaymentStatus::Draft, PaymentStatus::Initiated])
                ->get()
                ->each(fn (Payment $payment) => DB::transaction(fn () => $this->walletParts->giveBack($payment)));
        }
    }

    protected function carriesDeposit(ActivationQuote $quote): bool
    {
        return collect($quote->paymentLines())->contains(fn (QuoteLine $line) => $line->type === AllocationType::WalletDeposit);
    }

    /**
     * The part of the price the wallet pays, checked against what it can spend
     * now and what the person was shown (D139, as D138 does for wholesale).
     * Null when the whole price goes to the gateway.
     *
     * @throws ValidationException
     */
    protected function walletPart(BusinessAccount $account, ActivationQuote $quote, string $gateway, ?string $seen): ?Money
    {
        if ($seen === null || $seen === '') {
            return null;
        }

        if (WalletPaymentMethod::is($gateway) || $this->carriesDeposit($quote)) {
            throw ValidationException::withMessages(['gateway' => __('wallet.pay.unavailable')]);
        }

        if (WalletPaymentMethod::canCover($account, $quote->total())) {
            throw ValidationException::withMessages(['wallet_part' => __('package.change.wallet_covers_all')]);
        }

        $part = WalletPaymentMethod::partOf($account, $quote->total())
            ?? throw ValidationException::withMessages(['wallet_part' => __('wallet.pay.insufficient')]);

        // Only compared, never used: the part is always the wallet's own figure.
        try {
            $shown = DecimalAmount::parseOrNull($seen, $quote->total()->currency);
        } catch (InvalidDecimalAmount) {
            $shown = null;
        }

        if ($shown === null || ! $shown->equals($part)) {
            throw ValidationException::withMessages(['wallet_part' => __('package.change.wallet_changed')]);
        }

        return $part;
    }

    /**
     * Open the change and hand off to the gateway.
     */
    public function store(
        Request $request,
        RecordPaymentFromQuote $record,
        PaymentGatewayManager $gateways,
        CollectPayerAddress $payerAddress,
    ): SymfonyResponse {
        $account = $this->businessAccountFor($request);

        $validated = $request->validate([
            'package' => ['required', 'string'],
            // A gateway, or the wallet for the whole price (D139).
            'gateway' => ['required', 'string', Rule::in([...$gateways->availableFor(Currency::base()), WalletPaymentMethod::NAME])],
            // The wallet's part when it pays some and the gateway the rest.
            'wallet_part' => ['nullable', 'string', 'max:32'],
        ]);
        $byWallet = WalletPaymentMethod::is($validated['gateway']);
        $payer = $request->user('web');

        // The wallet is spent by the owner or a manager, never by any member,
        // in whole or in part (as paying a renewal from it is).
        $usesWallet = $byWallet || filled($validated['wallet_part'] ?? null);
        abort_unless($payer instanceof User && (! $usesWallet || ($payer->accountRole()?->hasPermission(AccountPermission::UpdateAccount) ?? false)), 403);

        $current = $this->currentTerm($account);
        $target = Package::query()->where('slug', $validated['package'])->first();

        if ($current === null || $target === null) {
            return to_route('subscription.change.index');
        }

        // Every online payment is made with a complete billing address; the
        // wallet takes none.
        if (! $byWallet) {
            $payerAddress->requireFrom($account, $request);
        }

        // An earlier attempt left unpaid gives its wallet money back first, so
        // what the wallet can spend now is all of it (D139).
        $this->releaseEarlierWalletParts($account);

        // Worked out before anything is opened, so a wallet that cannot pay
        // leaves nothing behind.
        // One moment for the whole payment, so an offer ending while it is
        // being made cannot part the quote from what is recorded (D156).
        $at = CarbonImmutable::now();
        $plan = $this->planner->plan($current, $target, $this->holdings->counts($account), $at);
        $coupon = $this->couponOutcome($request, $account, $target, $plan);
        $quote = $this->quoteFor($plan, $account, $coupon);

        $this->assertTotalAsShown($request, $quote->total(), $coupon);

        if ($byWallet && ($this->carriesDeposit($quote) || ! WalletPaymentMethod::canCover($account, $quote->total()))) {
            throw ValidationException::withMessages(['gateway' => __('wallet.pay.insufficient')]);
        }

        $walletPart = $this->walletPart($account, $quote, $validated['gateway'], $validated['wallet_part'] ?? null);

        try {
            $change = $this->open->handle($account, $current, $target, $this->holdings->counts($account), $at);
        } catch (RuntimeException $exception) {
            // The guard's refusal is a legitimate answer to a request, not an
            // error page: D16 wants the account holder told what is in the way.
            throw ValidationException::withMessages(['package' => $exception->getMessage()]);
        }

        // Recalculated from the stored plan rather than trusting the request.
        $plan = $this->planner->plan($current, $target, $this->holdings->counts($account), $at);
        $coupon = $this->couponOutcome($request, $account, $target, $plan);
        $quote = $this->quoteFor($plan, $account, $coupon);

        // The figure the wallet's part was checked against must still stand.
        if ($walletPart !== null && ! WalletPaymentMethod::partOf($account, $quote->total())?->equals($walletPart)) {
            throw ValidationException::withMessages(['wallet_part' => __('package.change.wallet_changed')]);
        }

        if (! $quote->isPayable()) {
            // Nothing to pay — a downgrade onto a free plan, or an upgrade the
            // credit covers in full. It still has to be settled deliberately,
            // so it waits for the free-change endpoint rather than silently
            // activating here.
            return to_route('subscription.show')
                ->with('info', __('package.change.nothing_to_pay'));
        }

        // Part from the wallet: the gateway is paid the rest (D138, D139).
        $split = $walletPart === null ? null : SplitPaymentQuote::share($quote, $walletPart);

        $payment = $record->handle(
            account: $account,
            quote: $split['online'] ?? $quote,
            purpose: $plan->isUpgrade()
                ? PaymentPurpose::PackageUpgrade
                : PaymentPurpose::PackageDowngrade,
            idempotencyKey: 'package-change:'.$change->public_id,
            payable: $change,
        );

        // The coupon is held now, when somebody commits to paying (§9, D124).
        if ($coupon !== null && $coupon->isAccepted && $coupon->coupon !== null && $coupon->discount !== null) {
            try {
                $this->reserveCoupon->handle($coupon->coupon, $account, $payment, $coupon->discount, $coupon);
            } catch (RuntimeException $exception) {
                $this->picker->forget($request->session(), self::COUPON_CHECKOUT);

                throw ValidationException::withMessages(['coupon' => $exception->getMessage()]);
            }
        }

        $payment->forceFill(['gateway' => $validated['gateway']])->save();

        if ($byWallet) {
            try {
                $this->payFromWallet->handle(
                    $payment,
                    $payer,
                    LedgerTransactionType::PackageFeeDebit,
                    (string) __('package.change.wallet_description', ['package' => $target->name]),
                );
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['gateway' => $exception->getMessage()]);
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => __('package.change.paid_from_wallet', ['package' => $target->name])]);

            return to_route('subscription.show');
        }

        if ($split !== null) {
            // Money set aside is never held without an end: with no deadline
            // configured, a part-wallet payment still runs out in a day, and
            // the sweep gives the wallet its money back.
            if ($payment->expires_at === null) {
                $payment->forceFill(['expires_at' => now()->addDay()])->save();
            }

            try {
                $this->walletParts->open(
                    $payment,
                    $split['wallet'],
                    LedgerTransactionType::PackageFeeDebit,
                    (string) __('package.change.wallet_description', ['package' => $target->name]),
                );
            } catch (WalletOperationRefused) {
                // The balance moved since it was read: pay again with what is there now.
                throw ValidationException::withMessages(['wallet_part' => __('package.change.wallet_changed')]);
            }
        }

        try {
            $redirect = $gateways->driver($validated['gateway'])->initiate(
                PaymentIntent::forPayment(
                    $payment,
                    successUrl: route('checkout.return'),
                    failUrl: route('checkout.return'),
                    cancelUrl: route('checkout.return'),
                    ipnUrl: route('webhooks.payment', $validated['gateway']),
                ),
            );

            // An address nobody can be sent to is a session that did not open.
            GatewayNavigation::ensureOpenable($redirect->url, $validated['gateway']);
        } catch (GatewayUnavailable $e) {
            throw ValidationException::withMessages(['gateway' => $e->getMessage()]);
        }

        if ($payment->canTransitionTo(PaymentStatus::Initiated)) {
            $payment->transitionTo(PaymentStatus::Initiated);
            $payment->forceFill(['initiated_at' => now()])->save();
        }

        // Another origin: the browser goes there itself (§26.4).
        return GatewayNavigation::to($redirect->url, $validated['gateway']);
    }

    /**
     * Keep a coupon code for an upgrade, or clear it (D124). Nothing is spent:
     * it is checked again on every render and at payment.
     */
    public function applyCoupon(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['nullable', 'string', 'max:40']]);

        $this->picker->apply($request->session(), self::COUPON_CHECKOUT, $validated['code'] ?? null);

        return back();
    }

    /**
     * The coupon on moving to this package: an upgrade only, and only off
     * what is still owed after the credit for unused time (D124). A move
     * down takes no coupon.
     */
    protected function couponOutcome(Request $request, BusinessAccount $account, Package $target, PackageChangePlan $plan): ?CouponOutcome
    {
        if (! $plan->isUpgrade() || ! $plan->payable()->isPositive()) {
            return null;
        }

        return $this->picker->outcome(
            $request->session(),
            self::COUPON_CHECKOUT,
            $account,
            PackagePurchase::upgrade($target, $plan->terms->soldAt(), $plan->payable()),
        );
    }

    protected function quoteFor(PackageChangePlan $plan, BusinessAccount $account, ?CouponOutcome $coupon): ActivationQuote
    {
        $accepted = $coupon?->isAccepted === true;

        return $this->quotes->handle(
            $plan,
            $account,
            discount: $accepted ? $coupon->discount : null,
            discountDescription: $accepted ? (string) __('billing.coupons.line', ['code' => (string) $coupon->coupon?->code]) : null,
        );
    }

    /**
     * The term a change would move away from.
     */
    protected function currentTerm(BusinessAccount $account): ?UserPackage
    {
        $pointed = $account->currentPackage()->with('package')->first();

        if ($pointed !== null && in_array($pointed->status, UserPackageStatus::entitling(), true)) {
            return $pointed;
        }

        return $account->packages()
            ->with('package')
            ->whereIn('status', UserPackageStatus::entitling())
            ->latest('id')
            ->first();
    }
}
