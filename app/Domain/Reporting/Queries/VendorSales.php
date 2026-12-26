<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use App\Domain\Supplier\Enums\PayableEarningRule;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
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
 *   Earnings   What the Vendor earned in the period, less the fees Banij charged
 *              in it: a claim made since D131 release 3 counts on the day Banij
 *              approved the goods, net of the units not approved; an older one
 *              on the day it was delivered, as before. What the goods cost the
 *              Vendor is theirs alone, so this is not their profit.
 *
 * Scoped by this Vendor's own `supplier_id` and nothing else (§31.3). Never the
 * platform's rate, its margin, or who bought.
 */
class VendorSales
{
    /** What a claim still stands at once what came back is taken off. */
    protected const NET = 'claims.gross_amount - coalesce((select sum(reversals.amount) from supplier_payable_reversals as reversals where reversals.supplier_payable_id = claims.id), 0)';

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
            ->selectRaw('coalesce(sum('.self::NET.'), 0)::numeric(19,2)::text as amount')
            ->value('amount'));

        // Paid on Banij's approval of the goods (D131): earned the day it was approved.
        $approved = Metric::decimal($this->claims($supplier)
            ->where('claims.earning_rule', PayableEarningRule::GoodsApproval->value)
            ->whereNotNull('claims.eligible_at')
            ->when($from !== null, fn (Builder $q) => $q->where('claims.eligible_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('claims.eligible_at', '<=', $to))
            ->selectRaw('coalesce(sum('.self::NET.'), 0)::numeric(19,2)::text as amount')
            ->value('amount'));

        $deliveredOnOldRule = Metric::decimal($this->claims($supplier)
            ->where('claims.earning_rule', PayableEarningRule::DeliveryAndPayment->value)
            ->whereNotNull('claims.delivered_at')
            ->when($from !== null, fn (Builder $q) => $q->where('claims.delivered_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('claims.delivered_at', '<=', $to))
            ->selectRaw('coalesce(sum('.self::NET.'), 0)::numeric(19,2)::text as amount')
            ->value('amount'));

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

    /** This Vendor's claims in Taka, a cancelled one never among them. */
    protected function claims(Supplier $supplier): Builder
    {
        return DB::table('supplier_payables as claims')
            ->where('claims.supplier_id', $supplier->id)
            ->where('claims.currency_code', 'BDT')
            ->where('claims.status', '!=', PayableStatus::Cancelled->value);
    }
}
