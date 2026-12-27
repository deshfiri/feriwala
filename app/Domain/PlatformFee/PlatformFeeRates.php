<?php

namespace App\Domain\PlatformFee;

use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\PlatformFee\Data\PlatformFeeCharge;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeRate;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Platform fee rates (D140), one for each kind of sale: the ones in force now,
 * which every order still awaiting payment follows, and the ones that were in force
 * at any moment before. Which of them an order is under is for
 * {@see PlatformFeeTerms} to say. Changed by {@see ChangePlatformFeeRates}.
 */
class PlatformFeeRates
{
    /** The highest rate that may be set. */
    public const MAX_PERCENT = '20';

    /**
     * Every category's rate now, read in one query. One never set is off.
     *
     * @return array<string, PlatformFeeRate> keyed by category
     */
    public function all(): array
    {
        $latest = $this->latest();
        $rates = [];

        foreach (PlatformFeeCategory::cases() as $category) {
            $rates[$category->value] = $latest[$category->value] ?? new PlatformFeeRate([
                'category' => $category,
                'version' => 0,
                'is_enabled' => false,
                'percent' => '0.00',
            ]);
        }

        return $rates;
    }

    /**
     * The rates that were in force at a moment. A fee that had not begun by then is
     * not among them.
     *
     * @return array<string, PlatformFeeRate> keyed by category
     */
    public function at(CarbonImmutable $moment): array
    {
        return $this->latest($moment);
    }

    /**
     * The last version of each category, or the last one set by a moment.
     *
     * @return array<string, PlatformFeeRate> keyed by category
     */
    protected function latest(?CarbonImmutable $by = null): array
    {
        return PlatformFeeRate::query()
            ->known()
            ->selectRaw('DISTINCT ON (category) *')
            ->when($by !== null, fn (Builder $query) => $query->where('created_at', '<=', $by))
            ->orderBy('category')
            ->orderByDesc('version')
            ->get()
            ->keyBy(fn (PlatformFeeRate $rate): string => $rate->category->value)
            ->all();
    }

    public function current(PlatformFeeCategory $category): PlatformFeeRate
    {
        return $this->all()[$category->value];
    }

    /**
     * What an order would be charged on these products now, before there is one:
     * nothing while the fee is off.
     */
    public function on(Money $products, PlatformFeeCategory $category): Money
    {
        return $this->charge($products, $category)->amount;
    }

    /** The same, with the rate it was worked out at. */
    public function charge(Money $products, PlatformFeeCategory $category): PlatformFeeCharge
    {
        $rate = $this->current($category);

        return new PlatformFeeCharge(
            rate: $rate,
            products: $products,
            amount: $products->isPositive() ? $products->percentage($rate->charged()) : Money::zero($products->currency),
        );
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
