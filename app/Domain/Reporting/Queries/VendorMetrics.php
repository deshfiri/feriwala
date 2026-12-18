<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use App\Domain\Reporting\Performance;
use App\Domain\Reporting\Timeline;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\ListingStatus;
use App\Domain\Supplier\Enums\OfferStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplyMode;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A Vendor's own sales, from the claims Banij owes them ({@see SupplierPayable}):
 * one for every order line given to them, at their own rate.
 *
 *   Sales          Everything given to the Vendor in the period, at their rate, by
 *                  when it was. A cancelled claim is left out: a line moved to
 *                  another source cancels one and raises another.
 *   Delivered      The same by the day it was delivered, less what came back.
 *   Net earnings   Delivered, less the COD fees Banij charged on it. What the goods
 *                  cost the Vendor is theirs alone, so this is not their profit.
 *   Orders, units  Counted over the same rows as sales.
 *
 * Scoped by this Vendor's own `supplier_id` and nothing else (§31.3). Never the
 * platform's rate, its margin, or who bought.
 */
class VendorMetrics
{
    /**
     * @return array{granularity: string, measures: list<array<string, mixed>>}
     */
    public function performance(Supplier $supplier, DashboardFilters $filters): array
    {
        $timeline = Timeline::for($filters, $this->firstSaleAt($supplier));
        $before = $timeline->before($filters);

        $now = $this->overTime($supplier, $timeline, $filters->start, $filters->end);
        $then = $before === null ? null : $this->overTime($supplier, $timeline, $filters->previousStart, $filters->previousEnd);

        $words = fn (string $key) => [__("supplier.dashboard.metrics.{$key}"), __("supplier.dashboard.metrics.{$key}_hint")];

        return (new Performance($timeline, $before))
            ->money('sales', ...$words('sales'), now: $now['sales'], then: $then['sales'] ?? null)
            ->money('delivered', ...$words('delivered'), now: $now['delivered'], then: $then['delivered'] ?? null)
            ->money('earnings', ...$words('earnings'), now: $now['earnings'], then: $then['earnings'] ?? null)
            ->count('orders', ...$words('orders'), now: $now['orders'], then: $then['orders'] ?? null,
                total: $this->orders($supplier, $filters->start, $filters->end),
                totalBefore: $then === null ? null : $this->orders($supplier, $filters->previousStart, $filters->previousEnd))
            ->count('units', ...$words('units'), now: $now['units'], then: $then['units'] ?? null)
            ->toArray();
    }

    /**
     * Today, this month against last, and what is ready to be paid: the same
     * whatever period the page is showing.
     *
     * @return array<string, mixed>
     */
    public function today(Supplier $supplier, DashboardFilters $filters): array
    {
        $today = $filters->over('today');
        $month = $filters->over('this_month');

        $sales = fn (?CarbonImmutable $from, ?CarbonImmutable $to) => $this->totals($supplier, $from, $to);
        [$now, $then] = [$sales($today->start, $today->end), $sales($today->previousStart, $today->previousEnd)];
        [$thisMonth, $lastMonth] = [$sales($month->start, $month->end), $sales($month->previousStart, $month->previousEnd)];

        $ready = $this->claims($supplier)->where('claims.status', PayableStatus::Eligible->value)
            ->selectRaw('count(*) as claims, coalesce(sum(claims.gross_amount), 0)::text as amount')->first();

        return [
            'sales' => Metric::money($now['sales'], $then['sales']),
            'orders' => Metric::count($now['orders'], $then['orders']),
            'month' => Metric::money($thisMonth['sales'], $lastMonth['sales']),
            'ready' => [...Metric::money(Metric::decimal($ready->amount ?? null)), 'count' => (int) ($ready->claims ?? 0)],
        ];
    }

    /**
     * Where every taka the Vendor is owed stands now, from sent to paid.
     *
     * @return array{stages: list<array<string, mixed>>, total: int, paid: array<string, mixed>, fees: array<string, mixed>}
     */
    public function payouts(Supplier $supplier, DashboardFilters $filters): array
    {
        $rows = $this->claims($supplier)
            ->selectRaw('claims.status, count(*) as claims, coalesce(sum('.self::NET.'), 0)::numeric(19,2)::text as amount')
            ->groupBy('claims.status')
            ->get()
            ->keyBy('status');

        $one = function (PayableStatus $status, string $tone) use ($rows): array {
            $row = $rows->get($status->value);

            return [
                'key' => $status->value,
                'label' => $status->label(),
                'tone' => $tone,
                'count' => (int) ($row->claims ?? 0),
                'value' => (int) bcdiv(Metric::decimal($row->amount ?? null), '1', 0),
                'formatted' => Metric::money(Metric::decimal($row->amount ?? null))['formatted'],
                'href' => route('supplier.payables.index', ['status' => $status->value]),
            ];
        };

        // Each in a tone of its own: "ready" and "paid" lie side by side in one bar.
        $stages = [
            $one(PayableStatus::Pending, 'info'),
            $one(PayableStatus::Eligible, 'brand'),
            $one(PayableStatus::OnHold, 'warning'),
            $one(PayableStatus::Settled, 'success'),
        ];

        return [
            'stages' => $stages,
            'total' => array_sum(array_column($stages, 'count')),
            'paid' => Metric::money(Metric::decimal($this->claims($supplier)
                ->whereNotNull('claims.settled_at')
                ->when($filters->start !== null, fn (Builder $q) => $q->where('claims.settled_at', '>=', $filters->start))
                ->where('claims.settled_at', '<=', $filters->end)
                ->selectRaw('coalesce(sum('.self::NET.'), 0)::numeric(19,2)::text as total')
                ->value('total'))),
            'fees' => Metric::money(Metric::decimal($this->fees($supplier, $filters->start, $filters->end)
                ->selectRaw('coalesce(sum(fee_amount), 0)::text as total')
                ->value('total'))),
        ];
    }

    /**
     * What the Vendor has to act on now; nothing at all when nothing waits.
     *
     * @return list<array{key: string, label: string, value: int, href: string, tone: string}>
     */
    public function attention(Supplier $supplier): array
    {
        $listings = DB::table('supplier_product_listings')->where('supplier_id', $supplier->id)
            ->where('status', ListingStatus::CorrectionRequired->value)->count();

        $offers = DB::table('supplier_offers as offers')->where('offers.supplier_id', $supplier->id)
            ->where('offers.status', OfferStatus::Active->value);

        $confirm = (clone $offers)
            ->join('supplier_fulfilment_commitments as commitments', 'commitments.supplier_offer_id', '=', 'offers.id')
            ->where('commitments.status', FulfilmentCommitmentStatus::AwaitingConfirmation->value)
            ->count();

        $empty = (clone $offers)
            ->leftJoin('supplier_offer_stock as stock', 'stock.supplier_offer_id', '=', 'offers.id')
            // Made to order keeps no shelf, so it cannot run out of one.
            ->where('offers.supply_mode', SupplyMode::ReadyStock->value)
            ->whereRaw('coalesce(stock.quantity, 0) = 0')
            ->count();

        $held = $this->claims($supplier)->where('claims.status', PayableStatus::OnHold->value)->count();

        $row = fn (string $key, int $value, string $href, string $tone) => [
            'key' => $key,
            'label' => __('supplier.dashboard.attention.'.$key),
            'value' => $value,
            'href' => $href,
            'tone' => $tone,
        ];

        return array_values(array_filter([
            $row('confirm', $confirm, route('supplier.fulfilment.index'), 'warning'),
            $row('out_of_stock', $empty, route('supplier.stock.index'), 'danger'),
            $row('corrections', $listings, route('supplier.listings.index'), 'warning'),
            $row('on_hold', $held, route('supplier.payables.index', ['status' => PayableStatus::OnHold->value]), 'info'),
        ], fn (array $one) => $one['value'] > 0));
    }

    /**
     * @return list<array{name: string, sku: string|null, quantity: int, sales: string, bar: string|null}>
     */
    public function bestSellers(Supplier $supplier, DashboardFilters $filters, int $limit = 5): array
    {
        $rows = $this->sold($supplier, $filters->start, $filters->end)
            ->join('order_items', 'order_items.id', '=', 'claims.order_item_id')
            ->selectRaw('order_items.product_id, max(order_items.product_name) as name, max(order_items.sku) as sku, sum(claims.quantity) as quantity, coalesce(sum(claims.gross_amount), 0)::text as sales')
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
                'bar' => OrderMetrics::bar(Metric::decimal($row->quantity), $most),
            ])
            ->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(Supplier $supplier, int $limit = 6): array
    {
        return array_values($this->claims($supplier)
            ->join('orders', 'orders.id', '=', 'claims.order_id')
            ->join('order_items', 'order_items.id', '=', 'claims.order_item_id')
            ->orderByDesc('claims.created_at')
            ->orderByDesc('claims.id')
            ->limit($limit)
            ->get(['claims.public_id', 'claims.quantity', 'claims.gross_amount', 'claims.status', 'claims.created_at', 'orders.reference', 'order_items.product_name'])
            ->map(function ($row): array {
                $status = PayableStatus::from((string) $row->status);

                return [
                    'id' => (string) $row->public_id,
                    'reference' => (string) $row->reference,
                    'product' => (string) $row->product_name,
                    'quantity' => (int) $row->quantity,
                    'total' => Metric::money(Metric::decimal($row->gross_amount))['formatted'],
                    'stage' => $status->label(),
                    'stage_tone' => $status->tone(),
                    'placed_at' => CarbonImmutable::parse((string) $row->created_at)->toIso8601String(),
                    'href' => route('supplier.payables.show', (string) $row->public_id),
                ];
            })
            ->all());
    }

    /** What a claim still stands at once what came back is taken off. */
    protected const NET = 'claims.gross_amount - coalesce((select sum(reversals.amount) from supplier_payable_reversals as reversals where reversals.supplier_payable_id = claims.id), 0)';

    /**
     * @return array{sales: array<string, string>, delivered: array<string, string>, earnings: array<string, string>, orders: array<string, int>, units: array<string, int>}
     */
    protected function overTime(Supplier $supplier, Timeline $timeline, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $sold = $this->sold($supplier, $from, $to)
            ->selectRaw($timeline->bucket('claims.created_at').' as step')
            ->selectRaw('coalesce(sum(claims.gross_amount), 0)::text as sales, count(distinct claims.order_id) as orders, sum(claims.quantity) as units')
            ->groupBy('step')
            ->get();

        $delivered = $this->claims($supplier)
            ->where('claims.status', '!=', PayableStatus::Cancelled->value)
            ->whereNotNull('claims.delivered_at')
            ->when($from !== null, fn (Builder $q) => $q->where('claims.delivered_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('claims.delivered_at', '<=', $to))
            ->selectRaw($timeline->bucket('claims.delivered_at').' as step')
            ->selectRaw('coalesce(sum('.self::NET.'), 0)::numeric(19,2)::text as amount')
            ->groupBy('step')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->step => Metric::decimal($row->amount)])
            ->all();

        $fees = $this->fees($supplier, $from, $to)
            ->selectRaw($timeline->bucket('created_at').' as step')
            ->selectRaw('(-coalesce(sum(fee_amount), 0))::text as amount')
            ->groupBy('step')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->step => Metric::decimal($row->amount)])
            ->all();

        return [
            'sales' => $sold->mapWithKeys(fn ($row) => [(string) $row->step => Metric::decimal($row->sales)])->all(),
            'delivered' => $delivered,
            'earnings' => BanijRevenueMetrics::together([$delivered, $fees]),
            'orders' => $sold->mapWithKeys(fn ($row) => [(string) $row->step => (int) $row->orders])->all(),
            'units' => $sold->mapWithKeys(fn ($row) => [(string) $row->step => (int) $row->units])->all(),
        ];
    }

    /**
     * @return array{sales: numeric-string, orders: int}
     */
    protected function totals(Supplier $supplier, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $row = $this->sold($supplier, $from, $to)
            ->selectRaw('coalesce(sum(claims.gross_amount), 0)::text as sales, count(distinct claims.order_id) as orders')
            ->first();

        return ['sales' => Metric::decimal($row->sales ?? null), 'orders' => (int) ($row->orders ?? 0)];
    }

    /** An order given to the Vendor on two days is one order. */
    protected function orders(Supplier $supplier, ?CarbonImmutable $from, ?CarbonImmutable $to): int
    {
        return $this->sold($supplier, $from, $to)->distinct()->count('claims.order_id');
    }

    protected function firstSaleAt(Supplier $supplier): ?CarbonImmutable
    {
        $first = $this->sold($supplier, null, null)->min('claims.created_at');

        return $first === null ? null : CarbonImmutable::parse((string) $first);
    }

    protected function sold(Supplier $supplier, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        return $this->claims($supplier)
            ->where('claims.status', '!=', PayableStatus::Cancelled->value)
            ->when($from !== null, fn (Builder $q) => $q->where('claims.created_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('claims.created_at', '<=', $to));
    }

    protected function claims(Supplier $supplier): Builder
    {
        return DB::table('supplier_payables as claims')
            ->where('claims.supplier_id', $supplier->id)
            ->where('claims.currency_code', 'BDT');
    }

    protected function fees(Supplier $supplier, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        return DB::table('delivery_success_fees')
            ->where('supplier_id', $supplier->id)
            ->where('currency_code', 'BDT')
            ->when($from !== null, fn (Builder $q) => $q->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('created_at', '<=', $to));
    }
}
