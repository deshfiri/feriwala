<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use App\Domain\Reporting\Timeline;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a Partner made on their Storefront sales, read from each order's own
 * settlement ({@see PartnerStorefrontProfit}) and never worked out again here.
 *
 *   Profit      What the sale earned after product cost, delivery, COD and
 *               payment fees and tax ({@see StorefrontProfitCalculator}), by
 *               the day the order was delivered. Once credited it is what
 *               reached the wallet and stayed: credits and top-ups, less what a
 *               return took back. Until then it is what the settlement stands at.
 *   Left out    Orders not delivered yet, cancelled ones, those waiting for a
 *               person to decide (an unproven cost, a mismatched collection),
 *               and a partial delivery nobody has counted (D74).
 *
 * A Partner's own units were paid for when they were bought, so the sale is not
 * charged their cost again (formula 4). That cost is told beside the profit.
 */
class PartnerProfitMetrics
{
    /** What one settled order stands at. */
    protected const NET = 'case when profits.wallet_transaction_id is not null then profits.released_amount + profits.topped_up_amount + profits.legacy_credited_amount - profits.reversed_amount else profits.profit_amount end';

    protected const GOODS = "coalesce((profits.breakdown->>'net_product_selling')::numeric, profits.selling_amount, 0)";

    protected const OWN_STOCK = "coalesce((profits.breakdown->>'prepaid_cost')::numeric, 0)";

    /**
     * @return array<string, string>
     */
    public function overTime(DashboardFilters $filters, Timeline $timeline, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        return $this->earned($filters, $from, $to)
            ->selectRaw($timeline->bucket('profits.delivered_at').' as step')
            ->selectRaw('coalesce(sum('.self::NET.'), 0)::numeric(19,2)::text as profit')
            ->groupBy('step')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->step => Metric::decimal($row->profit)])
            ->all();
    }

    /**
     * From what the goods sold for to what was kept. The fees are the difference,
     * so the lines always add up to the profit.
     *
     * @return array<string, mixed>
     */
    public function breakdown(DashboardFilters $filters): array
    {
        $row = $this->earned($filters, $filters->start, $filters->end)
            ->selectRaw('count(*) as orders')
            ->selectRaw('coalesce(sum('.self::GOODS.'), 0)::numeric(19,2)::text as goods')
            ->selectRaw('coalesce(sum(profits.cost_amount), 0)::numeric(19,2)::text as cost')
            ->selectRaw('coalesce(sum('.self::OWN_STOCK.'), 0)::numeric(19,2)::text as own_stock')
            ->selectRaw('coalesce(sum('.self::NET.'), 0)::numeric(19,2)::text as profit')
            ->first();

        $goods = Metric::decimal($row->goods ?? null);
        $cost = Metric::decimal($row->cost ?? null);
        $profit = Metric::decimal($row->profit ?? null);
        $ownStock = Metric::decimal($row->own_stock ?? null);

        return [
            'orders' => (int) ($row->orders ?? 0),
            'sales' => $this->part($goods, $goods),
            'cost' => $this->part($cost, $goods),
            'fees' => $this->part(bcsub(bcsub($goods, $cost, 2), $profit, 2), $goods),
            'profit' => $this->part($profit, $goods),
            'own_stock' => bccomp($ownStock, '0', 2) === 1 ? Metric::money($ownStock) : null,
        ];
    }

    /**
     * Profit credited to the wallet in the period, whenever it was earned.
     *
     * @return array<string, mixed>
     */
    public function credited(DashboardFilters $filters): array
    {
        return Metric::money(Metric::decimal($this->scoped($filters)
            ->whereNotNull('profits.released_at')
            ->when($filters->start !== null, fn (Builder $q) => $q->where('profits.released_at', '>=', $filters->start))
            ->where('profits.released_at', '<=', $filters->end)
            ->selectRaw('coalesce(sum(profits.released_amount), 0)::text as total')
            ->value('total')));
    }

    /**
     * Profit in the hold after delivery, and when the next of it is credited.
     *
     * @return array<string, mixed>
     */
    public function onItsWay(DashboardFilters $filters): array
    {
        $row = $this->scoped($filters)
            ->where('profits.status', StorefrontProfitStatus::Holding->value)
            // A loss waiting out the same hold is charged, not paid (D72).
            ->where('profits.profit_amount', '>', 0)
            ->selectRaw('count(*) as orders, coalesce(sum(profits.profit_amount - profits.legacy_credited_amount), 0)::text as amount, min(profits.release_at) as next')
            ->first();

        $next = $row->next ?? null;

        return [
            ...Metric::money(Metric::decimal($row->amount ?? null)),
            'orders' => (int) ($row->orders ?? 0),
            'next_at' => $next === null ? null : CarbonImmutable::parse((string) $next)->toIso8601String(),
        ];
    }

    protected function earned(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        return $this->scoped($filters)
            ->whereNotNull('profits.delivered_at')
            ->whereNotNull('profits.profit_amount')
            ->whereNotIn('profits.status', [StorefrontProfitStatus::Cancelled->value, StorefrontProfitStatus::ReviewRequired->value])
            ->where(fn (Builder $q) => $q->whereNull('profits.status_reason')->orWhere('profits.status_reason', '!=', 'kept_not_recorded'))
            ->when($from !== null, fn (Builder $q) => $q->where('profits.delivered_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('profits.delivered_at', '<=', $to));
    }

    protected function scoped(DashboardFilters $filters): Builder
    {
        return DB::table('partner_storefront_profits as profits')
            ->where('profits.currency_code', 'BDT')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('profits.business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q
                ->join('orders', 'orders.id', '=', 'profits.order_id')
                ->where('orders.website_id', $filters->websiteId));
    }

    /**
     * An amount, and how much of what was sold it is.
     *
     * @param  numeric-string  $amount
     * @param  numeric-string  $of
     * @return array<string, mixed>
     */
    protected function part(string $amount, string $of): array
    {
        return [
            ...Metric::money($amount),
            'share' => bccomp($of, '0', 2) === 1 ? bcdiv(bcmul($amount, '100', 4), $of, 1) : null,
        ];
    }
}
