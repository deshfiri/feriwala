<?php

namespace App\Http\Controllers\Api\Mobile\V1\Activation;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\CalculateActivationQuote;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Domain\Billing\Actions\ExpireUnpaidPayments;
use App\Domain\Billing\Actions\PreparePackageCheckout;
use App\Domain\Billing\Actions\RecordPaymentFromQuote;
use App\Domain\Billing\Actions\ReserveCoupon;
use App\Domain\Billing\Actions\StartGatewayPayment;
use App\Domain\Billing\CouponFinder;
use App\Domain\Billing\CouponValidator;
use App\Domain\Billing\Data\ActivationQuote;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\PackagePurchase;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\PaymentDeadline;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Concerns\ChargesNoMoreThanShown;
use App\Http\Requests\Mobile\Activation\CheckoutCouponRequest;
use App\Http\Requests\Mobile\Activation\PayCheckoutRequest;
use App\Http\Resources\Mobile\Activation\CheckoutResource;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Money\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The combined registration and package fee checkout (§9). Open before
 * activation (§5.4).
 *
 * Stateless: the web holds a coupon in the session, the app has none, so the
 * coupon code travels with each request. It is re-validated on the server every
 * time. The breakdown is recalculated on every view and again at payment, and
 * nothing the app sends decides what is charged (§36.1).
 */
class CheckoutController extends MobileController
{
    use ChargesNoMoreThanShown;
    use ResolvesBusinessAccount;

    public function __construct(
        protected CouponValidator $coupons,
        protected CouponFinder $finder,
        protected ReserveCoupon $reserveCoupon,
        protected ExpireUnpaidPayments $expiries,
        protected PaymentDeadline $deadline,
        protected CalculateActivationQuote $quotes,
        protected PaymentGatewayManager $gateways,
        protected CollectPayerAddress $payerAddress,
        protected PreparePackageCheckout $prepare,
    ) {}

    /**
     * Checkout
     *
     * The breakdown for the package the account has chosen: every line, the total, the
     * gateways available and how long the attempt stays open. Pass `coupon` to see the
     * total with that code applied (nothing is spent by looking). With no code, the best
     * coupon that applies itself is shown (`coupon.automatic` is true); send
     * `skip_automatic=1` once the partner removes it. `409` with
     * `code: no_package_selected` when no package has been chosen yet.
     *
     * @response CheckoutResource
     */
    public function show(Request $request): CheckoutResource|JsonResponse
    {
        $request->validate([
            'coupon' => ['nullable', 'string', 'max:40'],
            'skip_automatic' => ['nullable', 'boolean'],
        ]);

        return $this->summary($request, $request->query('coupon'), $request->boolean('skip_automatic'));
    }

    /**
     * Try a coupon
     *
     * Works the checkout out again with the given code and says whether it is accepted, and
     * if not why. Nothing is stored or reserved: send the same code in `POST /checkout` to
     * pay with it. An empty code returns the checkout without one, automatic coupons
     * included.
     *
     * @response CheckoutResource
     */
    public function coupon(CheckoutCouponRequest $request): CheckoutResource|JsonResponse
    {
        return $this->summary($request, $request->validated('code'), true);
    }

    /**
     * Pay
     *
     * Records the payment from a freshly worked-out quote — the same Action the web uses, so a
     * double submit reuses one payment — and opens the gateway. Answers with `redirect_url`: open
     * it in a browser view; the payment is settled by the gateway's notification, so poll
     * `GET /checkout/payment` afterwards. `409 no_package_selected` when nothing is chosen;
     * `422` on `gateway` when the gateway is unavailable, a payment is being reconciled, or there
     * is nothing to pay; `422` on `coupon` when its last slot went, or when the total is now
     * higher than the `shown_total` sent (an offer or a coupon ended): show the checkout again;
     * `422` on `address.*` when the
     * gateway needs a postal address (see the checkout's `payer_address`) and none was given.
     *
     * @response array{redirect_url: string, payment_id: string}
     */
    public function pay(PayCheckoutRequest $request, RecordPaymentFromQuote $record, StartGatewayPayment $start): JsonResponse
    {
        $account = $this->businessAccountFor($request);
        $gateway = (string) $request->validated('gateway');

        $subscription = $this->pendingSubscription($account);
        $package = $subscription?->package;

        if ($subscription === null || $package === null) {
            return $this->noPackage();
        }

        // EPS needs the payer's address, and a new Partner pays before
        // onboarding asks for it (D39), so the checkout asks instead.
        $this->payerAddress->requireFrom($account, $request);

        // One moment for the whole payment, as on the web (D156).
        $at = CarbonImmutable::now();
        $key = 'activation:'.$subscription->public_id;
        $this->prepared(fn () => $this->prepare->closeOutdated($key, $this->quotes->handle($package, account: $account, at: $at)));

        $coupon = $this->couponOutcome($request->validated('coupon'), $account, $package, $request->boolean('skip_automatic'), $at);
        $quote = $this->quoteFor($package, $account, $coupon, $at);

        $this->assertTotalAsShown($request, $quote->total(), $coupon);

        // Close anything overdue before recording (§9).
        $this->expiries->forPayable($subscription);

        if ($this->deadlineFor($subscription)['reconciling']) {
            throw ValidationException::withMessages(['gateway' => __('payment.checkout.reconciling_body')]);
        }

        if (! $quote->isPayable()) {
            throw ValidationException::withMessages(['gateway' => 'There is nothing to pay for this package.']);
        }

        $this->prepared(fn () => $this->prepare->handle($subscription, $package, $quote, $key, $at));

        $payment = $record->handle(
            account: $account,
            quote: $quote,
            purpose: PaymentPurpose::Activation,
            idempotencyKey: $key,
            payable: $subscription,
        );

        // Held now, not when the page was opened: this is the moment somebody commits to paying.
        if ($coupon !== null && $coupon->isAccepted && $coupon->coupon !== null) {
            try {
                $this->reserveCoupon->handle(
                    $coupon->coupon,
                    $account,
                    $payment,
                    $coupon->discount ?? $quote->amountFor(AllocationType::Discount),
                    $coupon,
                );
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['coupon' => $exception->getMessage()]);
            }
        }

        return new JsonResponse([
            'redirect_url' => $start->handle($payment, $gateway, $request),
            'payment_id' => $payment->public_id,
        ]);
    }

    protected function summary(Request $request, mixed $code, bool $skipAutomatic = false): CheckoutResource|JsonResponse
    {
        $account = $this->businessAccountFor($request);

        $subscription = $this->pendingSubscription($account);
        $package = $subscription?->package;

        if ($subscription === null || $package === null) {
            return $this->noPackage();
        }

        $coupon = $this->couponOutcome($code, $account, $package, $skipAutomatic);
        $quote = $this->quoteFor($package, $account, $coupon);

        // Anything past its deadline is closed before the answer, so the app never offers
        // a "Pay" for a checkout that has run out.
        $this->expiries->forPayable($subscription);

        return new CheckoutResource([
            'package' => $package,
            'quote' => $quote,
            'coupon' => $coupon,
            'given_coupons' => $this->finder->givenTo($account, CouponModule::Package),
            'deadline' => $this->deadlineFor($subscription),
            'gateways' => array_map(fn (string $name) => [
                'name' => $name,
                'label' => (string) config("payment.gateways.{$name}.label", $name),
                'fx' => $this->gateways->conversionNotice($name, Currency::base(), $quote->total()),
            ], $this->gateways->availableFor(Currency::base())),
            'payer_address' => $this->payerAddress->forCheckout($account, $this->gateways->availableFor(Currency::base())),
        ]);
    }

    protected function noPackage(): JsonResponse
    {
        return new JsonResponse([
            'code' => 'no_package_selected',
            'message' => 'Choose a package to continue.',
        ], 409);
    }

    /**
     * The coupon, validated against this purchase: the code sent, or with none the best
     * one that applies itself, unless the partner removed it.
     */
    protected function couponOutcome(mixed $code, BusinessAccount $account, Package $package, bool $skipAutomatic = false, ?CarbonImmutable $at = null): ?CouponOutcome
    {
        $base = $this->quotes->handle($package, account: $account, at: $at);
        $purchase = PackagePurchase::activation(
            $package,
            $base->amountFor(AllocationType::RegistrationFee),
            $base->amountFor(AllocationType::PackageFee),
        );

        if (is_string($code) && trim($code) !== '') {
            return $this->coupons->validateForPackage(trim($code), $account, $purchase);
        }

        return $skipAutomatic ? null : $this->finder->bestForPackage($account, $purchase);
    }

    protected function quoteFor(Package $package, BusinessAccount $account, ?CouponOutcome $coupon, ?CarbonImmutable $at = null): ActivationQuote
    {
        return $this->quotes->handle(
            $package,
            discount: $coupon?->isAccepted === true ? $coupon->discount : null,
            discountDescription: $coupon?->isAccepted === true
                ? (string) __('billing.coupons.line', ['code' => (string) $coupon->coupon?->code])
                : null,
            account: $account,
            at: $at,
        );
    }

    /**
     * Where the last attempt at paying for this got to.
     *
     * @return array{hours: int|null, expires_at: string|null, expired: bool, reconciling: bool}
     */
    protected function deadlineFor(UserPackage $subscription): array
    {
        $latest = Payment::query()
            ->where('payable_type', $subscription->getMorphClass())
            ->where('payable_id', $subscription->getKey())
            ->latest('id')
            ->first();

        $isOpen = $latest !== null
            && in_array($latest->status, ExpireUnpaidPayments::EXPIRABLE, true);

        return [
            'hours' => $this->deadline->hours(),
            'expires_at' => $isOpen ? $latest->expires_at?->toIso8601String() : null,
            'expired' => $latest !== null
                && $latest->status === PaymentStatus::Cancelled
                && $latest->expires_at !== null,
            'reconciling' => $latest !== null && $latest->needsReconciliation(),
        ];
    }

    protected function pendingSubscription(BusinessAccount $account): ?UserPackage
    {
        return $account->packages()
            ->where('status', UserPackageStatus::PendingPayment)
            ->with('package.features')
            ->first();
    }
}
