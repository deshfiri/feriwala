<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use App\Domain\Reporting\Timeline;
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
 * A wholesale purchase is a sale to Banij and a cost to the Partner who made it,
 * so a Partner's own figures leave it out: {@see withoutPurchases()}.
 *
 * Every amount is summed in SQL as NUMERIC and stays a decimal string.
 */
class OrderMetrics
{
    /** Stages a finished delivery can end in. */
    public const FINISHED = ['delivered', 'partially_delivered', 'delivery_failed', 'returned'];

    /**
     * The stages as the six things somebody wants to know, in the order an order
     * takes them, each with the tone it is told in.
     */
    public const PIPELINE = [
        'in_progress' => ['info', ['pending', 'confirmed', 'processing']],
        'on_the_way' => ['brand', ['packed', 'shipped', 'out_for_delivery']],
        'delivered' => ['success', ['delivered', 'exchanged', 'stored']],
        'problem' => ['warning', ['on_hold', 'delivery_failed', 'partially_delivered', 'exchange_requested']],
        'returned' => ['neutral', ['returned']],
        'cancelled' => ['danger', ['cancelled']],
    ];

    /** Whether wholesale purchases count as sales: yes for Banij, never for the Partner who bought. */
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
            ...$this->placedFigures($current, $previous),
            'gmv_delivered' => Metric::money($delivered, $deliveredBefore),
            'average_order' => $current['orders'] === 0
                ? Metric::unavailable(__('dashboard.admin.reasons.no_orders'))
                : Metric::money(bcdiv($current['gmv'], (string) $current['orders'], 2), $previous !== null && $previous['orders'] > 0 ? bcdiv($previous['gmv'], (string) $previous['orders'], 2) : null),
        ];
    }

    /**
     * Sales and orders placed alone, for a figure that needs nothing about
     * deliveries: today's, or this month's.
     *
     * @return array{gmv_placed: array<string, mixed>, orders: array<string, mixed>}
     */
    public function placedKpis(DashboardFilters $filters): array
    {
        return $this->placedFigures(
            $this->totals($filters, $filters->start, $filters->end),
            $filters->hasComparison() ? $this->totals($filters, $filters->previousStart, $filters->previousEnd) : null,
        );
    }

    /**
     * @param  array{gmv: numeric-string, orders: int}  $current
     * @param  array{gmv: numeric-string, orders: int}|null  $previous
     * @return array{gmv_placed: array<string, mixed>, orders: array<string, mixed>}
     */
    protected function placedFigures(array $current, ?array $previous): array
    {
        return [
            'gmv_placed' => Metric::money($current['gmv'], $previous['gmv'] ?? null),
            'orders' => Metric::count($current['orders'], $previous['orders'] ?? null),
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
                'tone' => $stage->tone(),
                'value' => $byStage[$stage->value],
                'formatted' => number_format($byStage[$stage->value]),
            ], [...OrderStage::steps(), ...OrderStage::exceptions()]))),
            'pipeline' => array_map(fn (string $key) => [
                'key' => $key,
                'label' => __('dashboard.kit.pipeline.'.$key),
                'tone' => self::PIPELINE[$key][0],
                'value' => $count(...self::PIPELINE[$key][1]),
                'formatted' => number_format($count(...self::PIPELINE[$key][1])),
                'share' => Metric::rate($count(...self::PIPELINE[$key][1]), $placed)['value'],
            ], array_keys(self::PIPELINE)),
            'total' => $placed,
            'awaiting_processing' => $count('pending', 'confirmed', 'processing'),
            'in_delivery' => $count('packed', 'shipped', 'out_for_delivery'),
            'delivery_success' => Metric::rate($count('delivered'), $finished),
            'cancellation' => Metric::rate($count('cancelled'), $placed),
            'return' => Metric::rate($count('returned'), $finished),
        ];
    }

    /**
     * Sales and order count by step of the timeline, for orders placed in a window.
     *
     * @return array{sales: array<string, string>, orders: array<string, int>}
     */
    public function placedOverTime(DashboardFilters $filters, Timeline $timeline, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        return $this->overTime($this->placed($filters, $from, $to), $timeline, 'orders.placed_at');
    }

    /**
     * The same by the day each order first reached "delivered".
     *
     * @return array{sales: array<string, string>, orders: array<string, int>}
     */
    public function deliveredOverTime(DashboardFilters $filters, Timeline $timeline, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        return $this->overTime($this->deliveredIn($filters, $from, $to), $timeline, 'first_delivery.delivered_at');
    }

    /** When the first order in scope was placed: where "all time" starts. */
    public function firstPlacedAt(DashboardFilters $filters): ?CarbonImmutable
    {
        $first = $this->placed($filters, null, $filters->end)->min('orders.placed_at');

        return $first === null ? null : CarbonImmutable::parse((string) $first);
    }

    /**
     * @return list<array{id: string, name: string, orders: int, amount: string, gmv: string, bar: string|null}>
     */
    public function topPartners(DashboardFilters $filters, int $limit = 5): array
    {
        $rows = $this->placed($filters, $filters->start, $filters->end)
            ->join('business_accounts', 'business_accounts.id', '=', 'orders.business_account_id')
            ->selectRaw('business_accounts.public_id as id, business_accounts.name as name, count(*) as orders, coalesce(sum(orders.subtotal - orders.discount - orders.tax_included), 0)::text as gmv')
            ->groupBy('business_accounts.public_id', 'business_accounts.name')
            ->orderByRaw('sum(orders.subtotal - orders.discount - orders.tax_included) desc')
            ->limit($limit)
            ->get();
        $most = Metric::decimal($rows->first()->gmv ?? null);

        return array_values($rows
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'orders' => (int) $row->orders,
                'amount' => Metric::decimal($row->gmv),
                'gmv' => Metric::money(Metric::decimal($row->gmv))['formatted'],
                'bar' => self::bar(Metric::decimal($row->gmv), $most),
            ])
            ->all());
    }

    /**
     * @return list<array{name: string, sku: string|null, quantity: int, sales: string, bar: string|null}>
     */
    public function bestSellers(DashboardFilters $filters, int $limit = 5): array
    {
        $rows = $this->placed($filters, $filters->start, $filters->end)
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->whereNotIn('orders.stage', ['cancelled'])
            ->whereNull('order_items.superseded_by_revision_id')
            ->selectRaw('order_items.product_id, max(order_items.product_name) as name, max(order_items.sku) as sku, sum(order_items.quantity) as quantity, coalesce(sum(order_items.line_subtotal - order_items.discount - order_items.tax_included), 0)::text as sales')
            ->groupBy('order_items.product_id')
            ->orderByDesc('quantity')
            ->limit($limit)
            ->get();
        $most = Metric::decimal($rows->first()->quantity ?? null);

        return array_values($rows
            ->map(fn ($row) => [
                'name' => (string) $row->name,
                'sku' => $row->sku === null ? null : (string) $row->sku,
                'quantity' => (int) $row->quantity,
                'sales' => Metric::money(Metric::decimal($row->sales))['formatted'],
                'bar' => self::bar(Metric::decimal($row->quantity), $most),
            ])
            ->all());
    }

    /**
     * How long a ranked row's bar is: its figure against the first row's, as a
     * percentage.
     *
     * @param  numeric-string  $figure
     * @param  numeric-string  $most
     */
    public static function bar(string $figure, string $most): ?string
    {
        return bccomp($most, '0', 2) === 1 ? bcdiv(bcmul($figure, '100', 4), $most, 1) : null;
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
                'stage_tone' => OrderStage::tryFrom((string) $row->stage)?->tone() ?? 'neutral',
                'source' => $row->source === OrderSource::ErpWholesale->value ? 'wholesale' : 'store',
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
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('orders.business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('orders.website_id', $filters->websiteId))
            ->when($from !== null, fn (Builder $q) => $q->where('orders.placed_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('orders.placed_at', '<=', $to));
    }

    /**
     * Orders in scope that first reached "delivered" inside the window, each with
     * when it did (`first_delivery.delivered_at`).
     */
    public function deliveredIn(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        $accountId = $filters->accountId;

        $firstDelivered = DB::table('order_delivery_status_history')
            ->where('new_status', 'delivered')
            // One business reads its own orders' history, not everybody's.
            ->when($accountId !== null, fn (Builder $q) => $q->whereIn('order_id', DB::table('orders')->where('business_account_id', $accountId)->select('id')))
            ->groupBy('order_id')
            ->select('order_id')
            ->selectRaw('min(changed_at) as delivered_at')
            ->when($from !== null, fn (Builder $q) => $q->havingRaw('min(changed_at) >= ?', [$from]))
            ->when($to !== null, fn (Builder $q) => $q->havingRaw('min(changed_at) <= ?', [$to]));

        return $this->placed($filters, null, null)
            ->joinSub($firstDelivered, 'first_delivery', 'first_delivery.order_id', '=', 'orders.id');
    }

    /**
     * @param  literal-string  $column
     * @return array{sales: array<string, string>, orders: array<string, int>}
     */
    protected function overTime(Builder $orders, Timeline $timeline, string $column): array
    {
        $rows = $orders
            ->selectRaw($timeline->bucket($column).' as step')
            ->selectRaw('count(*) as orders, coalesce(sum(orders.subtotal - orders.discount - orders.tax_included), 0)::text as sales')
            ->groupBy('step')
            ->get();

        return [
            'sales' => $rows->mapWithKeys(fn ($row) => [(string) $row->step => Metric::decimal($row->sales)])->all(),
            'orders' => $rows->mapWithKeys(fn ($row) => [(string) $row->step => (int) $row->orders])->all(),
        ];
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
}
