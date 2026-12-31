<?php

namespace App\Domain\Billing;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Data\CouponAccess;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\PackagePurchase;
use App\Domain\Billing\Data\WholesaleLine;
use App\Domain\Billing\Data\WholesalePurchase;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\CouponOverLimit;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponCategory;
use App\Domain\Billing\Models\CouponPackage;
use App\Domain\Billing\Models\CouponProduct;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Models\Package;
use App\Domain\Wholesale\WholesaleDiscountAllocation;
use App\Domain\Wholesale\WholesaleProfitProtection;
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
        protected WholesaleProfitProtection $wholesaleProtection,
    ) {}

    /** @var array<string, array<int, string>> */
    private array $ruleCache = [];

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

        $outcome = $this->settle($coupon, $account, $purchase->eligible(), $base, $at, $ceiling, [
            'purchase' => $purchase->kind->value,
            'package' => $purchase->package->slug,
            'price' => $purchase->price->toDecimal(),
            'minimum_price' => $purchase->package->minimum_price?->toDecimal(),
            'most_off' => $ceiling->toDecimal(),
        ]);

        // Moving up is never free (D156): a coupon as big as what is left to
        // pay is not used, just as an offer that big is not.
        return $purchase->kind === CouponPurchase::Upgrade && $outcome->discount?->lessThan($purchase->eligible()) === false
            ? CouponOutcome::refused('billing.coupons.refused.not_on_package', $coupon)
            : $outcome;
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
     * Whether a coupon applies to an ERP wholesale checkout or order, and what
     * it takes off each line and off delivery (§14, D124).
     *
     * After the coupon's own window and module: the packages a partner must be
     * on (read through {@see Entitlements}, so a lapsed subscription stops
     * qualifying on the day it lapses), the products and categories it is for,
     * the least spend and pieces of those products, and then each line's own
     * profit ({@see WholesaleProfitProtection}): the discount comes off only
     * lines that can carry it, each within its room, and is lowered to what
     * they can carry, or refused, as the coupon says. A delivery coupon comes
     * off delivery alone, never more than the delivery charge, and only as far
     * as the order's products can still pay for it. Then the partner rules,
     * limits and budgets every module shares.
     *
     * Reads only: checking a code on every checkout render never spends it.
     */
    public function validateForWholesale(
        ?string $code,
        BusinessAccount $account,
        WholesalePurchase $purchase,
        ?CarbonImmutable $at = null,
    ): CouponOutcome {
        $at ??= CarbonImmutable::now();

        if ($code === null || trim($code) === '') {
            return CouponOutcome::refused('billing.coupons.refused.missing');
        }

        $coupon = config('payment.platform_coupons') ? Coupon::query()->withCode($code)->first() : null;

        if ($coupon === null) {
            return CouponOutcome::refused('billing.coupons.refused.unknown');
        }

        return $this->wholesaleOutcome($coupon, $account, $purchase, $at);
    }

    /**
     * The same checks for a coupon already in hand: one found automatically,
     * or the one an order was placed with when the order is changed.
     */
    public function wholesaleOutcome(Coupon $coupon, BusinessAccount $account, WholesalePurchase $purchase, CarbonImmutable $at, bool $windowChecked = false): CouponOutcome
    {
        if (! $windowChecked && ! $coupon->isOpen($at)) {
            return CouponOutcome::refused(
                $coupon->effective_from->gt($at)
                    ? 'billing.coupons.refused.not_started'
                    : 'billing.coupons.refused.expired',
                $coupon,
            );
        }

        $delivery = $coupon->applies_to === CouponScope::WholesaleDelivery;

        if ($coupon->module !== CouponModule::Wholesale || ! in_array($coupon->applies_to, CouponModule::Wholesale->scopes(), true)) {
            return CouponOutcome::refused('billing.coupons.refused.not_for_wholesale', $coupon);
        }

        if (! $this->packageAllows($coupon, $this->entitlements->activePackage($account)?->package_id)) {
            return CouponOutcome::refused('billing.coupons.refused.other_package', $coupon);
        }

        if ($coupon->currency_code !== $purchase->currency->value) {
            return CouponOutcome::refused('billing.coupons.refused.currency', $coupon);
        }

        if (! $this->wholesaleProtection->isConfigured()) {
            return CouponOutcome::refused('billing.coupons.refused.not_on_order', $coupon);
        }

        // The lines the coupon is for, by its product and category lists.
        $lines = array_values(array_filter($purchase->lines, fn (WholesaleLine $line) => $this->lineAllowed($coupon, $line)));

        if ($lines === []) {
            return CouponOutcome::refused('billing.coupons.refused.not_on_order', $coupon);
        }

        $zero = Money::zero($purchase->currency);
        $spend = array_reduce($lines, fn (Money $sum, WholesaleLine $line) => $sum->plus($line->lineTotal), $zero);
        $pieces = array_sum(array_map(fn (WholesaleLine $line) => $line->quantity, $lines));

        if ($coupon->minimum_quantity !== null && $pieces < $coupon->minimum_quantity) {
            return CouponOutcome::refused('billing.coupons.refused.minimum_quantity', $coupon);
        }

        $rooms = [];
        $weights = [];

        foreach ($lines as $line) {
            $rooms[$line->key] = $this->wholesaleProtection->room($line);
            $weights[$line->key] = $line->lineTotal;
        }

        $capacity = array_reduce($rooms, fn (Money $sum, Money $room) => $sum->plus($room), $zero);

        if ($delivery) {
            if (! $purchase->delivery->isPositive()) {
                return CouponOutcome::refused('billing.coupons.refused.nothing_to_discount', $coupon);
            }

            // Never more than delivery costs, nor more than the products can pay for.
            $ceiling = $capacity->greaterThan($purchase->delivery) ? $purchase->delivery : $capacity;
            $base = $purchase->delivery;
        } else {
            // Only lines with room can carry a discount; a percentage is of those.
            $carrying = array_filter($lines, fn (WholesaleLine $line) => $rooms[$line->key]->isPositive());
            $base = array_reduce($carrying, fn (Money $sum, WholesaleLine $line) => $sum->plus($line->lineTotal), $zero);
            $ceiling = $capacity;
        }

        if (! $base->isPositive() || ! $ceiling->isPositive()) {
            return CouponOutcome::refused('billing.coupons.refused.not_on_order', $coupon);
        }

        $outcome = $this->settle($coupon, $account, $spend, $base, $at, $ceiling, [
            'module' => 'wholesale',
            'scope' => $coupon->applies_to->value,
            'eligible_subtotal' => $spend->toDecimal(),
            'eligible_pieces' => $pieces,
            'most_off' => $ceiling->toDecimal(),
            'rooms' => array_map(fn (Money $room) => $room->toDecimal(), $rooms),
        ], refusal: 'billing.coupons.refused.not_on_order');

        if (! $outcome->isAccepted || $outcome->discount === null) {
            return $outcome;
        }

        if ($delivery) {
            return $outcome->withWholesale([], $outcome->discount);
        }

        $shares = WholesaleDiscountAllocation::share($outcome->discount, $weights, $rooms, $purchase->currency);

        return $outcome->withWholesale($shares, null);
    }

    /**
     * Whether a line's product is one the coupon is for: kept off an excluded
     * product or category, and limited to the chosen ones when it has any.
     * A category rule covers the products of the category and of those under it.
     */
    public function lineAllowed(Coupon $coupon, WholesaleLine $line): bool
    {
        return $this->lineAllowedBy(
            $this->rulesFor($coupon, 'productRules', 'product_id'),
            $this->rulesFor($coupon, 'categoryRules', 'category_id'),
            $line,
        );
    }

    /**
     * The same, against lists given: an order's coupon as it stood when the
     * order was placed.
     *
     * @param  array<int, string>  $products  rule by product id
     * @param  array<int, string>  $categories  rule by category id
     */
    public function lineAllowedBy(array $products, array $categories, WholesaleLine $line): bool
    {
        $productRule = $products[$line->product->id] ?? null;
        $categoryRules = array_map(fn (int $id) => $categories[$id] ?? null, $line->categoryIds());

        if ($productRule === CouponProduct::EXCLUDE || in_array(CouponCategory::EXCLUDE, $categoryRules, true)) {
            return false;
        }

        $limited = in_array(CouponProduct::INCLUDE, $products, true) || in_array(CouponCategory::INCLUDE, $categories, true);

        return ! $limited || $productRule === CouponProduct::INCLUDE || in_array(CouponCategory::INCLUDE, $categoryRules, true);
    }

    /**
     * A coupon's rules, read once per coupon.
     *
     * @return array<int, string>
     */
    protected function rulesFor(Coupon $coupon, string $relation, string $column): array
    {
        $key = $coupon->id.':'.$relation;

        if (! array_key_exists($key, $this->ruleCache)) {
            /** @var array<int, string> $rules */
            $rules = $coupon->{$relation}()->pluck('rule', $column)->all();
            $this->ruleCache[$key] = $rules;
        }

        return $this->ruleCache[$key];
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
        string $refusal = 'billing.coupons.refused.not_on_package',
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
                return CouponOutcome::refused($refusal, $coupon);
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
