<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Performance;
use App\Domain\Reporting\Timeline;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A partner's own business, at a glance: the admin dashboard's own definitions
 * ({@see OrderMetrics}, {@see PartnerProfitMetrics}), always scoped to this one
 * business by {@see DashboardFilters::forAccount()} and linked to the partner's
 * own screens, never the admin's.
 *
 * Sales are what the business sold. What it bought from Banij wholesale is a cost
 * and is told apart, never added to them (2026-12-18: until then a purchase of
 * stock read as a sale).
 *
 * What a member sees follows what they may open elsewhere: sales and orders
 * need `order:view`; profit and the wallet are everyone's in the business, as on
 * the wallet page. The area-by-area panels were taken off the partner dashboard
 * (decided 2026-12-15: "remove these from dashboard partner panel").
 */
class PartnerOverview
{
    protected OrderMetrics $sales;

    public function __construct(
        protected OrderMetrics $orders,
        protected PartnerProfitMetrics $profits,
    ) {
        $this->sales = $orders->withoutPurchases();
    }

    /**
     * The headline figures the mobile app shows.
     *
     * @return array<string, mixed>
     */
    public function kpis(DashboardFilters $filters, bool $viewsOrders): array
    {
        $sales = $viewsOrders ? $this->sales->kpis($filters) : [];

        return array_filter([
            'sales_placed' => $sales['gmv_placed'] ?? null,
            'orders' => $sales['orders'] ?? null,
            'profit_released' => $this->profits->credited($filters),
        ], fn ($value) => $value !== null);
    }

    /**
     * Today, this month against last, and the profit on its way: the same
     * whatever period the page is showing.
     *
     * @return array<string, mixed>
     */
    public function today(DashboardFilters $filters, bool $viewsOrders): array
    {
        $today = $viewsOrders ? $this->sales->placedKpis($filters->over('today')) : [];

        return array_filter([
            'sales' => $today['gmv_placed'] ?? null,
            'orders' => $today['orders'] ?? null,
            'month' => $viewsOrders ? $this->sales->placedKpis($filters->over('this_month'))['gmv_placed'] : null,
            'profit_on_its_way' => $this->profits->onItsWay($filters),
        ], fn ($value) => $value !== null);
    }

    /**
     * Sales, what was delivered of them, the profit and the orders, over time.
     *
     * @return array{granularity: string, measures: list<array<string, mixed>>}
     */
    public function performance(DashboardFilters $filters, bool $viewsOrders): array
    {
        $timeline = Timeline::for($filters, $this->sales->firstPlacedAt($filters));
        $before = $timeline->before($filters);
        $both = fn (callable $read): array => [
            $read($filters->start, $filters->end),
            $before === null ? null : $read($filters->previousStart, $filters->previousEnd),
        ];
        $words = fn (string $key) => [__("dashboard.partner.metrics.{$key}"), __("dashboard.partner.metrics.{$key}_hint")];

        $performance = new Performance($timeline, $before);

        if ($viewsOrders) {
            [$placed, $placedBefore] = $both(fn ($from, $to) => $this->sales->placedOverTime($filters, $timeline, $from, $to));
            [$delivered, $deliveredBefore] = $both(fn ($from, $to) => $this->sales->deliveredOverTime($filters, $timeline, $from, $to));

            $performance
                ->money('sales', ...$words('sales'), now: $placed['sales'], then: $placedBefore['sales'] ?? null)
                ->money('revenue', ...$words('revenue'), now: $delivered['sales'], then: $deliveredBefore['sales'] ?? null);
        }

        [$profit, $profitBefore] = $both(fn ($from, $to) => $this->profits->overTime($filters, $timeline, $from, $to));
        $performance->money('profit', ...$words('profit'), now: $profit, then: $profitBefore);

        if ($viewsOrders) {
            $performance
                ->count('orders', ...$words('orders'), now: $placed['orders'], then: $placedBefore['orders'] ?? null)
                ->average('average_order', ...$words('average_order'), amounts: $placed['sales'], counts: $placed['orders'], amountsBefore: $placedBefore['sales'] ?? null, countsBefore: $placedBefore['orders'] ?? null);
        }

        return $performance->toArray();
    }

    /**
     * Where the orders placed in the period stand now.
     *
     * @return array<string, mixed>
     */
    public function stages(DashboardFilters $filters): array
    {
        return $this->sales->stages($filters);
    }

    /**
     * From what was sold to what was kept, with what was credited and bought
     * beside it.
     *
     * @return array<string, mixed>
     */
    public function profit(DashboardFilters $filters, bool $viewsOrders): array
    {
        return [
            ...$this->profits->breakdown($filters),
            'credited' => $this->profits->credited($filters),
            'purchases' => $viewsOrders ? $this->orders->bySource($filters)['wholesale'] : null,
        ];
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
            'recent_orders' => $this->orders->recent($filters, 6, fn (object $row) => $this->orderHref($row)),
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
