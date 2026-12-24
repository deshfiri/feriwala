<?php

namespace App\Domain\Billing;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Data\CouponAccess;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\PackagePurchase;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\CouponOverLimit;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponPackage;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Models\Package;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Whether a coupon applies to this purchase, and what it is worth (§9).
 *
 * Every refusal names its own cause. "That code is not valid" gives somebody no
 * way to act; "this code ended on 30 June" and "this code is for the Enterprise
 * package" each tell them something different, and one of them is worth
 * changing their mind over.
 *
 * **Reads only.** Nothing here reserves or redeems anything — checking a code to
 * see what it is worth must not spend it (§9), and this same method runs on
 * every checkout render. Reservation happens once, when a payment is recorded.
 *
 * The order of the checks is deliberate: existence, then the coupon's own
 * window, then what it applies to, then the limits. A code that has expired
 * should say so rather than complaining about a package the applicant would
 * have to change plan to fix.
 */
class CouponValidator
{
    public function __construct(
        protected FeeRuleResolver $fees,
        protected Entitlements $entitlements,
        protected CouponEligibility $eligibility,
        protected CouponBudget $budgets,
        protected PackagePriceProtection $protection,
    ) {}

    /**
     * A package coupon on a new partner's first package (D118): the fees it
     * could come off, before any discount or tax.
     *
     * @param  Money  $registrationFee  the fees the discount could come off,
     * @param  Money  $packageFee  before any discount or tax
     */
    public function validate(
        ?string $code,
        BusinessAccount $account,
        Package $package,
        Money $registrationFee,
        Money $packageFee,
        ?CarbonImmutable $at = null,
    ): CouponOutcome {
        return $this->validateForPackage($code, $account, PackagePurchase::activation($package, $registrationFee, $packageFee), $at);
    }

    /**
     * A package coupon on any of the four package purchases (D124): a new
     * package, an upgrade, a renewal, or a renewal after the term ran out.
     *
     * After the coupon's own window come the purchase it works on, the
     * packages it is for, and the package's minimum selling price, which
     * lowers the discount or refuses the code as the coupon says, before the
     * partner rules, limits and budgets every module shares.
     */
    public function validateForPackage(
        ?string $code,
        BusinessAccount $account,
        PackagePurchase $purchase,
        ?CarbonImmutable $at = null,
    ): CouponOutcome {
        $at ??= CarbonImmutable::now();

        if ($code === null || trim($code) === '') {
            return CouponOutcome::refused('billing.coupons.refused.missing');
        }

        // Banij's coupons for the package payment (D118).
        $coupon = config('payment.package_coupons') ? Coupon::query()->withCode($code)->first() : null;

        if ($coupon === null) {
            return CouponOutcome::refused('billing.coupons.refused.unknown');
        }

        if (! $coupon->isOpen($at)) {
            return CouponOutcome::refused(
                $coupon->effective_from->gt($at)
                    ? 'billing.coupons.refused.not_started'
                    : 'billing.coupons.refused.expired',
                $coupon,
            );
        }

        // A wholesale code comes off goods, never off what an account paid to join (D124).
        if ($coupon->module !== CouponModule::Package || $coupon->applies_to === CouponScope::WholesaleOrder) {
            return CouponOutcome::refused('billing.coupons.refused.wholesale_only', $coupon);
        }

        if (! $coupon->worksOn($purchase->kind)) {
            return CouponOutcome::refused('billing.coupons.refused.not_for_purchase', $coupon);
        }

        if (! $this->packageAllows($coupon, $purchase->package->id)) {
            return CouponOutcome::refused('billing.coupons.refused.other_package', $coupon);
        }

        if ($coupon->currency_code !== $purchase->packageFee->currency->value) {
            // A coupon priced in another currency cannot be applied by
            // converting it here: a rate nobody agreed is not a discount.
            return CouponOutcome::refused('billing.coupons.refused.currency', $coupon);
        }

        $base = $this->baseFor($coupon, $purchase->registrationFee, $purchase->packageFee);

        if (! $base->isPositive()) {
            return CouponOutcome::refused('billing.coupons.refused.nothing_to_discount', $coupon);
        }

        // The package's minimum selling price (D124). Never named to the partner.
        $ceiling = $this->protection->room($purchase, $coupon->applies_to);

        if ($ceiling === null || ! $ceiling->isPositive()) {
            return CouponOutcome::refused('billing.coupons.refused.not_on_package', $coupon);
        }

        return $this->settle($coupon, $account, $purchase->eligible(), $base, $at, $ceiling, [
            'purchase' => $purchase->kind->value,
            'package' => $purchase->package->slug,
            'price' => $purchase->price->toDecimal(),
            'minimum_price' => $purchase->package->minimum_price?->toDecimal(),
            'most_off' => $ceiling->toDecimal(),
        ]);
    }

    /**
     * Whether the coupon's package lists let it come off this package: kept
     * off an excluded one, and limited to the chosen ones when it has any.
     */
    public function packageAllows(Coupon $coupon, ?int $packageId): bool
    {
        $rules = $coupon->packageRules()->pluck('rule', 'package_id');

        // A coupon from before the lists (D118) named one package in its own column.
        if ($rules->isEmpty()) {
            return $coupon->package_id === null || $coupon->package_id === $packageId;
        }

        $rule = $packageId === null ? null : ($rules[$packageId] ?? null);

        if ($rule === CouponPackage::EXCLUDE) {
            return false;
        }

        return ! $rules->contains(CouponPackage::INCLUDE) || $rule === CouponPackage::INCLUDE;
    }

    /**
     * Whether a coupon applies to an ERP wholesale checkout, and what it is worth
     * (§14, P4-6).
     *
     * The same engine and the same order of checks as an activation quote, against
     * the one base a wholesale code comes off: the goods subtotal the server has
     * just priced. A code restricted to a package applies only while the account
     * is on that package — read through {@see Entitlements}, so a lapsed
     * subscription stops qualifying on the day it lapses.
     *
     * Reads only, like {@see validate()}: checking a code on every checkout render
     * never spends it.
     */
    public function validateForWholesale(
        ?string $code,
        BusinessAccount $account,
        Money $subtotal,
        ?CarbonImmutable $at = null,
    ): CouponOutcome {
        $at ??= CarbonImmutable::now();

        if ($code === null || trim($code) === '') {
            return CouponOutcome::refused('billing.coupons.refused.missing');
        }

        // Banij's coupons on wholesale orders are still not offered (D44).
        $coupon = config('payment.platform_coupons') ? Coupon::query()->withCode($code)->first() : null;

        if ($coupon === null) {
            return CouponOutcome::refused('billing.coupons.refused.unknown');
        }

        if (! $coupon->isOpen($at)) {
            return CouponOutcome::refused(
                $coupon->effective_from->gt($at)
                    ? 'billing.coupons.refused.not_started'
                    : 'billing.coupons.refused.expired',
                $coupon,
            );
        }

        if ($coupon->module !== CouponModule::Wholesale || $coupon->applies_to !== CouponScope::WholesaleOrder) {
            return CouponOutcome::refused('billing.coupons.refused.not_for_wholesale', $coupon);
        }

        if (! $this->packageAllows($coupon, $this->entitlements->activePackage($account)?->package_id)) {
            return CouponOutcome::refused('billing.coupons.refused.other_package', $coupon);
        }

        if ($coupon->currency_code !== $subtotal->currency->value) {
            return CouponOutcome::refused('billing.coupons.refused.currency', $coupon);
        }

        if (! $subtotal->isPositive()) {
            return CouponOutcome::refused('billing.coupons.refused.nothing_to_discount', $coupon);
        }

        return $this->settle($coupon, $account, $subtotal, $subtotal, $at);
    }

    /**
     * The checks every module shares, after the module's own (D124): the
     * partner rules, the minimum spend and usage limits, and then the budgets,
     * which lower the discount or refuse the code as the coupon says.
     */
    /**
     * @param  Money|null  $ceiling  the most the module's own protection lets it take off
     * @param  array<string, mixed>  $protection  how that most was worked out, for the snapshot
     */
    protected function settle(
        Coupon $coupon,
        BusinessAccount $account,
        Money $spend,
        Money $base,
        CarbonImmutable $at,
        ?Money $ceiling = null,
        array $protection = [],
    ): CouponOutcome {
        $access = $this->eligibility->check($coupon, $account->id, $at);

        if (! $access->isAllowed()) {
            return CouponOutcome::refused((string) $access->refusal, $coupon);
        }

        $limited = $this->limitRefusal($coupon, $account, $spend, $access);

        if ($limited !== null) {
            return $limited;
        }

        $requested = $coupon->discountOn($base);
        $allowed = $requested;

        // More than the module's protection allows: lowered to it, or refused.
        if ($ceiling !== null && $requested->greaterThan($ceiling)) {
            if ($coupon->over_limit === CouponOverLimit::Refuse) {
                return CouponOutcome::refused('billing.coupons.refused.not_on_package', $coupon);
            }

            $allowed = $ceiling;
        }

        $discount = $this->withinBudget($coupon, $account, $allowed, $at);

        if ($discount === null) {
            return CouponOutcome::refused('billing.coupons.refused.budget', $coupon);
        }

        return CouponOutcome::accepted($coupon, $discount, $requested, $access->method, $access->assignment, $protection);
    }

    /**
     * The discount the budgets allow: as asked, lowered to what is left, or
     * null when the coupon refuses rather than lowers, or nothing is left.
     */
    public function withinBudget(Coupon $coupon, BusinessAccount $account, Money $requested, ?CarbonImmutable $at = null): ?Money
    {
        $room = $this->budgets->room($coupon, $account->id, $at);

        if ($room === null || $requested->lessThanOrEqualTo($room)) {
            return $requested;
        }

        if ($coupon->over_limit === CouponOverLimit::Refuse || ! $room->isPositive()) {
            return null;
        }

        return $room;
    }

    /**
     * The minimum spend and the usage limits, shared by every purchase a coupon
     * can come off. Null when none of them stands in the way.
     */
    protected function limitRefusal(Coupon $coupon, BusinessAccount $account, Money $spend, ?CouponAccess $access = null): ?CouponOutcome
    {
        $minimum = $coupon->minimum_spend;

        if ($minimum !== null && $minimum->isPositive() && $spend->lessThan($minimum)) {
            return CouponOutcome::refused('billing.coupons.refused.minimum_spend', $coupon);
        }

        $remaining = $coupon->remainingUses();

        if ($remaining !== null && $remaining < 1) {
            return CouponOutcome::refused('billing.coupons.refused.exhausted', $coupon);
        }

        // A partner given the coupon with a number of uses of their own has
        // that number instead of the coupon's own per-partner limit.
        $ownUses = $access?->assignment?->uses_allowed !== null;

        if (! $ownUses && $coupon->per_account_limit !== null
            && $coupon->usesBy($account->id) >= $coupon->per_account_limit) {
            return CouponOutcome::refused('billing.coupons.refused.already_used', $coupon);
        }

        return null;
    }

    /**
     * The amount this coupon's scope lets it come off.
     *
     * §9 keeps the registration fee and the package fee as separate amounts, so
     * a coupon for one of them is worked out against that one alone — otherwise
     * "20% off the package fee" would quietly discount the registration fee too.
     */
    public function baseFor(Coupon $coupon, Money $registrationFee, Money $packageFee): Money
    {
        $currency = Currency::from($coupon->currency_code);
        $base = Money::zero($currency);

        foreach ($coupon->applies_to->allocationTypes() as $type) {
            $base = $base->plus(match ($type->value) {
                'registration_fee' => $registrationFee,
                'package_fee' => $packageFee,
                default => Money::zero($currency),
            });
        }

        return $base;
    }
}
