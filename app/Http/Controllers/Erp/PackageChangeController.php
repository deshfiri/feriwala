<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\CalculatePackageChangeQuote;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Domain\Billing\Actions\RecordPaymentFromQuote;
use App\Domain\Billing\Actions\ReserveCoupon;
use App\Domain\Billing\CouponFinder;
use App\Domain\Billing\Data\ActivationQuote;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\PackagePurchase;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\PackageCouponPicker;
use App\Domain\Package\Actions\OpenPackageChange;
use App\Domain\Package\Data\PackageChangePlan;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Package\PackageCard;
use App\Domain\Package\PackageChangePlanner;
use App\Domain\Package\Queries\AccountHoldings;
use App\Http\Controllers\Controller;
use App\Integrations\Payment\Data\PaymentIntent;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Integrations\Payment\GatewayNavigation;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Money\Currency;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $available = $gateways->availableFor(Currency::base());

        return Inertia::render('settings/package-checkout', [
            'package' => [
                'slug' => $package->slug,
                'name' => $package->name,
            ],
            'current' => $current->terms()?->name,
            'effective_from' => $plan->effectiveFrom->toIso8601String(),
            'quote' => $this->quoteFor($plan, $account, $coupon)->toArray(),
            'coupon' => $coupon?->toArray(),
            'coupon_code' => $request->session()->get($this->picker->codeKey(self::COUPON_CHECKOUT)),
            'given_coupons' => $this->finder->givenTo($account, CouponModule::Package),
            'gateways' => array_map(fn (string $name) => [
                'name' => $name,
                'label' => config("payment.gateways.{$name}.label", $name),
                'fx' => $gateways->conversionNotice($name, Currency::base()),
            ], $available),
            'payer_address' => $payerAddress->forCheckout($account, array_values($available)),
        ]);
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
            'gateway' => ['required', 'string', Rule::in($gateways->availableFor(Currency::base()))],
        ]);

        $current = $this->currentTerm($account);
        $target = Package::query()->where('slug', $validated['package'])->first();

        if ($current === null || $target === null) {
            return to_route('subscription.change.index');
        }

        // Every payment is made with a complete billing address.
        $payerAddress->requireFrom($account, $request);

        try {
            $change = $this->open->handle($account, $current, $target, $this->holdings->counts($account));
        } catch (RuntimeException $exception) {
            // The guard's refusal is a legitimate answer to a request, not an
            // error page: D16 wants the account holder told what is in the way.
            throw ValidationException::withMessages(['package' => $exception->getMessage()]);
        }

        // Recalculated from the stored plan rather than trusting the request.
        $plan = $this->planner->plan($current, $target, $this->holdings->counts($account));
        $coupon = $this->couponOutcome($request, $account, $target, $plan);
        $quote = $this->quoteFor($plan, $account, $coupon);

        if (! $quote->isPayable()) {
            // Nothing to pay — a downgrade onto a free plan, or an upgrade the
            // credit covers in full. It still has to be settled deliberately,
            // so it waits for the free-change endpoint rather than silently
            // activating here.
            return to_route('subscription.show')
                ->with('info', __('package.change.nothing_to_pay'));
        }

        $payment = $record->handle(
            account: $account,
            quote: $quote,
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
            PackagePurchase::upgrade($target, $plan->grossFee, $plan->payable()),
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
