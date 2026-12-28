<?php

namespace App\Domain\PlatformFee\Queries;

use App\Domain\PlatformFee\Models\PlatformFeeRate;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Support\Money\Money;

/**
 * What Admin → Settings → Payments shows of the Platform fee (D140): each rate in
 * force, what it comes to on ৳1,000 of products, and every change made to one.
 */
class PlatformFeeSettings
{
    /** Changes shown, newest first. */
    protected const HISTORY = 100;

    public function __construct(protected PlatformFeeRates $rates) {}

    /**
     * @return array{
     *     rates: list<array{category: string, label: string, enabled: bool, percent: string, example: array{products: array<string, mixed>, fee: array<string, mixed>}}>,
     *     max: string,
     *     history: list<array{id: int, label: string, before: array{enabled: bool, percent: string}|null, after: array{enabled: bool, percent: string}, by: string|null, at: string}>
     * }
     */
    public function summary(): array
    {
        $products = Money::fromDecimal('1000');

        return [
            'rates' => array_values(array_map(fn (PlatformFeeRate $rate): array => [
                'category' => $rate->category->value,
                'label' => $rate->category->label(),
                'enabled' => $rate->is_enabled,
                'percent' => PlatformFeeRates::shown($rate->percent),
                'example' => [
                    'products' => $products->jsonSerialize(),
                    'fee' => $products->percentage($rate->charged())->jsonSerialize(),
                ],
            ], $this->rates->all())),
            'max' => PlatformFeeRates::MAX_PERCENT,
            'history' => $this->history(),
        ];
    }

    /**
     * @return list<array{id: int, label: string, before: array{enabled: bool, percent: string}|null, after: array{enabled: bool, percent: string}, by: string|null, at: string}>
     */
    protected function history(): array
    {
        return array_values(PlatformFeeRate::query()
            ->known()
            ->select('platform_fee_rates.*')
            ->selectRaw('LAG(is_enabled) OVER (PARTITION BY category ORDER BY version) AS enabled_before')
            ->selectRaw('LAG(percent) OVER (PARTITION BY category ORDER BY version) AS percent_before')
            ->with('changedBy:id,name')
            ->orderByDesc('id')
            ->limit(self::HISTORY)
            ->get()
            ->map(fn (PlatformFeeRate $rate): array => [
                'id' => $rate->id,
                'label' => $rate->category->label(),
                // None for the rate the fee started at.
                'before' => $rate->getAttribute('percent_before') === null ? null : [
                    'enabled' => (bool) $rate->getAttribute('enabled_before'),
                    'percent' => PlatformFeeRates::shown((string) $rate->getAttribute('percent_before')),
                ],
                'after' => ['enabled' => $rate->is_enabled, 'percent' => PlatformFeeRates::shown($rate->percent)],
                'by' => $rate->changedBy?->name,
                'at' => $rate->created_at->toIso8601String(),
            ])
            ->all());
    }
}
