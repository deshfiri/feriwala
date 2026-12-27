<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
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
 *   Fees from vendors  the Platform fee kept from what Banij pays them, less what
 *                     was given back (D140), by the day it was; and the COD fee
 *                     it replaced, by `created_at`.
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
        $current = $this->pieces($filters, $filters->start, $filters->end);
        $previous = $filters->hasComparison() ? $this->pieces($filters, $filters->previousStart, $filters->previousEnd) : null;

        $sum = function (array $pieces): string {
            $total = '0.00';

            foreach ($pieces as $amount) {
                $total = bcadd($total, Metric::decimal($amount), 2);
            }

            return $total;
        };

        return [
            'total' => Metric::money($sum($current), $previous === null ? null : $sum($previous)),
            'pieces' => array_map(fn (string $key) => [
                'key' => $key,
                'label' => __('dashboard.admin.revenue.'.$key),
                ...Metric::money($current[$key], $previous[$key] ?? null),
            ], array_keys($current)),
        ];
    }

    /**
     * @return array<string, numeric-string>
     */
    public function pieces(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $delivered = $this->orders->deliveredIn($filters, $from, $to);

        return [
            'fees' => Metric::decimal(DB::table('payments')
                ->whereIn('purpose', array_map(fn (PaymentPurpose $purpose) => $purpose->value, self::FEE_PURPOSES))
                ->whereIn('status', ['paid', 'partially_refunded'])
                ->where('currency_code', 'BDT')
                ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
                ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('website_id', $filters->websiteId))
                ->tap(fn (Builder $q) => $this->between($q, 'completed_at', $from, $to))
                ->selectRaw('coalesce(sum(revenue), 0)::text as total')
                ->value('total')),
            'supplier_margin' => Metric::decimal(DB::table('order_items')
                ->joinSub($delivered->select('orders.id'), 'delivered', 'delivered.id', '=', 'order_items.order_id')
                // A line a change replaced is history, not a sale.
                ->whereNull('order_items.superseded_by_revision_id')
                ->whereNotNull('order_items.platform_margin')
                ->selectRaw('coalesce(sum(order_items.platform_margin * coalesce(order_items.supplier_allocated_quantity, order_items.quantity)), 0)::numeric(19,2)::text as total')
                ->value('total')),
            'central_stock' => Metric::decimal(DB::table('order_items')
                ->joinSub($this->orders->deliveredIn($filters, $from, $to)->select('orders.id'), 'delivered', 'delivered.id', '=', 'order_items.order_id')
                ->whereNull('order_items.superseded_by_revision_id')
                ->whereNotNull('order_items.platform_retained_amount')
                ->selectRaw('coalesce(sum(order_items.platform_retained_amount), 0)::text as total')
                ->value('total')),
            'delivery_success_fees' => $this->feesFromVendors($filters, $from, $to),
            'sms_charges' => Metric::decimal(DB::table('sms_messages')
                ->where('charge_status', 'collected')
                ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
                ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('website_id', $filters->websiteId))
                ->tap(fn (Builder $q) => $this->between($q, 'charged_at', $from, $to))
                ->selectRaw('coalesce(sum(charge_amount), 0)::text as total')
                ->value('total')),
        ];
    }

    /**
     * What Banij kept of the vendors' money. Stock ordered for Banij's own warehouse is for
     * no partner's order, so it is left out when one partner or website is asked about.
     *
     * @return numeric-string
     */
    protected function feesFromVendors(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): string
    {
        $platformFees = DB::table('platform_fee_entries as entries')
            ->join('platform_fees as fees', 'fees.id', '=', 'entries.platform_fee_id')
            ->join('supplier_payables as payables', 'payables.id', '=', 'fees.supplier_payable_id')
            ->leftJoin('orders', 'orders.id', '=', 'payables.order_id')
            ->where('entries.currency_code', 'BDT')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('orders.business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('orders.website_id', $filters->websiteId))
            ->tap(fn (Builder $q) => $this->between($q, 'entries.created_at', $from, $to))
            ->selectRaw('coalesce(sum(case when entries.type = ? then -entries.amount else entries.amount end), 0)::text as total', [PlatformFeeEntry::REFUNDED])
            ->value('total');

        $codFees = DB::table('delivery_success_fees')
            ->join('orders', 'orders.id', '=', 'delivery_success_fees.order_id')
            ->where('delivery_success_fees.currency_code', 'BDT')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('orders.business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('orders.website_id', $filters->websiteId))
            ->tap(fn (Builder $q) => $this->between($q, 'delivery_success_fees.created_at', $from, $to))
            ->selectRaw('coalesce(sum(delivery_success_fees.fee_amount), 0)::text as total')
            ->value('total');

        return bcadd(Metric::decimal($platformFees), Metric::decimal($codFees), 2);
    }

    protected function between(Builder $query, string $column, ?CarbonImmutable $from, ?CarbonImmutable $to): void
    {
        $query
            ->when($from !== null, fn (Builder $q) => $q->where($column, '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where($column, '<=', $to));
    }
}
