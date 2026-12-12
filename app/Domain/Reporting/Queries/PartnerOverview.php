<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Reporting\Data\DashboardFilters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A partner's own business, at a glance: the same figures and definitions as
 * the admin dashboard ({@see OrderMetrics}, {@see PlatformPanels}), always
 * scoped to this one business by {@see DashboardFilters::forAccount()} and
 * linked to the partner's own screens, never the admin's.
 *
 * What a member sees follows what they may open elsewhere: sales, orders,
 * customers and websites need `order:view`; support needs `support:manage`;
 * the wallet is everyone's in the business, as on the wallet page.
 */
class PartnerOverview
{
    public function __construct(
        protected OrderMetrics $orders,
        protected PlatformPanels $panels,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function kpis(DashboardFilters $filters, bool $viewsOrders): array
    {
        $wallet = $this->panels->wallets($filters);
        $sales = $viewsOrders ? $this->orders->kpis($filters) : [];

        return array_filter([
            'sales_placed' => $sales['gmv_placed'] ?? null,
            'orders' => $sales['orders'] ?? null,
            'profit_released' => $wallet['profit_released'],
        ], fn ($value) => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public function charts(DashboardFilters $filters, bool $viewsOrders): array
    {
        return $viewsOrders
            ? ['trend' => $this->orders->trend($filters), 'stages' => $this->orders->stages($filters)]
            : [];
    }

    /**
     * Orders placed in the period by stage, and the delivery, cancellation and
     * return rates built from them; null for a member who may not see orders.
     * The same figures as {@see charts()}'s `stages`, without the trend query.
     *
     * @return array<string, mixed>|null
     */
    public function stages(DashboardFilters $filters, bool $viewsOrders): ?array
    {
        return $viewsOrders ? $this->orders->stages($filters) : null;
    }

    /**
     * Each area this member may open, linked to their own screens.
     *
     * @return array<string, mixed>
     */
    public function panels(DashboardFilters $filters, bool $viewsOrders, bool $managesSupport, callable $safely): array
    {
        $out = [];

        if ($viewsOrders) {
            $out['sources'] = $safely(fn () => [...$this->orders->bySource($filters), 'href' => route('orders.index')]);
            $out['websites'] = $safely(fn () => [...$this->panels->websites($filters), 'href' => route('websites.index')]);
            $out['customers'] = $safely(fn () => [...$this->panels->customers($filters), 'href' => route('customers.index')]);
        }

        $out['wallets'] = $safely(function () use ($filters) {
            $wallet = $this->panels->wallets($filters);
            unset($wallet['ledger_check']);

            return [...$wallet, 'href' => route('wallet.show')];
        });

        if ($managesSupport) {
            $out['support'] = $safely(fn () => [...$this->panels->support($filters), 'href' => route('support.index')]);
        }

        return $out;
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
            'best_sellers' => $this->orders->bestSellers($filters),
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
