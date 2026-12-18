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

    public function __construct(
        protected OrderMetrics $orders,
        protected PlatformPanels $panels,
    ) {
        $this->sales = $orders->withoutPurchases();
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
            'customers' => $viewsOrders ? Metric::count($this->panels->customers($filters)['registered']) : null,
            'live_websites' => Metric::count($this->panels->websites($filters)['live']),
        ], fn ($value) => $value !== null);
    }

    /**
     * Today so far against yesterday by this time, whatever period the
     * overview shows: the same figures and the same permission as there.
     *
     * @return array<string, mixed>
     */
    public function today(BusinessAccount $account, bool $viewsOrders): array
    {
        $today = DashboardFilters::today($account);
        $sales = $viewsOrders ? $this->sales->kpis($today) : [];

        return array_filter([
            'sales_placed' => $sales['gmv_placed'] ?? null,
            'orders' => $sales['orders'] ?? null,
            'profit_released' => Metric::money(
                $this->panels->profitReleased($today, $today->start, $today->end),
                $this->panels->profitReleased($today, $today->previousStart, $today->previousEnd),
            ),
            'sales_delivered' => $sales['gmv_delivered'] ?? null,
        ], fn ($value) => $value !== null);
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
     * The business's own websites, for the website filter.
     *
     * @return list<array{value: string, label: string}>
     */
    public function websiteOptions(BusinessAccount $account): array
    {
        return array_values(DB::table('websites')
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
