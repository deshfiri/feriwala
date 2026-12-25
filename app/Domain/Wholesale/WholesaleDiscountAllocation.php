<?php

namespace App\Domain\Wholesale;

use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * Shares a wholesale discount across the lines it comes off, each within its
 * own room (D124).
 *
 * The discount is spread in proportion to the lines' totals. A line whose
 * share would be more than its room gets its room, and what it could not take
 * is spread again over the lines that still have room, until it is all placed
 * or no line has room left. The shares always add up exactly to what was
 * placed: poisha are handed out by {@see Money::allocate()}, largest first,
 * never past a line's room. Lines not given are given nothing.
 */
final class WholesaleDiscountAllocation
{
    /**
     * @param  array<string, Money>  $weights  each line's total
     * @param  array<string, Money>  $rooms  the most each line may take
     * @return array<string, Money> each line's share; their sum is min(discount, all rooms)
     */
    public static function share(Money $discount, array $weights, array $rooms, Currency $currency): array
    {
        $zero = Money::zero($currency);
        $shares = array_map(fn () => $zero, $weights);
        $left = $discount;

        // At most one round per line: each round fills at least one line, or places everything.
        for ($round = 0; $round <= count($weights) && $left->isPositive(); $round++) {
            $open = array_filter(
                $weights,
                fn (Money $weight, string $key) => $weight->isPositive() && $rooms[$key]->minus($shares[$key])->isPositive(),
                ARRAY_FILTER_USE_BOTH,
            );

            if ($open === []) {
                break;
            }

            $ratios = array_map(fn (Money $weight) => (int) bcdiv($weight->toDecimal(), $currency->smallestUnit(), 0), $open);

            if (array_sum($ratios) === 0) {
                break;
            }

            $placed = $zero;

            foreach ($left->allocate($ratios) as $index => $part) {
                $key = (string) $index;
                $free = $rooms[$key]->minus($shares[$key]);
                $take = $part->greaterThan($free) ? $free : $part;
                $shares[$key] = $shares[$key]->plus($take);
                $placed = $placed->plus($take);
            }

            $left = $left->minus($placed);

            if (! $placed->isPositive()) {
                break;
            }
        }

        $placedShares = [];

        foreach ($shares as $key => $share) {
            $placedShares[(string) $key] = $share;
        }

        return $placedShares;
    }
}
