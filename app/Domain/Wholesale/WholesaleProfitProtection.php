<?php

namespace App\Domain\Wholesale;

use App\Domain\Billing\Data\WholesaleLine;
use App\Domain\Wholesale\Models\WholesaleProfitRule;
use App\Support\Money\Money;
use RoundingMode;

/**
 * How much a coupon may take off each wholesale line without that line losing
 * money (D124). Banij sells wholesale on thin margins, so every line is held
 * to its own profit:
 *
 *     available profit per unit = selling price − purchase cost − running cost
 *     most off per unit         = max(0, available profit − minimum profit)
 *     most off the line         = most off per unit × quantity
 *
 * - **Purchase cost** is the product's (or its variation's) base cost. A line
 *   with none entered takes no discount at all; ৳0 counts as none.
 * - **Running cost** and **minimum profit** come from the product's own rule,
 *   then its category's, then the category above, then the general rule, each
 *   figure on its own. A minimum profit set both ways uses the larger: a fixed
 *   amount per unit, and a share of the unit's wholesale selling price
 *   (rounded up, so the share is never under-protected).
 * - A rule can keep coupons off a product or a category altogether.
 * - Until the general rule is set, no wholesale coupon works: nothing is
 *   assumed to be zero.
 *
 * One line's room is never lent to another: each line is capped on its own.
 * Never shown to a partner.
 */
class WholesaleProfitProtection
{
    /** @var array<string, WholesaleProfitRule|null> */
    private array $rules = [];

    private ?WholesaleProfitRule $general = null;

    private bool $loaded = false;

    /** Whether the general rule is set, without which no wholesale coupon works. */
    public function isConfigured(): bool
    {
        $general = $this->general();

        return $general !== null
            && $general->operational_cost !== null
            && ($general->minimum_profit !== null || $general->minimum_profit_basis_points !== null);
    }

    /** The most a coupon may take off this line, never negative. */
    public function room(WholesaleLine $line): Money
    {
        $zero = Money::zero($line->unitPrice->currency);
        $cost = $line->unitCost();

        if (! $this->isConfigured() || $cost === null || ! $this->allowed($line)) {
            return $zero;
        }

        $running = $this->money($line, 'operational_cost') ?? $zero;
        $available = $line->unitPrice->minus($cost)->minus($running);
        $perUnit = $available->minus($this->minimumProfit($line));

        return $perUnit->isPositive() ? $perUnit->multipliedBy($line->quantity) : $zero;
    }

    /** The least each unit must still earn. */
    public function minimumProfit(WholesaleLine $line): Money
    {
        $fixed = $this->money($line, 'minimum_profit') ?? Money::zero($line->unitPrice->currency);
        $basisPoints = $this->basisPoints($line);
        $share = $basisPoints === null
            ? null
            : $line->unitPrice->percentage(sprintf('%d.%02d', intdiv($basisPoints, 100), $basisPoints % 100), RoundingMode::AwayFromZero);

        return $share !== null && $share->greaterThan($fixed) ? $share : $fixed;
    }

    /** Whether any rule keeps coupons off this line's product. */
    protected function allowed(WholesaleLine $line): bool
    {
        foreach ($this->chain($line) as $rule) {
            if ($rule !== null && ! $rule->coupons_allowed) {
                return false;
            }
        }

        return true;
    }

    /** The first rule in the chain that sets this amount. */
    protected function money(WholesaleLine $line, string $field): ?Money
    {
        foreach ($this->chain($line) as $rule) {
            $value = $rule?->getAttribute($field);

            if ($value instanceof Money) {
                return $value;
            }
        }

        return null;
    }

    /** The first rule in the chain that sets a least profit as a share. */
    protected function basisPoints(WholesaleLine $line): ?int
    {
        foreach ($this->chain($line) as $rule) {
            if ($rule?->minimum_profit_basis_points !== null) {
                return $rule->minimum_profit_basis_points;
            }
        }

        return null;
    }

    /**
     * The product's rule, its category's, the category above, the general.
     *
     * @return list<WholesaleProfitRule|null>
     */
    protected function chain(WholesaleLine $line): array
    {
        $this->load();

        $chain = [$this->rules['product:'.$line->product->id] ?? null];

        foreach ($line->categoryIds() as $categoryId) {
            $chain[] = $this->rules['category:'.$categoryId] ?? null;
        }

        $chain[] = $this->general;

        return $chain;
    }

    protected function general(): ?WholesaleProfitRule
    {
        $this->load();

        return $this->general;
    }

    protected function load(): void
    {
        if ($this->loaded) {
            return;
        }

        foreach (WholesaleProfitRule::query()->get() as $rule) {
            match ($rule->scope) {
                WholesaleProfitRule::GLOBAL => $this->general = $rule,
                WholesaleProfitRule::CATEGORY => $this->rules['category:'.$rule->category_id] = $rule,
                default => $this->rules['product:'.$rule->product_id] = $rule,
            };
        }

        $this->loaded = true;
    }

    /** Read the rules afresh, after staff change one. */
    public function forget(): void
    {
        $this->loaded = false;
        $this->rules = [];
        $this->general = null;
    }
}
