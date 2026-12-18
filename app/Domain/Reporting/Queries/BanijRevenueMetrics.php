<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use App\Domain\Reporting\Performance;
use App\Domain\Reporting\Timeline;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Banij revenue as decided for the dashboard (2026-12-06): fees plus margins,
 * gross. Banij keeps no income ledger, so it is the sum of these pieces, each
 * shown on its own so it can be checked against its source:
 *
 *   Fees              `payments.revenue` of settled fee payments (activation,
 *                     package renewal/upgrade/downgrade, website setup, domain,
 *                     hosting, maintenance), by `completed_at`. Order and wallet
 *                     payments are left out, so goods and deposits never count.
 *   Supplier margin   platform rate − supplier rate × allocated quantity on
 *                     supplier-sourced lines of orders delivered in the period.
 *   Central stock     the amount Banij keeps on central-stock storefront lines
 *                     (`platform_retained_amount`), orders delivered in the period.
 *   Delivery success fees  charged to suppliers, by `created_at`.
 *   SMS charges       collected from partners, by `charged_at`.
 *
 * Gross: nothing is deducted for cost, gateway fees or refunds. Net profit is
 * not computed — Banij records no operating expenses.
 */
class BanijRevenueMetrics
{
    public const FEE_PURPOSES = [
        PaymentPurpose::Activation,
        PaymentPurpose::PackageRenewal,
        PaymentPurpose::PackageUpgrade,
        PaymentPurpose::PackageDowngrade,
        PaymentPurpose::WebsiteSetup,
        PaymentPurpose::DomainCharge,
        PaymentPurpose::HostingCharge,
        PaymentPurpose::MaintenanceCharge,
    ];

    public function __construct(protected OrderMetrics $orders) {}

    /**
     * @return array{total: array<string, mixed>, pieces: list<array<string, mixed>>}
     */
    public function summary(DashboardFilters $filters): array
    {
        return $this->present(
            $this->pieces($filters, $filters->start, $filters->end),
            $filters->hasComparison() ? $this->pieces($filters, $filters->previousStart, $filters->previousEnd) : null,
        );
    }

    /**
     * The total and its pieces, each with the period before and its share.
     *
     * @param  array<string, numeric-string>  $current
     * @param  array<string, numeric-string>|null  $previous
     * @return array{total: array<string, mixed>, pieces: list<array<string, mixed>>}
     */
    public function present(array $current, ?array $previous): array
    {
        $total = Performance::sum($current);

        return [
            'total' => Metric::money($total, $previous === null ? null : Performance::sum($previous)),
            'pieces' => array_map(fn (string $key) => [
                'key' => $key,
                'label' => __('dashboard.admin.revenue.'.$key),
                'share' => bccomp($total, '0', 2) === 1 ? bcdiv(bcmul($current[$key], '100', 4), $total, 1) : null,
                ...Metric::money($current[$key], $previous[$key] ?? null),
            ], array_keys($current)),
        ];
    }

    /**
     * @return array<string, numeric-string>
     */
    public function pieces(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        return array_map(
            fn (array $piece) => Metric::decimal($piece[0]->selectRaw($piece[2].' as total')->value('total')),
            $this->sources($filters, $from, $to),
        );
    }

    /**
     * Every piece by step of the timeline.
     *
     * @return array<string, array<string, string>>
     */
    public function overTime(DashboardFilters $filters, Timeline $timeline, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        return array_map(
            fn (array $piece) => $piece[0]
                ->selectRaw($timeline->bucket($piece[1]).' as step')
                ->selectRaw($piece[2].' as total')
                ->groupBy('step')
                ->get()
                ->mapWithKeys(fn ($row) => [(string) $row->step => Metric::decimal($row->total)])
                ->all(),
            $this->sources($filters, $from, $to),
        );
    }

    /**
     * The pieces laid over each other: what Banij made in each step.
     *
     * @param  array<array-key, array<string, string>>  $pieces
     * @return array<string, string>
     */
    public static function together(array $pieces): array
    {
        $total = [];

        foreach ($pieces as $steps) {
            foreach ($steps as $step => $amount) {
                $total[$step] = bcadd(Metric::decimal($total[$step] ?? null), Metric::decimal($amount), 2);
            }
        }

        return $total;
    }

    /**
     * When the first fee was paid: Banij earned before its first order.
     */
    public function firstFeeAt(DashboardFilters $filters): ?CarbonImmutable
    {
        $first = $this->sources($filters, null, $filters->end)['fees'][0]->min('payments.completed_at');

        return $first === null ? null : CarbonImmutable::parse((string) $first);
    }

    /**
     * Where each piece comes from: its rows, the column that dates them, and what
     * to add up. Defined once, for the totals and the chart alike.
     *
     * @return array<string, array{0: Builder, 1: literal-string, 2: literal-string}>
     */
    protected function sources(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $deliveredLines = fn () => DB::table('order_items')
            ->joinSub($this->orders->deliveredIn($filters, $from, $to)->select(['orders.id', 'first_delivery.delivered_at']), 'delivered', 'delivered.id', '=', 'order_items.order_id')
            // A line a change replaced is history, not a sale.
            ->whereNull('order_items.superseded_by_revision_id');

        return [
            'fees' => [
                DB::table('payments')
                    ->whereIn('payments.purpose', array_map(fn (PaymentPurpose $purpose) => $purpose->value, self::FEE_PURPOSES))
                    ->whereIn('payments.status', ['paid', 'partially_refunded'])
                    ->where('payments.currency_code', 'BDT')
                    ->whereNotNull('payments.completed_at')
                    ->when($filters->accountId !== null, fn (Builder $q) => $q->where('payments.business_account_id', $filters->accountId))
                    ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('payments.website_id', $filters->websiteId))
                    ->tap(fn (Builder $q) => $this->between($q, 'payments.completed_at', $from, $to)),
                'payments.completed_at',
                'coalesce(sum(payments.revenue), 0)::text',
            ],
            'supplier_margin' => [
                $deliveredLines()->whereNotNull('order_items.platform_margin'),
                'delivered.delivered_at',
                'coalesce(sum(order_items.platform_margin * coalesce(order_items.supplier_allocated_quantity, order_items.quantity)), 0)::numeric(19,2)::text',
            ],
            'central_stock' => [
                $deliveredLines()->whereNotNull('order_items.platform_retained_amount'),
                'delivered.delivered_at',
                'coalesce(sum(order_items.platform_retained_amount), 0)::text',
            ],
            'delivery_success_fees' => [
                DB::table('delivery_success_fees')
                    ->join('orders', 'orders.id', '=', 'delivery_success_fees.order_id')
                    ->where('delivery_success_fees.currency_code', 'BDT')
                    ->when($filters->accountId !== null, fn (Builder $q) => $q->where('orders.business_account_id', $filters->accountId))
                    ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('orders.website_id', $filters->websiteId))
                    ->tap(fn (Builder $q) => $this->between($q, 'delivery_success_fees.created_at', $from, $to)),
                'delivery_success_fees.created_at',
                'coalesce(sum(delivery_success_fees.fee_amount), 0)::text',
            ],
            'sms_charges' => [
                DB::table('sms_messages')
                    ->where('sms_messages.charge_status', 'collected')
                    ->whereNotNull('sms_messages.charged_at')
                    ->when($filters->accountId !== null, fn (Builder $q) => $q->where('sms_messages.business_account_id', $filters->accountId))
                    ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('sms_messages.website_id', $filters->websiteId))
                    ->tap(fn (Builder $q) => $this->between($q, 'sms_messages.charged_at', $from, $to)),
                'sms_messages.charged_at',
                'coalesce(sum(sms_messages.charge_amount), 0)::text',
            ],
        ];
    }

    protected function between(Builder $query, string $column, ?CarbonImmutable $from, ?CarbonImmutable $to): void
    {
        $query
            ->when($from !== null, fn (Builder $q) => $q->where($column, '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where($column, '<=', $to));
    }
}
