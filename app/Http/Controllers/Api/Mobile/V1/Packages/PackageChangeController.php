<?php

namespace App\Http\Controllers\Api\Mobile\V1\Packages;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\CalculatePackageChangeQuote;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Domain\Billing\Actions\RecordPaymentFromQuote;
use App\Domain\Billing\Actions\ReserveCoupon;
use App\Domain\Billing\Actions\StartGatewayPayment;
use App\Domain\Billing\CouponFinder;
use App\Domain\Billing\Data\ActivationQuote;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\PackagePurchase;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\PackageCouponPicker;
use App\Domain\Package\Actions\OpenPackageChange;
use App\Domain\Package\Data\PackageChangePlan;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Package\PackageChangePlanner;
use App\Domain\Package\Queries\AccountHoldings;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Concerns\ChargesNoMoreThanShown;
use App\Http\Requests\Mobile\Packages\ChangePackageRequest;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Money\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Moving to another package (§8.3).
 *
 * Self-scoped: the account comes from the signed-in person's membership, never
 * from the URL (§31.3). Every figure is worked out server-side by
 * {@see PackageChangePlanner} and recalculated at payment; nothing about an
 * amount or an effective date comes from the app (§36.1).
 *
 * The list shows what each move would actually do — up or down, what it costs
 * after the credit, when it applies, and what stands in the way — because §8.3
 * makes those the terms of the change and D16 makes the blockers something the
 * account holder is owed rather than a refusal.
 */
class PackageChangeController extends MobileController
{
    use ChargesNoMoreThanShown;
    use ResolvesBusinessAccount;

    public function __construct(
        protected PackageChangePlanner $planner,
        protected OpenPackageChange $open,
        protected CalculatePackageChangeQuote $quotes,
        protected AccountHoldings $holdings,
        protected PaymentGatewayManager $gateways,
        protected CollectPayerAddress $payerAddress,
        protected PackageCouponPicker $picker,
        protected CouponFinder $finder,
        protected ReserveCoupon $reserveCoupon,
    ) {}

    /**
     * Package change options
     *
     * Every other available package with what moving to it would do: direction, the quote after
     * credit, when it applies and anything blocking it. Pass `coupon` to see each upgrade's
     * quote with that code (each option carries its own `coupon` outcome); with none, the best
     * coupon that applies itself is shown unless `skip_automatic=1` is sent. `409` with
     * `code: no_current_package` when the account has no running term to move away from.
     *
     * @response array{current: array{package: string|null, expires_at: string|null}, options: list<array<string, mixed>>, gateways: list<array{name: string, label: string, fx: mixed}>, payer_address: array{gateways: list<string>, current: array<string, string|null>}|null}
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'coupon' => ['nullable', 'string', 'max:40'],
            'skip_automatic' => ['nullable', 'boolean'],
        ]);

        $account = $this->businessAccountFor($request);
        $code = $request->query('coupon');
        $skipAutomatic = $request->boolean('skip_automatic');
        $current = $this->currentTerm($account);

        if ($current === null) {
            return $this->noCurrentPackage();
        }

        $counts = $this->holdings->counts($account);

        $options = Package::query()
            ->available()
            ->with(['features', 'charges'])
            ->whereKeyNot($current->package_id)
            ->orderBy('fee')
            ->get()
            ->map(fn (Package $package) => [$package, $this->planner->plan($current, $package, $counts)])
            // From a paid package the only way is up (D136).
            ->filter(fn (array $pair) => $pair[1]->isUpgrade() || ! $current->isPaidPackage())
            ->map(function (array $pair) use ($account, $code, $skipAutomatic) {
                [$package, $plan] = $pair;
                $coupon = $this->couponOutcome($code, $skipAutomatic, $account, $package, $plan);

                return array_merge($plan->toArray(), [
                    'slug' => $package->slug,
                    'quote' => $this->quoteFor($plan, $account, $coupon)->toArray(),
                    'coupon' => $coupon?->toArray(),
                ]);
            })
            ->values()
            ->all();

        return new JsonResponse([
            'current' => [
                'package' => $current->terms()?->name,
                'expires_at' => $current->expires_at?->toIso8601String(),
            ],
            'options' => $options,
            'given_coupons' => $this->finder->givenTo($account, CouponModule::Package),
            'gateways' => array_map(fn (string $name) => [
                'name' => $name,
                'label' => (string) config("payment.gateways.{$name}.label", $name),
                'fx' => $this->gateways->conversionNotice($name, Currency::base()),
            ], $this->gateways->availableFor(Currency::base())),

            // Null unless the account has no complete billing address yet: then
            // the fields to send as `address[...]` with the payment.
            'payer_address' => $this->payerAddress->forCheckout($account, $this->gateways->availableFor(Currency::base())),
        ]);
    }

    /**
     * Change package
     *
     * Opens the change to the package `package` (a slug from `GET /subscription/change`) and
     * opens the gateway. Answers with `redirect_url` to open in a browser view; the payment is
     * settled by the gateway's notification. When there is nothing to pay (a credit covers it
     * in full) `redirect_url` is `null` and `message` says so. `409 no_current_package` without
     * a running term; `404` for an unknown package; `422` when the move is blocked (the message
     * says what stands in the way) or the gateway is unavailable, on `coupon` when the total is
     * now higher than the `shown_total` sent (an offer or a coupon ended), and on `address.*`
     * when the account has no complete billing address and the one sent is incomplete.
     *
     * @response array{redirect_url: string|null, payment_id: string|null, message?: string}
     */
    public function store(ChangePackageRequest $request, RecordPaymentFromQuote $record, StartGatewayPayment $start): JsonResponse
    {
        $account = $this->businessAccountFor($request);

        $gateway = (string) $request->validated('gateway');

        $current = $this->currentTerm($account);

        if ($current === null) {
            return $this->noCurrentPackage();
        }

        // Every payment is made with a complete billing address.
        $this->payerAddress->requireFrom($account, $request);

        $target = Package::query()->where('slug', $request->validated('package'))->firstOrFail();

        // One moment for the whole payment, as on the web (D156). Compared
        // before anything is opened, so a refusal leaves nothing behind.
        $at = CarbonImmutable::now();
        $plan = $this->planner->plan($current, $target, $this->holdings->counts($account), $at);
        $coupon = $this->couponOutcome($request->validated('coupon'), $request->boolean('skip_automatic'), $account, $target, $plan);
        $this->assertTotalAsShown($request, $this->quoteFor($plan, $account, $coupon)->total(), $coupon);

        try {
            $change = $this->open->handle($account, $current, $target, $this->holdings->counts($account), $at);
        } catch (RuntimeException $exception) {
            // The guard's refusal is a legitimate answer to a request, not an
            // error page: D16 wants the account holder told what is in the way.
            throw ValidationException::withMessages(['package' => $exception->getMessage()]);
        }

        // Recalculated from the stored plan rather than trusting the request.
        $plan = $this->planner->plan($current, $target, $this->holdings->counts($account), $at);
        $coupon = $this->couponOutcome($request->validated('coupon'), $request->boolean('skip_automatic'), $account, $target, $plan);
        $quote = $this->quoteFor($plan, $account, $coupon);

        if (! $quote->isPayable()) {
            // Nothing to pay: it is settled deliberately, not silently activated here.
            return new JsonResponse([
                'redirect_url' => null,
                'payment_id' => null,
                'message' => __('package.change.nothing_to_pay'),
            ]);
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

        // Held now, when somebody commits to paying (§9, D124).
        if ($coupon !== null && $coupon->isAccepted && $coupon->coupon !== null && $coupon->discount !== null) {
            try {
                $this->reserveCoupon->handle($coupon->coupon, $account, $payment, $coupon->discount, $coupon);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['coupon' => $exception->getMessage()]);
            }
        }

        return new JsonResponse([
            'redirect_url' => $start->handle($payment, $gateway, $request, separateReturns: false),
            'payment_id' => $payment->public_id,
        ]);
    }

    /** An upgrade's coupon, off what is still owed after the credit; a move down takes none (D124). */
    protected function couponOutcome(mixed $code, bool $skipAutomatic, BusinessAccount $account, Package $target, PackageChangePlan $plan): ?CouponOutcome
    {
        if (! $plan->isUpgrade() || ! $plan->payable()->isPositive()) {
            return null;
        }

        return $this->picker->forCode($code, $skipAutomatic, $account, PackagePurchase::upgrade($target, $plan->terms->soldAt(), $plan->payable()));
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

    protected function noCurrentPackage(): JsonResponse
    {
        return new JsonResponse([
            'code' => 'no_current_package',
            'message' => __('package.change.no_current_package'),
        ], 409);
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
