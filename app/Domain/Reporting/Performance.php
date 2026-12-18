<?php

namespace App\Domain\Reporting;

use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * Puts a dashboard's figures over time into the shape its chart reads: for each
 * measure the total, the total before it, the change, and a line for each period
 * over the same steps.
 *
 * A measure's total is the sum of its own line, so the figure and the chart
 * under it can never disagree. Everything is bcmath on decimal strings; the only
 * integers are the heights a line is drawn at.
 */
final class Performance
{
    /** @var array<string, array<string, mixed>> */
    private array $measures = [];

    public function __construct(
        private readonly Timeline $timeline,
        private readonly ?Timeline $before,
    ) {}

    /**
     * Money over time, by step.
     *
     * @param  array<string, string>  $now
     * @param  array<string, string>|null  $then
     */
    public function money(string $key, string $label, string $hint, array $now, ?array $then, ?string $total = null, ?string $totalBefore = null): self
    {
        $total ??= self::sum($now);
        $totalBefore ??= $then === null ? null : self::sum($then);

        return $this->add($key, $label, $hint, Metric::money($total, $totalBefore), $now, $then, money: true);
    }

    /**
     * A count over time, by step.
     *
     * @param  array<string, int>  $now
     * @param  array<string, int>|null  $then
     */
    public function count(string $key, string $label, string $hint, array $now, ?array $then, ?int $total = null, ?int $totalBefore = null): self
    {
        $total ??= array_sum($now);
        $totalBefore ??= $then === null ? null : array_sum($then);

        return $this->add(
            $key,
            $label,
            $hint,
            Metric::count($total, $totalBefore),
            array_map(strval(...), $now),
            $then === null ? null : array_map(strval(...), $then),
            money: false,
        );
    }

    /**
     * What each order came to on average: an amount over a count, step by step.
     * Not available at all without an order to divide by.
     *
     * @param  array<string, string>  $amounts
     * @param  array<string, int>  $counts
     * @param  array<string, string>|null  $amountsBefore
     * @param  array<string, int>|null  $countsBefore
     */
    public function average(string $key, string $label, string $hint, array $amounts, array $counts, ?array $amountsBefore, ?array $countsBefore): self
    {
        $over = function (array $amounts, array $counts): array {
            $out = [];

            foreach ($counts as $step => $count) {
                if ($count > 0) {
                    $out[$step] = bcdiv(Metric::decimal($amounts[$step] ?? null), (string) $count, 2);
                }
            }

            return $out;
        };

        $orders = array_sum($counts);
        $ordersBefore = $countsBefore === null ? 0 : array_sum($countsBefore);

        $metric = $orders === 0
            ? Metric::unavailable(__('dashboard.admin.reasons.no_orders'))
            : Metric::money(
                bcdiv(self::sum($amounts), (string) $orders, 2),
                $ordersBefore === 0 ? null : bcdiv(self::sum($amountsBefore ?? []), (string) $ordersBefore, 2),
            );

        return $this->add($key, $label, $hint, $metric, $over($amounts, $counts), $countsBefore === null ? null : $over($amountsBefore ?? [], $countsBefore), money: true);
    }

    /**
     * @return array{granularity: string, measures: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['granularity' => $this->timeline->unit, 'measures' => array_values($this->measures)];
    }

    /**
     * @param  array<string, string>  $amounts
     * @return numeric-string
     */
    public static function sum(array $amounts): string
    {
        $total = '0.00';

        foreach ($amounts as $amount) {
            $total = bcadd($total, Metric::decimal($amount), 2);
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $metric
     * @param  array<string, string>  $now
     * @param  array<string, string>|null  $then
     */
    private function add(string $key, string $label, string $hint, array $metric, array $now, ?array $then, bool $money): self
    {
        $series = [['key' => $key, 'label' => $label, 'tone' => 1, 'points' => $this->points($this->timeline, $now, $money)]];

        if ($then !== null && $this->before !== null) {
            $series[] = [
                'key' => $key.'_before',
                'label' => __('dashboard.kit.before'),
                'comparison' => true,
                // Never longer than the period it stands behind.
                'points' => array_slice($this->points($this->before, $then, $money), 0, count($series[0]['points'])),
            ];
        }

        $heights = array_merge(...array_map(fn (array $one) => array_column($one['points'], 'value'), $series));

        $this->measures[$key] = [
            'key' => $key,
            'label' => $label,
            'hint' => $hint,
            'metric' => $metric,
            'series' => $series,
            'ticks' => self::ticks($heights === [] ? 0 : min($heights), $heights === [] ? 0 : max($heights), $money),
            // Nothing in either period: said in words, not drawn as a flat line.
            'empty' => $now === [] && ($then ?? []) === [],
        ];

        return $this;
    }

    /**
     * @param  array<string, string>  $values
     * @return list<array{label: string, value: int, formatted: string}>
     */
    private function points(Timeline $timeline, array $values, bool $money): array
    {
        $points = [];

        foreach ($timeline->steps() as $step => $label) {
            $value = Metric::decimal($values[$step] ?? null);

            $points[] = [
                'label' => $label,
                // Whole taka: the height of a point, never the figure read.
                'value' => (int) bcdiv($value, '1', 0),
                'formatted' => $money ? Metric::money($value)['formatted'] : number_format((int) $value),
            ];
        }

        return $points;
    }

    /**
     * Round lines across the chart from its lowest value to its highest, always
     * with zero among them: a profit can be a loss.
     *
     * @return list<array{value: int, label: string}>
     */
    private static function ticks(int $lowest, int $highest, bool $money): array
    {
        $lowest = min(0, $lowest);
        $highest = max(0, $highest);
        $rough = max(1, (int) ceil(max(1, $highest - $lowest) / 5));
        $magnitude = 10 ** (strlen((string) $rough) - 1);
        $step = $magnitude * 10;

        foreach ([1, 2, 5] as $factor) {
            if ($factor * $magnitude >= $rough) {
                $step = $factor * $magnitude;
                break;
            }
        }

        $ticks = [];

        for ($index = -intdiv(-$lowest + $step - 1, $step); $index * $step < $highest + $step && ($index <= 0 || ($index - 1) * $step < $highest); $index++) {
            $value = $index * $step;
            $ticks[] = [
                'value' => $value,
                'label' => $money
                    // Whole taka needs no ".00" down the side of a chart.
                    ? preg_replace('/\.00$/', '', Money::fromDecimal((string) $value, Currency::BDT)->format()) ?? ''
                    : number_format($value),
            ];
        }

        return $ticks;
    }
}
