<?php

namespace App\Domain\Reporting;

/**
 * What a dashboard's figures add up to, in a sentence each: the few things worth
 * knowing before reading a chart.
 *
 * Nothing is worked out twice. Every sentence is read off figures the page has
 * already loaded, so an insight can never contradict the number beside it. Each
 * has a floor under it: one late parcel out of two is not a trend, so a rate
 * waits for enough orders before it is called anything.
 */
final class Insights
{
    /** The most shown at once; past this they stop being read. */
    public const MOST = 4;

    /** Finished deliveries, or orders, before a rate is worth a sentence. */
    public const ENOUGH = 5;

    /** @var list<array{key: string, tone: string, title: string, body: string, href: string|null}> */
    private array $found = [];

    /**
     * Sales against the period before; without one, the best step so far.
     *
     * @param  array{granularity: string, measures: list<array<string, mixed>>}  $performance
     */
    public function sales(array $performance): self
    {
        $sales = $this->measure($performance, 'sales');

        if ($sales === null || $sales['empty'] === true) {
            return $this;
        }

        $change = $sales['metric']['change'] ?? null;

        if ($change !== null && $change['direction'] !== 'flat') {
            $up = $change['direction'] === 'up';

            $this->add($up ? 'sales_up' : 'sales_down', $up ? 'success' : 'warning', [
                'percent' => $change['percent'],
                'now' => $sales['metric']['formatted'],
                'before' => (string) $sales['metric']['previous'],
            ]);
        }

        $points = $sales['series'][0]['points'];
        $best = null;

        foreach ($points as $point) {
            if ($point['value'] > ($best['value'] ?? 0)) {
                $best = $point;
            }
        }

        if ($best !== null && count($points) >= self::ENOUGH) {
            $this->add('best_'.$performance['granularity'], 'info', ['when' => $best['label'], 'amount' => $best['formatted']]);
        }

        return $this;
    }

    /**
     * How deliveries end, once enough of them have.
     *
     * @param  array<string, mixed>  $stages
     */
    public function deliveries(array $stages): self
    {
        $success = $stages['delivery_success'];

        if ($success['available'] && $success['denominator'] >= self::ENOUGH) {
            $lost = $success['denominator'] - $success['numerator'];

            if (bccomp(Metric::decimal($success['value']), '80', 1) === -1) {
                $this->add('deliveries_lost', 'danger', ['lost' => $lost, 'total' => $success['denominator'], 'percent' => $success['value']]);
            } elseif (bccomp(Metric::decimal($success['value']), '90', 1) >= 0) {
                $this->add('deliveries_good', 'success', ['percent' => $success['value'], 'total' => $success['denominator']]);
            }
        }

        $cancelled = $stages['cancellation'];

        if ($cancelled['available'] && $cancelled['denominator'] >= self::ENOUGH && bccomp(Metric::decimal($cancelled['value']), '15', 1) >= 0) {
            $this->add('cancellations', 'warning', ['percent' => $cancelled['value'], 'count' => $cancelled['numerator'], 'total' => $cancelled['denominator']]);
        }

        return $this;
    }

    /**
     * What a Partner keeps of every ৳100 sold.
     *
     * @param  array<string, mixed>  $profit
     */
    public function margin(array $profit): self
    {
        $share = $profit['profit']['share'] ?? null;

        if ($share === null || $profit['orders'] === 0) {
            return $this;
        }

        return bccomp(Metric::decimal($share), '0', 1) === -1
            ? $this->add('margin_loss', 'danger', ['amount' => str_replace('-', '', $profit['profit']['formatted'])])
            : $this->add('margin', 'info', ['kept' => bcdiv(Metric::decimal($share), '1', 0), 'profit' => $profit['profit']['formatted'], 'orders' => $profit['orders']]);
    }

    /**
     * How much of Banij's sales rest on one Partner, and who sells nothing.
     *
     * @param  list<array<string, mixed>>  $topPartners
     * @param  array{granularity: string, measures: list<array<string, mixed>>}  $performance
     */
    public function partners(array $topPartners, array $performance, int $withoutSales): self
    {
        $total = Metric::decimal($this->measure($performance, 'sales')['metric']['value']['amount'] ?? null);

        // Over a single day whoever ordered first carries it all: no reading of a platform.
        if ($performance['granularity'] !== 'hour' && count($topPartners) > 1 && bccomp($total, '0', 2) === 1) {
            $share = bcdiv(bcmul(Metric::decimal($topPartners[0]['amount']), '100', 4), $total, 1);

            if (bccomp($share, '40', 1) >= 0) {
                $this->add('one_partner', 'warning', ['partner' => $topPartners[0]['name'], 'percent' => $share]);
            }
        }

        return $withoutSales === 0 ? $this : $this->add('idle_partners', 'info', ['count' => $withoutSales], route('admin.accounts.index'));
    }

    /**
     * What a Vendor can be paid now, and what is still moving.
     *
     * @param  array{stages: list<array<string, mixed>>, ...}  $payouts
     */
    public function payouts(array $payouts): self
    {
        $stages = array_column($payouts['stages'], null, 'key');
        $waiting = $stages['eligible'] ?? null;
        $moving = $stages['pending'] ?? null;

        if ($waiting !== null && $waiting['count'] > 0) {
            $this->add('ready_to_pay', 'success', ['amount' => $waiting['formatted'], 'count' => $waiting['count']], $waiting['href']);
        }

        return $moving === null || $moving['count'] === 0
            ? $this
            : $this->add('still_moving', 'info', ['amount' => $moving['formatted'], 'count' => $moving['count']], $moving['href']);
    }

    /**
     * @return list<array{key: string, tone: string, title: string, body: string, href: string|null}>
     */
    public function toArray(): array
    {
        $order = ['danger' => 0, 'warning' => 1, 'success' => 2, 'info' => 3];

        // What needs doing first, then what is going well, then what is worth knowing.
        usort($this->found, fn (array $one, array $other) => $order[$one['tone']] <=> $order[$other['tone']]);

        return array_slice($this->found, 0, self::MOST);
    }

    /**
     * @param  array{measures: list<array<string, mixed>>}  $performance
     * @return array<string, mixed>|null
     */
    private function measure(array $performance, string $key): ?array
    {
        foreach ($performance['measures'] as $measure) {
            if ($measure['key'] === $key) {
                return $measure;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string|int>  $words
     */
    private function add(string $key, string $tone, array $words, ?string $href = null): self
    {
        $words = array_map(fn (string|int $word) => is_int($word) ? number_format($word) : $word, $words);

        $this->found[] = [
            'key' => $key,
            'tone' => $tone,
            'title' => __("dashboard.kit.insights.{$key}.title", $words),
            'body' => __("dashboard.kit.insights.{$key}.body", $words),
            'href' => $href,
        ];

        return $this;
    }
}
