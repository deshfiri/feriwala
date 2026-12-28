<?php

namespace App\Domain\Tax;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Tax\Data\TaxCharge;
use App\Domain\Tax\Enums\TaxMode;
use App\Domain\Tax\Enums\TaxScope;
use App\Domain\Tax\Models\TaxExemption;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\Models\TaxRule;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use RoundingMode;

/**
 * The single place tax is worked out (D19, §9, §36.1).
 *
 * Everything that charges money asks this — checkout, orders, renewals,
 * invoices — because a second implementation is how an invoice and a ledger
 * entry come to disagree about the same sale by one poisha.
 *
 * Three questions, in order:
 *
 *   1. **Is the account exempt?** If so, nothing else matters. An exemption is a
 *      dated grant with a reason, not a flag.
 *   2. **Which rule applies?** The most specific match wins: product, then
 *      category, then fee, then everything. Priority breaks ties within a level
 *      only, never across them.
 *   3. **What is the rate on this date?** Rules name a rate by code; the code
 *      resolves to whichever version was in force at the time of the charge —
 *      not the version in force today.
 *
 * With no matching rule the answer is **no tax**, deliberately. D19 forbids
 * hardcoding a statutory rate on assumption, so an unconfigured system must
 * undercharge visibly rather than invent 15% and put a number nobody agreed
 * onto real invoices.
 *
 * *Visibly* is the operative word. A rule naming a code whose rate has been
 * withdrawn also charges nothing — and that is a misconfiguration, not a
 * decision, so it is logged rather than passed over in silence.
 */
class TaxEngine
{
    /**
     * Working precision for the inclusive-extraction quotient, well past the
     * currency's own scale, so rounding to it discards only digits that were
     * genuinely insignificant.
     */
    private const GUARD_SCALE = 20;

    public function __construct(
        protected TaxRuleResolver $rules,
    ) {}

    /**
     * Tax on one amount.
     *
     * `$at` is the moment the charge is *made*, not the moment this runs. A
     * refund or a reissued invoice must reproduce the original arithmetic, and
     * that means resolving against the rate that was in force then.
     */
    public function charge(
        Money $amount,
        ?AllocationType $feeType = null,
        ?BusinessAccount $account = null,
        ?CarbonImmutable $at = null,
        TaxScope $scope = TaxScope::Fee,
        ?string $scopeValue = null,
    ): TaxCharge {
        $at ??= CarbonImmutable::now();

        if ($amount->isZero()) {
            return TaxCharge::none($amount);
        }

        if ($feeType !== null && ! $feeType->isTaxable()) {
            return TaxCharge::none($amount);
        }

        if ($account !== null && $this->isExempt($account, $at)) {
            return TaxCharge::none($amount);
        }

        $scopeValue ??= $feeType?->value;

        return $this->chargeUnder($this->rules->resolve($scope, $scopeValue, $at), $amount, $at);
    }

    /**
     * Tax on goods sold (§14, P4-7).
     *
     * Resolved against the product first, then its categories nearest first, then
     * the catch-all — the most specific match winning, as for every other charge.
     * A product rule names the product's SKU and a category rule the category's
     * slug, both matched without regard to case.
     *
     * @param  array<int, string>  $categorySlugs  nearest first
     */
    public function chargeGoods(
        Money $amount,
        string $productSku,
        array $categorySlugs = [],
        ?BusinessAccount $account = null,
        ?CarbonImmutable $at = null,
    ): TaxCharge {
        $at ??= CarbonImmutable::now();

        if ($amount->isZero()) {
            return TaxCharge::none($amount);
        }

        if ($account !== null && $this->isExempt($account, $at)) {
            return TaxCharge::none($amount);
        }

        $targets = [[TaxScope::Product, $productSku]];

        foreach ($categorySlugs as $slug) {
            $targets[] = [TaxScope::Category, $slug];
        }

        return $this->chargeUnder($this->rules->resolveFirst($targets, $at), $amount, $at);
    }

    /**
     * The charge a resolved rule makes on an amount: its rate on the date, applied
     * in its mode — or nothing, when no rule matched or its code has no rate.
     */
    protected function chargeUnder(?TaxRule $rule, Money $amount, CarbonImmutable $at): TaxCharge
    {
        if ($rule === null) {
            return TaxCharge::none($amount);
        }

        $rate = $this->rules->rateFor($rule->tax_code, $at);

        if ($rate === null) {
            /*
             * The rule matched, but the code it names has no rate in force —
             * withdrawn, not yet started, or never configured. Nothing is
             * charged, because D19 forbids inventing a statutory rate. But this
             * is a misconfiguration rather than a decision, and a rule that
             * quietly taxes nothing looks on the settings screen exactly like a
             * rule that works, so it is said out loud.
             */
            Log::warning('Tax rule matched a code with no rate in force.', [
                'tax_rule' => $rule->public_id,
                'tax_code' => $rule->tax_code,
                'at' => $at->toIso8601String(),
            ]);

            return TaxCharge::none($amount);
        }

        if ($rate->isZeroRated()) {
            return TaxCharge::none($amount);
        }

        return $this->apply($amount, $rate, $rule->mode);
    }

    /**
     * Apply a known rate to a known amount.
     *
     * Split out so a caller holding a rate already — a stored invoice being
     * recalculated, a test asserting the arithmetic — does not have to go back
     * through resolution to get the sums.
     */
    public function apply(Money $amount, TaxRate $rate, TaxMode $mode): TaxCharge
    {
        [$net, $tax] = $mode->isInclusive()
            ? $this->extractInclusive($amount, $rate->rate_basis_points)
            : $this->addExclusive($amount, $rate->rate_basis_points);

        return new TaxCharge(
            code: $rate->code,
            label: $rate->label(),
            rateBasisPoints: $rate->rate_basis_points,
            mode: $mode,
            net: $net,
            tax: $tax,
        );
    }

    /**
     * Whether any tax in force is inside the prices it is charged on, so that a price is
     * not all goods. Asked once for a whole cart, before anything is asked of its lines.
     */
    public function isInAnyPrice(?CarbonImmutable $at = null): bool
    {
        return TaxRule::query()
            ->where('mode', TaxMode::Inclusive->value)
            ->effectiveAt($at ?? CarbonImmutable::now())
            ->exists();
    }

    /**
     * Whether this account pays no tax right now (D19).
     */
    public function isExempt(BusinessAccount $account, ?CarbonImmutable $at = null): bool
    {
        return TaxExemption::query()
            ->where('business_account_id', $account->id)
            ->effectiveAt($at ?? CarbonImmutable::now())
            ->exists();
    }

    /**
     * Tax added on top. The amount given is net.
     *
     * @return array{Money, Money} net, tax
     */
    protected function addExclusive(Money $net, int $basisPoints): array
    {
        $tax = $net->percentage(
            self::percentFromBasisPoints($basisPoints),
            RoundingMode::HalfAwayFromZero,
        );

        return [$net, $tax];
    }

    /**
     * Tax taken out. The amount given is gross.
     *
     * The net is rounded and the **tax is the remainder**, rather than both
     * being rounded independently. Rounding each separately lets net + tax come
     * to one minor unit more or less than the price the customer was shown — and
     * a gross price that no longer equals its own parts is a reconciliation
     * failure, not a rounding nicety.
     *
     * @return array{Money, Money} net, tax
     */
    protected function extractInclusive(Money $gross, int $basisPoints): array
    {
        $currency = $gross->currency;
        $divisor = (string) (TaxRate::BASIS_POINTS_WHOLE + $basisPoints);

        // `gross × whole ÷ (whole + basisPoints)`, computed at guard precision
        // first — the same shape as Money's own percentage(), just against a
        // divisor Money's API has no method for. fromDecimal() rounds the
        // exact quotient to the currency's own scale.
        $product = bcmul($gross->toDecimal(), (string) TaxRate::BASIS_POINTS_WHOLE, self::GUARD_SCALE);
        $exact = bcdiv($product, $divisor, self::GUARD_SCALE);
        $net = Money::fromDecimal($exact, $currency, RoundingMode::HalfAwayFromZero);

        return [$net, $gross->minus($net)];
    }

    /**
     * A basis-point count as a percent decimal string, without a float —
     * {@see Money::percentage()} divides by 100 itself, so this only needs to
     * place the decimal point two digits from bps' own scale.
     */
    private static function percentFromBasisPoints(int $basisPoints): string
    {
        return sprintf('%d.%02d', intdiv($basisPoints, 100), $basisPoints % 100);
    }
}
