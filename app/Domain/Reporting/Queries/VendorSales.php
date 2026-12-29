<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use App\Domain\Supplier\Enums\PayableEarningRule;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A Vendor's own sales, from the claims Banij owes them ({@see SupplierPayable}):
 * one for every order line given to them, at their own rate.
 *
 *   Sales      Everything given to the Vendor in the period, at their rate, by
 *              when it was. A cancelled claim is left out: a line moved to
 *              another source cancels one and raises another.
 *   Orders     The orders those lines belong to; two lines of one order are one.
 *   Delivered  The same claims by the day they were delivered, less what came back.
 *   Earnings   What the Vendor earned in the period, after what Banij keeps of
 *              it: a claim made since D131 release 3 counts on the day Banij
 *              approved the goods, net of the units not approved; an older one
 *              on the day it was delivered, as before. The Platform fee (D140)
 *              comes off the claim it is on, whichever day it is taken; the COD
 *              fee it replaced comes off the day it was charged. What the goods
 *              cost the Vendor is theirs alone, so this is not their profit.
 *
 * Scoped by this Vendor's own `supplier_id` and nothing else (§31.3). Never the
 * platform's rate, its margin, or who bought.
 */
class VendorSales
{
    public function __construct(protected SupplierPayableBreakdowns $breakdowns) {}

    /**
     * @return array{sales: array<string, mixed>, orders: array<string, mixed>, delivered: array<string, mixed>, earnings: array<string, mixed>}
     */
    public function kpis(Supplier $supplier, DashboardFilters $filters): array
    {
        $now = $this->totals($supplier, $filters->start, $filters->end);
        $then = $filters->hasComparison() ? $this->totals($supplier, $filters->previousStart, $filters->previousEnd) : null;

        return [
            'sales' => Metric::money($now['sales'], $then['sales'] ?? null),
            'orders' => Metric::count($now['orders'], $then['orders'] ?? null),
            'delivered' => Metric::money($now['delivered'], $then['delivered'] ?? null),
            'earnings' => Metric::money($now['earnings'], $then['earnings'] ?? null),
        ];
    }

    /**
     * @return array{sales: string, orders: int, delivered: string, earnings: string}
     */
    protected function totals(Supplier $supplier, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $sold = $this->claims($supplier)
            ->when($from !== null, fn (Builder $q) => $q->where('claims.created_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('claims.created_at', '<=', $to))
            ->selectRaw('coalesce(sum(claims.gross_amount), 0)::text as sales, count(distinct claims.order_id) as orders')
            ->first();

        $delivered = Metric::decimal($this->claims($supplier)
            ->whereNotNull('claims.delivered_at')
            ->when($from !== null, fn (Builder $q) => $q->where('claims.delivered_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('claims.delivered_at', '<=', $to))
            ->selectRaw('coalesce(sum('.SupplierPayableBreakdowns::standingSql('claims').'), 0)::numeric(19,2)::text as amount')
            ->value('amount'));

        // Paid on Banij's approval of the goods (D131): earned the day it was approved.
        $approved = Metric::decimal($this->claims($supplier)
            ->where('claims.earning_rule', PayableEarningRule::GoodsApproval->value)
            ->whereNotNull('claims.eligible_at')
            ->when($from !== null, fn (Builder $q) => $q->where('claims.eligible_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('claims.eligible_at', '<=', $to))
            ->selectRaw('coalesce(sum('.SupplierPayableBreakdowns::netSql('claims').'), 0)::numeric(19,2)::text as amount', [$this->breakdowns->rateInForce()])
            ->value('amount'));

        $deliveredOnOldRule = Metric::decimal($this->claims($supplier)
            ->where('claims.earning_rule', PayableEarningRule::DeliveryAndPayment->value)
            ->whereNotNull('claims.delivered_at')
            ->when($from !== null, fn (Builder $q) => $q->where('claims.delivered_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('claims.delivered_at', '<=', $to))
            ->selectRaw('coalesce(sum('.SupplierPayableBreakdowns::netSql('claims').'), 0)::numeric(19,2)::text as amount', [$this->breakdowns->rateInForce()])
            ->value('amount'));

        // The COD fee, charged until the Platform fee replaced it.
        $fees = Metric::decimal(DB::table('delivery_success_fees')
            ->where('supplier_id', $supplier->id)
            ->where('currency_code', 'BDT')
            ->when($from !== null, fn (Builder $q) => $q->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('created_at', '<=', $to))
            ->selectRaw('coalesce(sum(fee_amount), 0)::text as total')
            ->value('total'));

        return [
            'sales' => Metric::decimal($sold->sales ?? null),
            'orders' => (int) ($sold->orders ?? 0),
            'delivered' => $delivered,
            'earnings' => bcsub(bcadd($deliveredOnOldRule, $approved, 2), $fees, 2),
        ];
    }

    /**
     * What came in and what was earned, per day, week or month of the period,
     * every bucket present, as the Partner dashboard charts its sales (owner,
     * 2026-12-26). "Given" is everything given to the Vendor by the day it was
     * given; "earned" is a claim on the day it was earned (approved, or
     * delivered on the old rule), net of what was not approved or came back, and
     * after the Platform fee and the COD fee it replaced.
     *
     * @return array{granularity: string, series: list<array<string, mixed>>, orders: list<array<string, mixed>>, ticks: list<array{value: int, label: string}>}
     */
    public function trend(Supplier $supplier, DashboardFilters $filters): array
    {
        $unit = $filters->granularity();
        $start = $filters->start ?? CarbonImmutable::parse((string) ($this->claims($supplier)->min('claims.created_at') ?? $filters->end));
        $givenBucket = match ($unit) {
            'week' => "date_trunc('week', claims.created_at) as bucket",
            'month' => "date_trunc('month', claims.created_at) as bucket",
            default => "date_trunc('day', claims.created_at) as bucket",
        };
        $earnedBucket = match ($unit) {
            'week' => "date_trunc('week', case when claims.earning_rule = 'goods_approval' then claims.eligible_at else claims.delivered_at end) as bucket",
            'month' => "date_trunc('month', case when claims.earning_rule = 'goods_approval' then claims.eligible_at else claims.delivered_at end) as bucket",
            default => "date_trunc('day', case when claims.earning_rule = 'goods_approval' then claims.eligible_at else claims.delivered_at end) as bucket",
        };

        $given = $this->claims($supplier)
            ->where('claims.created_at', '>=', $start)
            ->where('claims.created_at', '<=', $filters->end)
            ->selectRaw($givenBucket)
            ->selectRaw('coalesce(sum(claims.gross_amount), 0)::text as amount, count(distinct coalesce(claims.order_id, -claims.id)) as orders')
            ->groupBy('bucket')
            ->get()
            ->keyBy(fn ($row) => CarbonImmutable::parse((string) $row->bucket)->toDateString());

        $earned = $this->claims($supplier)
            ->whereRaw("(case when claims.earning_rule = 'goods_approval' then claims.eligible_at else claims.delivered_at end) is not null")
            ->whereRaw("(case when claims.earning_rule = 'goods_approval' then claims.eligible_at else claims.delivered_at end) >= ?", [$start])
            ->whereRaw("(case when claims.earning_rule = 'goods_approval' then claims.eligible_at else claims.delivered_at end) <= ?", [$filters->end])
            ->selectRaw($earnedBucket)
            ->selectRaw('coalesce(sum('.SupplierPayableBreakdowns::netSql('claims').'), 0)::numeric(19,2)::text as amount', [$this->breakdowns->rateInForce()])
            ->groupBy('bucket')
            ->get()
            ->keyBy(fn ($row) => CarbonImmutable::parse((string) $row->bucket)->toDateString());

        // The COD fee, off the day it was charged, as it comes off the earnings above the chart.
        $feeBucket = match ($unit) {
            'week' => "date_trunc('week', created_at) as bucket",
            'month' => "date_trunc('month', created_at) as bucket",
            default => "date_trunc('day', created_at) as bucket",
        };
        $fees = DB::table('delivery_success_fees')
            ->where('supplier_id', $supplier->id)
            ->where('currency_code', 'BDT')
            ->where('created_at', '>=', $start)
            ->where('created_at', '<=', $filters->end)
            ->selectRaw($feeBucket)
            ->selectRaw('sum(fee_amount)::text as amount')
            ->groupBy('bucket')
            ->get()
            ->keyBy(fn ($row) => CarbonImmutable::parse((string) $row->bucket)->toDateString());

        $givenPoints = [];
        $earnedPoints = [];
        $orderPoints = [];
        $peak = '0.00';
        $cursor = match ($unit) {
            'week' => $start->startOfWeek(),
            'month' => $start->startOfMonth(),
            default => $start->startOfDay(),
        };

        while ($cursor->lessThanOrEqualTo($filters->end)) {
            $key = $cursor->toDateString();
            $in = Metric::decimal($given->get($key)->amount ?? null);
            $out = bcsub(Metric::decimal($earned->get($key)->amount ?? null), Metric::decimal($fees->get($key)->amount ?? null), 2);
            $orders = (int) ($given->get($key)->orders ?? 0);
            $label = $unit === 'month' ? $cursor->translatedFormat('M Y') : $cursor->translatedFormat('j M');

            $givenPoints[] = ['label' => $label, 'value' => (int) bcdiv($in, '1', 0), 'formatted' => Metric::money($in)['formatted']];
            $earnedPoints[] = ['label' => $label, 'value' => (int) bcdiv($out, '1', 0), 'formatted' => Metric::money($out)['formatted']];
            $orderPoints[] = ['label' => $label, 'value' => $orders, 'formatted' => number_format($orders)];
            $peak = bccomp($in, $peak, 2) > 0 ? $in : $peak;
            $peak = bccomp($out, $peak, 2) > 0 ? $out : $peak;

            $cursor = match ($unit) {
                'week' => $cursor->addWeek(),
                'month' => $cursor->addMonth(),
                default => $cursor->addDay(),
            };
        }

        $top = max(1, (int) bcdiv($peak, '1', 0));
        $raw = (int) ceil($top / 4);
        $magnitude = 10 ** max(0, strlen((string) $raw) - 2);
        $step = (int) (ceil($raw / $magnitude) * $magnitude);

        return [
            'granularity' => $unit,
            'series' => [
                ['key' => 'given', 'label' => __('supplier.dashboard.charts.given'), 'tone' => 1, 'points' => $givenPoints],
                ['key' => 'earned', 'label' => __('supplier.dashboard.charts.earned'), 'tone' => 2, 'points' => $earnedPoints],
            ],
            'orders' => [
                ['key' => 'orders', 'label' => __('supplier.dashboard.charts.orders'), 'tone' => 3, 'points' => $orderPoints],
            ],
            'ticks' => array_map(fn (int $index) => [
                'value' => $step * $index,
                'label' => Metric::money((string) ($step * $index))['formatted'],
            ], range(0, 4)),
        ];
    }

    /**
     * The Vendor's best-selling products in the period: units given to them,
     * and what those units are worth at their rate.
     *
     * @return list<array{name: string, quantity: int, amount: string}>
     */
    public function bestSellers(Supplier $supplier, DashboardFilters $filters, int $limit = 5): array
    {
        return array_values($this->claims($supplier)
            ->join('supplier_offers as offers', 'offers.id', '=', 'claims.supplier_offer_id')
            ->join('products', 'products.id', '=', 'offers.product_id')
            ->when($filters->start !== null, fn (Builder $q) => $q->where('claims.created_at', '>=', $filters->start))
            ->where('claims.created_at', '<=', $filters->end)
            ->selectRaw('offers.product_id, max(products.name) as name, sum(claims.quantity) as quantity, coalesce(sum(claims.gross_amount), 0)::text as amount')
            ->groupBy('offers.product_id')
            ->orderByDesc('quantity')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'name' => (string) $row->name,
                'quantity' => (int) $row->quantity,
                'amount' => Metric::money(Metric::decimal($row->amount))['formatted'],
            ])
            ->all());
    }

    /** This Vendor's claims in Taka, a cancelled one never among them. */
    protected function claims(Supplier $supplier): Builder
    {
        return DB::table('supplier_payables as claims')
            ->where('claims.supplier_id', $supplier->id)
            ->where('claims.currency_code', 'BDT')
            ->where('claims.status', '!=', PayableStatus::Cancelled->value);
    }
}
