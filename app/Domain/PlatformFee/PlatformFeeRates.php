<?php

namespace App\Domain\PlatformFee;

use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeRate;
use App\Support\Money\Money;

/**
 * The Platform fee rates in force now (D140), one for each kind of sale. What a
 * new order is placed under; an order already placed keeps its own
 * ({@see Models\PlatformFee}). Changed by {@see ChangePlatformFeeRates}.
 */
class PlatformFeeRates
{
    /** The highest rate that may be set. */
    public const MAX_PERCENT = '20';

    /**
     * Every category's rate, read in one query.
     *
     * @return array<string, PlatformFeeRate> keyed by category
     */
    public function all(): array
    {
        $latest = PlatformFeeRate::query()
            ->selectRaw('DISTINCT ON (category) *')
            ->orderBy('category')
            ->orderByDesc('version')
            ->get()
            ->keyBy(fn (PlatformFeeRate $rate): string => $rate->category->value);

        $rates = [];

        foreach (PlatformFeeCategory::cases() as $category) {
            $rates[$category->value] = $latest->get($category->value) ?? new PlatformFeeRate([
                'category' => $category,
                'version' => 0,
                'is_enabled' => false,
                'percent' => '0.00',
            ]);
        }

        return $rates;
    }

    public function current(PlatformFeeCategory $category): PlatformFeeRate
    {
        return $this->all()[$category->value];
    }

    /**
     * What a new order would be charged on these products, before there is an
     * order: nothing while the fee is off.
     */
    public function on(Money $products, PlatformFeeCategory $category): Money
    {
        return $products->isPositive()
            ? $products->percentage($this->current($category)->charged())
            : Money::zero($products->currency);
    }

    /**
     * A rate as two-decimal exact text, or null when it is not one that may be
     * set: a plain number from 0 to {@see MAX_PERCENT}, to the hundredth.
     *
     * @return numeric-string|null
     */
    public static function percent(mixed $percent): ?string
    {
        if (! is_string($percent) || ! is_numeric($percent) || preg_match('/^\d{1,3}(\.\d{1,2})?$/', $percent) !== 1) {
            return null;
        }

        return bccomp($percent, self::MAX_PERCENT, 2) <= 0 ? bcadd($percent, '0', 2) : null;
    }

    /** A rate as people read it: "1", "1.5", never "1.00". */
    public static function shown(string $percent): string
    {
        return str_contains($percent, '.') ? rtrim(rtrim($percent, '0'), '.') : $percent;
    }
}
