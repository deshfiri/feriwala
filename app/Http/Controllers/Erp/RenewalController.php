<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\CalculateRenewalQuote;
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
use App\Domain\Package\Actions\OpenRenewal;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Package\Queries\AccountSubscription;
use App\Domain\Package\SubscriptionPolicy;
use App\Http\Controllers\Concerns\ChargesNoMoreThanShown;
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
 * Renewing the term an account is on (§8.2, §8.4).
 *
 * Self-scoped: the account comes from the signed-in person's membership, never
 * from the URL (§31.3). Named under `subscription.` so it stays reachable
 * through the §5.4 gate — §8.4 keeps "limited access to Payment and renewal
 * modules" open after a term expires, and a renewal page that closes at expiry
 * closes exactly when it is needed.
 *
 * The quote is recalculated server-side on every view and again at payment.
 * Nothing about the amount comes from the browser (§36.1).
 */
class RenewalController extends Controller
{
    use ChargesNoMoreThanShown;
    use ResolvesBusinessAccount;

    /** The checkout a renewal's coupon is kept under (D124). */
    public const COUPON_CHECKOUT = 'renewal';

    public function __construct(
        protected SubscriptionPolicy $policy,
        protected OpenRenewal $open,
        protected CalculateRenewalQuote $quotes,
        protected PackageCouponPicker $picker,
        protected CouponFinder $finder,
        protected ReserveCoupon $reserveCoupon,
    ) {}

    public function show(
        Request $request,
        AccountSubscription $subscriptions,
        PaymentGatewayManager $gateways,
        CollectPayerAddress $payerAddress,
    ): Response|RedirectResponse {
        $account = $this->businessAccountFor($request);
        $current = $this->currentTerm($account);

        $blocker = $this->policy->renewalBlocker($current);

        if ($blocker !== null || $current === null) {
            return to_route('subscription.show')->with('info', $blocker);
        }

        // Opening the renewal here rather than at payment is what makes the
        // quote and the record agree: the terms shown are the ones captured.
        $renewal = $this->open->handle($account, $current);
        $terms = $renewal->terms();

        if ($terms === null) {
            return to_route('subscription.show')
                ->with('info', __('package.renewal.terms_unavailable'));
        }

        $coupon = $this->couponOutcome($request, $account, $renewal, $current);
        $quote = $this->quoteFor($terms, $account, $coupon);

        return Inertia::render('settings/renewal', [
            'current' => $subscriptions->current($account),
            'renewal' => [
                'id' => $renewal->public_id,
                'package' => $terms->name,
                'validity_days' => $terms->validityDays,
                'grace_period_days' => $terms->gracePeriodDays,
                'renewal_frequency' => $terms->renewalFrequency,

                // When the renewed term starts: where the current one ends, so
                // renewing early costs nothing in days.
                'starts_at' => ($current->expires_at?->isFuture() ? $current->expires_at : now())
                    ->toIso8601String(),
            ],
            'quote' => $quote->toArray(),
            'coupon' => $coupon?->toArray(),
            'given_coupons' => $this->finder->givenTo($account, CouponModule::Package),
            'gateways' => array_map(fn (string $name) => [
                'name' => $name,
                'label' => config("payment.gateways.{$name}.label", $name),
                'fx' => $gateways->conversionNotice($name, Currency::base(), $quote->total()),
            ], $gateways->availableFor(Currency::base())),

            // Asked for once, before the first payment, when none is on file.
            'payer_address' => $payerAddress->forCheckout($account, array_values($gateways->availableFor(Currency::base()))),
        ]);
    }

    /**
     * Record the renewal payment and hand off to the gateway.
     */
    public function pay(
        Request $request,
        RecordPaymentFromQuote $record,
        PaymentGatewayManager $gateways,
        CollectPayerAddress $payerAddress,
    ): SymfonyResponse {
        $account = $this->businessAccountFor($request);

        $validated = $request->validate([
            'gateway' => ['required', 'string', Rule::in($gateways->availableFor(Currency::base()))],
        ]);

        $renewal = $this->open->pendingRenewalFor($account);
        $terms = $renewal?->terms();

        if ($renewal === null || $terms === null) {
            return to_route('subscription.renew.show');
        }

        // Every payment is made with a complete billing address.
        $payerAddress->requireFrom($account, $request);

        // Recalculated here rather than trusting anything submitted, the
        // coupon included (D124).
        $coupon = $this->couponOutcome($request, $account, $renewal, $this->currentTerm($account));
        $quote = $this->quoteFor($terms, $account, $coupon);

        $this->assertTotalAsShown($request, $quote->total(), $coupon);

        if (! $quote->isPayable()) {
            throw ValidationException::withMessages([
                'gateway' => __('package.renewal.nothing_to_pay'),
            ]);
        }

        $payment = $record->handle(
            account: $account,
            quote: $quote,
            purpose: PaymentPurpose::PackageRenewal,
            // Keyed on the renewal record, so a double-submit reuses the same
            // payment rather than opening a second one against one term (§26.4).
            idempotencyKey: 'renewal:'.$renewal->public_id,
            payable: $renewal,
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
            // The payment stays a draft, so the quote is not lost and another
            // gateway can be tried.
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
     * The term this account is actually on.
     *
     * The pointer where its status agrees, and the newest entitling term
     * otherwise — cancelling or expiring does not clear the pointer, and
     * renewing a closed term would carry on from something that had ended.
     */
    /**
     * Keep a coupon code for this renewal, or clear it (D124). Nothing is
     * spent: it is checked again on every render and at payment.
     */
    public function applyCoupon(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['nullable', 'string', 'max:40']]);

        $this->picker->apply($request->session(), self::COUPON_CHECKOUT, $validated['code'] ?? null);

        return back();
    }

    /**
     * The coupon on this renewal: typed, or the best automatic one. A renewal
     * after the term ran out is the partner coming back (D124).
     */
    protected function couponOutcome(Request $request, BusinessAccount $account, UserPackage $renewal, ?UserPackage $current): ?CouponOutcome
    {
        $terms = $renewal->terms();
        $package = $renewal->package;

        if ($terms === null || $package === null) {
            return null;
        }

        return $this->picker->outcome($request->session(), self::COUPON_CHECKOUT, $account, PackagePurchase::renewal(
            $package,
            $terms->renewalFee ?? $terms->fee,
            afterExpiry: $current?->status === UserPackageStatus::Expired,
        ));
    }

    protected function quoteFor(SubscriptionTerms $terms, BusinessAccount $account, ?CouponOutcome $coupon): ActivationQuote
    {
        $accepted = $coupon?->isAccepted === true;

        return $this->quotes->handle(
            $terms,
            account: $account,
            discount: $accepted ? $coupon->discount : null,
            discountDescription: $accepted ? (string) __('billing.coupons.line', ['code' => (string) $coupon->coupon?->code]) : null,
        );
    }

    protected function currentTerm(BusinessAccount $account): ?UserPackage
    {
        $pointed = $account->currentPackage()->with('package')->first();

        if ($pointed !== null && $this->policy->isRenewable($pointed)) {
            return $pointed;
        }

        return $account->packages()
            ->with('package')
            ->whereIn('status', [
                UserPackageStatus::Active,
                UserPackageStatus::RenewalDue,
                UserPackageStatus::GracePeriod,
                UserPackageStatus::Expired,
            ])
            ->latest('id')
            ->first();
    }
}
