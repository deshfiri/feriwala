<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Order\Actions\SettleExchangeShare;
use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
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
 *   Platform fees     from partners and vendors, less what was given back (D140), by
 *                     the day each was: the net figure of {@see PlatformFeeReport}. For
 *                     one partner, those of vendors on that partner's orders as well, as
 *                     the supplier margin is, where that page has only the partner's own.
 *   Supplier margin   platform rate − supplier rate × allocated quantity on
 *                     supplier-sourced lines of orders delivered in the period.
 *   Central stock     the wholesale price Banij keeps on central-stock storefront lines,
 *                     for the units not sent back, on orders delivered in the period: what
 *                     the partner's profit was worked out on, else the wholesale price
 *                     frozen on the line, else `platform_retained_amount` on a line older
 *                     than both. A line a vendor filled is in the supplier margin instead.
 *   COD fees          on orders older than the Platform fee, which it replaced: what
 *                     was kept of partners' profits and of vendors' payables, by the
 *                     day each was paid.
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
            'platform_fees' => $this->platformFees($filters, $from, $to),
            'supplier_margin' => Metric::decimal(DB::table('order_items')
                ->joinSub($delivered->select('orders.id'), 'delivered', 'delivered.id', '=', 'order_items.order_id')
                // A line a change replaced is history, not a sale.
                ->whereNull('order_items.superseded_by_revision_id')
                ->whereNotNull('order_items.platform_margin')
                ->selectRaw('coalesce(sum(order_items.platform_margin * coalesce(order_items.supplier_allocated_quantity, order_items.quantity)), 0)::numeric(19,2)::text as total')
                ->value('total')),
            'central_stock' => Metric::decimal(DB::table('order_items')
                ->joinSub($this->orders->deliveredIn($filters, $from, $to)->select('orders.id'), 'delivered', 'delivered.id', '=', 'order_items.order_id')
                ->leftJoin('partner_storefront_profit_lines as settled', 'settled.order_item_id', '=', 'order_items.id')
                ->leftJoin('stock_reservations as reservations', 'reservations.id', '=', 'order_items.stock_reservation_id')
                ->whereNull('order_items.superseded_by_revision_id')
                ->whereNull('order_items.platform_margin')
                // The partner's own units were paid for when they bought them.
                ->whereNull('reservations.partner_stock_item_id')
                ->selectRaw('coalesce(sum(coalesce(settled.cost_amount, order_items.calculated_wholesale_unit_price * order_items.quantity, order_items.platform_retained_amount)), 0)::text as total')
                ->value('total')),
            'cod_fees' => $this->codFees($filters, $from, $to),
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
     * Every Platform fee taken, less every one given back. Stock ordered for Banij's own
     * warehouse is for no partner's order, so its vendor's fee is left out when one partner
     * or website is asked about.
     *
     * @return numeric-string
     */
    protected function platformFees(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): string
    {
        return Metric::decimal(DB::table('platform_fee_entries as entries')
            ->join('platform_fees as fees', 'fees.id', '=', 'entries.platform_fee_id')
            ->leftJoin('supplier_payables as payables', 'payables.id', '=', 'fees.supplier_payable_id')
            ->leftJoin('orders', fn (JoinClause $join) => $join->whereRaw('orders.id = coalesce(fees.order_id, payables.order_id)'))
            ->where('entries.currency_code', 'BDT')
            ->tap(fn (Builder $q) => $this->ofOrder($q, $filters))
            ->tap(fn (Builder $q) => $this->between($q, 'entries.created_at', $from, $to))
            ->selectRaw('coalesce(sum(case when entries.type = ? then -entries.amount else entries.amount end), 0)::text as total', [PlatformFeeEntry::REFUNDED])
            ->value('total'));
    }

    /**
     * The COD fee each older order was settled under. A partner's is part of the profit, or
     * of the loss, it was worked out with, which follows what came back since; one on an
     * exchange stands as far as the partner's share of it does.
     *
     * @return numeric-string
     */
    protected function codFees(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): string
    {
        $fromVendors = DB::table('delivery_success_fees as vendor_fees')
            ->join('orders', 'orders.id', '=', 'vendor_fees.order_id')
            ->where('vendor_fees.currency_code', 'BDT')
            ->tap(fn (Builder $q) => $this->between($q, 'vendor_fees.created_at', $from, $to))
            ->selectRaw('vendor_fees.fee_amount as amount');

        $fromProfits = DB::table('partner_storefront_profits as profits')
            ->join('orders', 'orders.id', '=', 'profits.order_id')
            ->where('profits.currency_code', 'BDT')
            ->where('profits.formula_version', '<', StorefrontProfitCalculator::PLATFORM_FEE_FORMULA)
            ->where(fn (Builder $settled) => $settled
                ->whereIn('profits.status', [StorefrontProfitStatus::Released->value, StorefrontProfitStatus::Reversed->value])
                // Nothing to credit, or a loss charged: the fee was in either.
                ->orWhere(fn (Builder $none) => $none
                    ->where('profits.status', StorefrontProfitStatus::NoProfit->value)
                    ->whereIn('profits.status_reason', ['zero_profit', 'cod_shortfall', 'wholesale_shortfall']))
                // The loss stays charged while a return of the order is open.
                ->orWhere(fn (Builder $open) => $open
                    ->where('profits.status', StorefrontProfitStatus::Blocked->value)
                    ->where(fn (Builder $loss) => $loss
                        ->whereExists(fn (Builder $payable) => $payable->from('partner_payables')
                            ->whereColumn('partner_payables.order_id', 'profits.order_id')
                            ->where('partner_payables.status', '!=', PartnerPayableStatus::Reversed->value))
                        ->orWhereExists(OrderDeliveryCharge::query()->codShortfall()->whereColumn('order_delivery_charges.order_id', 'profits.order_id')))))
            ->tap(fn (Builder $q) => $this->between($q, DB::raw('coalesce(profits.released_at, profits.release_at)'), $from, $to))
            ->selectRaw("(profits.breakdown->>'cod_charge')::numeric as amount");

        $fromExchanges = DB::table('order_returns as cases')
            ->join('orders', 'orders.id', '=', 'cases.original_order_id')
            ->where('cases.currency_code', 'BDT')
            ->whereIn('cases.exchange_share_status', SettleExchangeShare::POSTED)
            ->whereRaw("cases.exchange_share_breakdown->>'platform_fee_percent' is null")
            ->tap(fn (Builder $q) => $this->between($q, 'cases.exchange_share_posted_at', $from, $to))
            ->selectRaw(
                "round((cases.exchange_share_breakdown->>'cod_charge')::numeric * (1 - least(1, coalesce("
                ."coalesce(cases.exchange_share_breakdown->>'taken_back', cases.exchange_share_breakdown->>'given_back')::numeric "
                ."/ nullif(abs((cases.exchange_share_breakdown->>'share')::numeric), 0), 0))), 2) as amount",
            );

        return Metric::decimal(DB::query()
            ->fromSub(
                $this->ofOrder($fromVendors, $filters)
                    ->unionAll($this->ofOrder($fromProfits, $filters))
                    ->unionAll($this->ofOrder($fromExchanges, $filters)),
                'cod_fees',
            )
            ->selectRaw('coalesce(sum(cod_fees.amount), 0)::text as total')
            ->value('total'));
    }

    /** Only the orders of the partner and the website asked about. */
    protected function ofOrder(Builder $query, DashboardFilters $filters): Builder
    {
        return $query
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('orders.business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('orders.website_id', $filters->websiteId));
    }

    protected function between(Builder $query, string|Expression $column, ?CarbonImmutable $from, ?CarbonImmutable $to): void
    {
        $query
            ->when($from !== null, fn (Builder $q) => $q->where($column, '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where($column, '<=', $to));
    }
}
