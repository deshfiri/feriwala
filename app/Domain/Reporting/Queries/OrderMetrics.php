<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Sales and order figures for the admin dashboard, defined once here.
 *
 *   Orders      Every placed order (storefront and wholesale), never a draft and
 *               never an exchange replacement, counted by `placed_at`.
 *   GMV placed  Merchandise value of those orders: subtotal less discount less
 *               tax included in prices. Delivery fees, delivery tax and tax
 *               added on top are left out.
 *   GMV delivered  The same value for orders that first reached "delivered" in
 *               the period, timed by the delivery-status history (D40).
 *   Delivery success  delivered ÷ (delivered + partially delivered + failed +
 *               returned), among orders placed in the period whose delivery
 *               has finished. Partially delivered counts as finished, not success.
 *   Cancellation rate  cancelled ÷ orders placed.
 *
 * Every amount is summed in SQL as NUMERIC and stays a decimal string.
 */
class OrderMetrics
{
    /** Stages a finished delivery can end in. */
    public const FINISHED = ['delivered', 'partially_delivered', 'delivery_failed', 'returned'];

    /** Whether wholesale purchases count as sales: yes for Banij, never for the Partner who bought (D79). */
    protected bool $purchases = true;

    /**
     * The same figures for what a Partner sold, without what they bought.
     */
    public function withoutPurchases(): static
    {
        $sales = clone $this;
        $sales->purchases = false;

        return $sales;
    }

    /** Whether only wholesale purchases count: a wholesale-only Partner's own buying (D136). */
    protected bool $onlyPurchases = false;

    /**
     * The same figures for what a Partner bought from Banij at wholesale, and
     * nothing else.
     */
    public function onlyPurchases(): static
    {
        $purchases = clone $this;
        $purchases->purchases = true;
        $purchases->onlyPurchases = true;

        return $purchases;
    }

    /**
     * @return array<string, mixed>
     */
    public function kpis(DashboardFilters $filters): array
    {
        $current = $this->totals($filters, $filters->start, $filters->end);
        $previous = $filters->hasComparison() ? $this->totals($filters, $filters->previousStart, $filters->previousEnd) : null;

        $delivered = $this->deliveredGmv($filters, $filters->start, $filters->end);
        $deliveredBefore = $filters->hasComparison() ? $this->deliveredGmv($filters, $filters->previousStart, $filters->previousEnd) : null;

        return [
            'gmv_placed' => Metric::money($current['gmv'], $previous['gmv'] ?? null),
            'gmv_delivered' => Metric::money($delivered, $deliveredBefore),
            'orders' => Metric::count($current['orders'], $previous['orders'] ?? null),
            // Nothing sold reads as ৳0.00, never "not available" (owner, 2026-12-18).
            'average_order' => Metric::money(
                $current['orders'] === 0 ? '0.00' : bcdiv($current['gmv'], (string) $current['orders'], 2),
                $previous !== null && $previous['orders'] > 0 ? bcdiv($previous['gmv'], (string) $previous['orders'], 2) : ($previous !== null ? '0.00' : null),
            ),
        ];
    }

    /**
     * Orders placed in the period by stage, and the rates built from them.
     *
     * @return array<string, mixed>
     */
    public function stages(DashboardFilters $filters): array
    {
        $byStage = $this->placed($filters, $filters->start, $filters->end)
            ->selectRaw('stage, count(*) as total')
            ->groupBy('stage')
            ->pluck('total', 'stage')
            ->map(fn ($total) => (int) $total)
            ->all();

        $count = fn (string ...$stages) => array_sum(array_map(fn (string $stage) => $byStage[$stage] ?? 0, $stages));
        $placed = array_sum($byStage);
        $finished = $count(...self::FINISHED);

        return [
            'slices' => array_values(array_filter(array_map(fn (OrderStage $stage) => ($byStage[$stage->value] ?? 0) === 0 ? null : [
                'key' => $stage->value,
                'label' => $stage->label(),
                'value' => $byStage[$stage->value],
                'formatted' => number_format($byStage[$stage->value]),
            ], [...OrderStage::steps(), ...OrderStage::exceptions()]))),
            'total' => $placed,
            'awaiting_processing' => $count('pending', 'confirmed', 'processing'),
            'in_delivery' => $count('packed', 'shipped', 'out_for_delivery'),
            'delivery_success' => Metric::rate($count('delivered'), $finished),
            'cancellation' => Metric::rate($count('cancelled'), $placed),
            'return' => Metric::rate($count('returned'), $finished),
        ];
    }

    /**
     * GMV and order count per day, week or month, every bucket present.
     *
     * @return array{granularity: string, series: list<array<string, mixed>>, ticks: list<array{value: int, label: string}>}
     */
    public function trend(DashboardFilters $filters): array
    {
        $unit = $filters->granularity();
        $start = $filters->start ?? CarbonImmutable::parse((string) ($this->placed($filters, null, $filters->end)->min('placed_at') ?? $filters->end));

        $bucket = match ($unit) {
            'week' => "date_trunc('week', placed_at) as bucket",
            'month' => "date_trunc('month', placed_at) as bucket",
            default => "date_trunc('day', placed_at) as bucket",
        };

        $rows = $this->placed($filters, $start, $filters->end)
            ->selectRaw($bucket)
            ->selectRaw('count(*) as orders, coalesce(sum(subtotal - discount - tax_included), 0)::text as gmv')
            ->groupBy('bucket')
            ->get()
            ->keyBy(fn ($row) => CarbonImmutable::parse((string) $row->bucket)->toDateString());

        $gmvPoints = [];
        $orderPoints = [];
        $peak = '0.00';
        $cursor = match ($unit) {
            'week' => $start->startOfWeek(),
            'month' => $start->startOfMonth(),
            default => $start->startOfDay(),
        };

        while ($cursor->lessThanOrEqualTo($filters->end)) {
            $row = $rows->get($cursor->toDateString());
            $gmv = Metric::decimal($row->gmv ?? null);
            $label = $unit === 'month' ? $cursor->translatedFormat('M Y') : $cursor->translatedFormat('j M');

            $gmvPoints[] = ['label' => $label, 'value' => $this->plottable($gmv), 'formatted' => Metric::money($gmv)['formatted']];
            $orderPoints[] = ['label' => $label, 'value' => (int) ($row->orders ?? 0), 'formatted' => number_format((int) ($row->orders ?? 0))];
            $peak = bccomp($gmv, $peak, 2) > 0 ? $gmv : $peak;

            $cursor = match ($unit) {
                'week' => $cursor->addWeek(),
                'month' => $cursor->addMonth(),
                default => $cursor->addDay(),
            };
        }

        return [
            'granularity' => $unit,
            'series' => [
                ['key' => 'gmv', 'label' => __('dashboard.admin.metrics.gmv_placed'), 'tone' => 1, 'points' => $gmvPoints],
            ],
            'orders' => [
                ['key' => 'orders', 'label' => __('dashboard.admin.metrics.orders'), 'tone' => 2, 'points' => $orderPoints],
            ],
            'ticks' => $this->ticks($peak),
        ];
    }

    /**
     * @return list<array{id: string, name: string, orders: int, gmv: string}>
     */
    public function topPartners(DashboardFilters $filters, int $limit = 5): array
    {
        return array_values($this->placed($filters, $filters->start, $filters->end)
            ->join('business_accounts', 'business_accounts.id', '=', 'orders.business_account_id')
            ->selectRaw('business_accounts.public_id as id, business_accounts.name as name, count(*) as orders, coalesce(sum(orders.subtotal - orders.discount - orders.tax_included), 0)::text as gmv')
            ->groupBy('business_accounts.public_id', 'business_accounts.name')
            ->orderByRaw('sum(orders.subtotal - orders.discount - orders.tax_included) desc')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'orders' => (int) $row->orders,
                'gmv' => Metric::money(Metric::decimal($row->gmv))['formatted'],
            ])
            ->all());
    }

    /**
     * @return list<array{name: string, sku: string|null, quantity: int, sales: string}>
     */
    public function bestSellers(DashboardFilters $filters, int $limit = 5): array
    {
        return array_values($this->placed($filters, $filters->start, $filters->end)
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->whereNotIn('orders.stage', ['cancelled'])
            ->whereNull('order_items.superseded_by_revision_id')
            ->selectRaw('order_items.product_id, max(order_items.product_name) as name, max(order_items.sku) as sku, sum(order_items.quantity) as quantity, coalesce(sum(order_items.line_subtotal - order_items.discount - order_items.tax_included), 0)::text as sales')
            ->groupBy('order_items.product_id')
            ->orderByDesc('quantity')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'name' => (string) $row->name,
                'sku' => $row->sku === null ? null : (string) $row->sku,
                'quantity' => (int) $row->quantity,
                'sales' => Metric::money(Metric::decimal($row->sales))['formatted'],
            ])
            ->all());
    }

    /**
     * The latest orders. `$href` says where each opens; the admin's order page
     * unless a partner's dashboard passes its own.
     *
     * @param  (callable(object): string)|null  $href
     * @return list<array<string, mixed>>
     */
    public function recent(DashboardFilters $filters, int $limit = 8, ?callable $href = null): array
    {
        return array_values($this->placed($filters, null, $filters->end)
            ->join('business_accounts', 'business_accounts.id', '=', 'orders.business_account_id')
            ->select(['orders.id', 'orders.public_id', 'orders.reference', 'orders.stage', 'orders.source', 'orders.total', 'orders.placed_at', 'business_accounts.name as partner'])
            ->orderByDesc('orders.placed_at')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'id' => (string) $row->public_id,
                'reference' => (string) $row->reference,
                'partner' => (string) $row->partner,
                'stage' => OrderStage::tryFrom((string) $row->stage)?->label() ?? (string) $row->stage,
                'total' => Metric::money(Metric::decimal($row->total))['formatted'],
                'placed_at' => CarbonImmutable::parse((string) $row->placed_at)->toIso8601String(),
                'href' => $href === null ? route('admin.orders.show', (string) $row->public_id) : $href($row),
            ])
            ->all());
    }

    /**
     * Orders placed in the period, split by where they came from: the partner's
     * own storefronts, and wholesale purchases from Banij.
     *
     * @return array{store: array<string, mixed>, wholesale: array<string, mixed>, other: array<string, mixed>}
     */
    public function bySource(DashboardFilters $filters): array
    {
        $rows = $this->placed($filters, $filters->start, $filters->end)
            ->selectRaw("case when source = 'website' then 'store' when source = 'erp_wholesale' then 'wholesale' else 'other' end as kind")
            ->selectRaw('count(*) as orders, coalesce(sum(subtotal - discount - tax_included), 0)::text as gmv')
            ->groupBy('kind')
            ->get()
            ->keyBy('kind');

        $one = fn (string $kind) => [
            'count' => (int) ($rows->get($kind)->orders ?? 0),
            ...Metric::money(Metric::decimal($rows->get($kind)->gmv ?? null)),
        ];

        return ['store' => $one('store'), 'wholesale' => $one('wholesale'), 'other' => $one('other')];
    }

    /**
     * Placed sales orders in the filters' scope, optionally inside a window.
     */
    public function placed(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        return DB::table('orders')
            ->whereNotNull('orders.placed_at')
            ->where('orders.status', '!=', 'draft')
            ->where('orders.source', '!=', OrderSource::Exchange->value)
            ->where('orders.currency_code', 'BDT')
            ->when(! $this->purchases, fn (Builder $q) => $q->where('orders.source', '!=', OrderSource::ErpWholesale->value))
            ->when($this->onlyPurchases, fn (Builder $q) => $q->where('orders.source', OrderSource::ErpWholesale->value))
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('orders.business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('orders.website_id', $filters->websiteId))
            ->when($from !== null, fn (Builder $q) => $q->where('orders.placed_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('orders.placed_at', '<=', $to));
    }

    /**
     * Orders in scope that first reached "delivered" inside the window.
     */
    public function deliveredIn(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        $firstDelivered = DB::table('order_delivery_status_history')
            ->where('new_status', 'delivered')
            ->groupBy('order_id')
            ->select('order_id')
            ->when($from !== null, fn (Builder $q) => $q->havingRaw('min(changed_at) >= ?', [$from]))
            ->when($to !== null, fn (Builder $q) => $q->havingRaw('min(changed_at) <= ?', [$to]));

        return $this->placed($filters, null, null)->whereIn('orders.id', $firstDelivered);
    }

    /**
     * @return array{gmv: numeric-string, orders: int}
     */
    protected function totals(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $row = $this->placed($filters, $from, $to)
            ->selectRaw('count(*) as orders, coalesce(sum(subtotal - discount - tax_included), 0)::text as gmv')
            ->first();

        return ['gmv' => Metric::decimal($row->gmv ?? null), 'orders' => (int) ($row->orders ?? 0)];
    }

    protected function deliveredGmv(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): string
    {
        return Metric::decimal($this->deliveredIn($filters, $from, $to)
            ->selectRaw('coalesce(sum(subtotal - discount - tax_included), 0)::text as gmv')
            ->value('gmv'));
    }

    /** Taka as whole poisha-free units for plotting: the chart contract wants an integer. */
    protected function plottable(string $amount): int
    {
        return (int) bcdiv($amount, '1', 0);
    }

    /**
     * Five round y-axis lines, labelled server-side.
     *
     * @return list<array{value: int, label: string}>
     */
    protected function ticks(string $peak): array
    {
        $top = max(1, $this->plottable($peak));
        $raw = (int) ceil($top / 4);
        $magnitude = 10 ** max(0, strlen((string) $raw) - 2);
        $step = (int) (ceil($raw / $magnitude) * $magnitude);

        return array_map(fn (int $index) => [
            'value' => $step * $index,
            'label' => Metric::money((string) ($step * $index))['formatted'],
        ], range(0, 4));
    }
}
