<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A partner's own business, at a glance: the same figures and definitions as
 * the admin dashboard ({@see OrderMetrics}, {@see PlatformPanels}), always
 * scoped to this one business by {@see DashboardFilters::forAccount()} and
 * linked to the partner's own screens, never the admin's.
 *
 * What a member sees follows what they may open elsewhere: sales and orders
 * need `order:view`; the wallet is everyone's in the business, as on the
 * wallet page. The area-by-area panels were taken off the partner dashboard
 * (decided 2026-12-15: "remove these from dashboard partner panel").
 *
 * A Partner's sales are what their customers bought: their own wholesale
 * purchases from Banij are left out of every figure (D79). The latest orders
 * still list them, as the orders they are.
 */
class PartnerOverview
{
    /** The figures without the Partner's own purchases. */
    protected OrderMetrics $sales;

    /** The Partner's own wholesale purchases, and nothing else. */
    protected OrderMetrics $purchases;

    public function __construct(
        protected OrderMetrics $orders,
        protected PlatformPanels $panels,
    ) {
        $this->sales = $orders->withoutPurchases();
        $this->purchases = $orders->onlyPurchases();
    }

    /**
     * @return array<string, mixed>
     */
    public function kpis(DashboardFilters $filters, bool $viewsOrders): array
    {
        $wallet = $this->panels->wallets($filters);
        $sales = $viewsOrders ? $this->sales->kpis($filters) : [];

        return array_filter([
            'sales_placed' => $sales['gmv_placed'] ?? null,
            'orders' => $sales['orders'] ?? null,
            'profit_released' => $wallet['profit_released'],
            'sales_delivered' => $sales['gmv_delivered'] ?? null,
            'average_order' => $sales['average_order'] ?? null,
            // Waiting out its 24-hour hold: "Awaiting Payment" on the wallet (D40).
            'profit_holding' => $wallet['profit_holding'],
            // What one sale earned: profit credited over the orders it was credited for.
            'profit_per_order' => $this->profitPerOrder($filters),
            // Paid out to the business in the period: the wallet page's withdrawals.
            'withdrawals_paid' => $wallet['withdrawals_paid'],
        ], fn ($value) => $value !== null);
    }

    /**
     * Profit credited in the period, on average per order it was credited for,
     * against the period before. ৳0.00 when no order was credited (owner,
     * 2026-12-18: no "not available").
     *
     * @return array<string, mixed>
     */
    protected function profitPerOrder(DashboardFilters $filters): array
    {
        $average = fn (array $credited): string => $credited['orders'] === 0
            ? '0.00'
            : bcdiv($credited['amount'], (string) $credited['orders'], 2);

        $now = $this->credited($filters, $filters->start, $filters->end);
        $then = $filters->hasComparison() ? $this->credited($filters, $filters->previousStart, $filters->previousEnd) : null;

        return Metric::money($average($now), $then === null ? null : $average($then));
    }

    /**
     * Profit credited inside a window, and the orders it was credited for (one
     * profit per order).
     *
     * @return array{amount: numeric-string, orders: int}
     */
    protected function credited(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $row = DB::table('partner_storefront_profits')
            ->where('business_account_id', $filters->accountId)
            ->whereNotNull('released_at')
            ->when($from !== null, fn ($q) => $q->where('released_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('released_at', '<=', $to))
            ->selectRaw('coalesce(sum(released_amount), 0)::text as amount, count(*) as orders')
            ->first();

        return ['amount' => Metric::decimal($row->amount ?? null), 'orders' => (int) ($row->orders ?? 0)];
    }

    /**
     * @return array<string, mixed>
     */
    public function charts(DashboardFilters $filters, bool $viewsOrders): array
    {
        return $viewsOrders
            ? ['trend' => $this->sales->trend($filters), 'stages' => $this->sales->stages($filters)]
            : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function lists(DashboardFilters $filters, bool $viewsOrders): array
    {
        if (! $viewsOrders) {
            return [];
        }

        return [
            'best_sellers' => $this->sales->bestSellers($filters),
            'recent_orders' => $this->orders->recent($filters, 8, fn (object $row) => $this->orderHref($row)),
        ];
    }

    /**
     * A wholesale-only business (D136) has no sales to show, so its overview
     * is what it bought from Banij: the same cards, charts and lists, built
     * from its wholesale orders only. Every figure is an order's, so a member
     * who may not see orders sees none.
     *
     * @return array<string, mixed>
     */
    public function wholesaleKpis(DashboardFilters $filters, bool $viewsOrders): array
    {
        if (! $viewsOrders) {
            return [];
        }

        $bought = $this->purchases->kpis($filters);
        $stages = $this->purchases->stages($filters);
        $delivered = 0;

        foreach (is_array($stages['slices']) ? $stages['slices'] : [] as $slice) {
            if (is_array($slice) && ($slice['key'] ?? null) === 'delivered') {
                $delivered = (int) $slice['value'];
            }
        }

        return [
            'purchases_placed' => $bought['gmv_placed'],
            'orders' => $bought['orders'],
            'purchases_delivered' => $bought['gmv_delivered'],
            'average_order' => $bought['average_order'],
            'units_bought' => Metric::count(
                $this->unitsBought($filters, $filters->start, $filters->end),
                $filters->hasComparison() ? $this->unitsBought($filters, $filters->previousStart, $filters->previousEnd) : null,
            ),
            // Where the orders placed in the period stand now, as on the stage chart.
            'in_progress' => Metric::count((int) $stages['awaiting_processing']),
            'on_the_way' => Metric::count((int) $stages['in_delivery']),
            'delivered_orders' => Metric::count($delivered),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function wholesaleCharts(DashboardFilters $filters, bool $viewsOrders): array
    {
        return $viewsOrders
            ? ['trend' => $this->purchases->trend($filters), 'stages' => $this->purchases->stages($filters)]
            : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function wholesaleLists(DashboardFilters $filters, bool $viewsOrders): array
    {
        if (! $viewsOrders) {
            return [];
        }

        return [
            'best_sellers' => $this->purchases->bestSellers($filters),
            'recent_orders' => $this->purchases->recent($filters, 8, fn (object $row) => $this->orderHref($row)),
        ];
    }

    /**
     * Units bought at wholesale inside a window, cancelled orders left out.
     */
    protected function unitsBought(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): int
    {
        return (int) $this->purchases->placed($filters, $from, $to)
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->where('orders.stage', '!=', 'cancelled')
            ->whereNull('order_items.superseded_by_revision_id')
            ->sum('order_items.quantity');
    }

    /**
     * The business's own websites, for the website filter.
     *
     * @return list<array{value: string, label: string}>
     */
    public function websiteOptions(BusinessAccount $account): array
    {
        return array_values(DB::table('websites')->where('websites.is_manual_channel', false)
            ->where('business_account_id', $account->id)
            ->orderBy('name')
            ->get(['public_id', 'name'])
            ->map(fn ($row) => ['value' => (string) $row->public_id, 'label' => (string) $row->name])
            ->all());
    }

    /**
     * Where a partner opens one of their orders: the store order, the wholesale
     * order, or the list for anything else.
     */
    protected function orderHref(object $row): string
    {
        $values = get_object_vars($row);
        $publicId = (string) ($values['public_id'] ?? '');

        return match ((string) ($values['source'] ?? '')) {
            OrderSource::Website->value => route('store-orders.show', $publicId),
            OrderSource::ErpWholesale->value => route('wholesale.orders.show', $publicId),
            default => route('orders.index'),
        };
    }

    public function generatedAt(): string
    {
        return CarbonImmutable::now()->toIso8601String();
    }
}
