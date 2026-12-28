<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Queries\AccountDirectory;
use App\Domain\Health\Queries\BackgroundWorkHealth;
use App\Domain\Order\Queries\PartnerOwed;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The area summaries under the dashboard's headline figures. Each says whether
 * it is a current snapshot (balances, stock, counts by status — never date
 * filtered) or activity in the period, and every money figure is an exact
 * decimal from SQL.
 */
class PlatformPanels
{
    /** Receivable collections still owed by a partner. */
    public const RECEIVABLE_OUTSTANDING = ['pending_collection', 'wallet_insufficient', 'reservation_recovery_required'];

    public const WITHDRAWAL_OPEN = ['requested', 'under_review', 'approved', 'processing'];

    public const OTP_EVENTS = ['mobile_verification', 'supplier_mobile_verification', 'storefront_customer_verification', 'storefront_password_reset', 'cod_confirmation'];

    public function __construct(
        protected AccountDirectory $accounts,
        protected BackgroundWorkHealth $health,
        protected SupplierPayableBreakdowns $breakdowns,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function partners(DashboardFilters $filters): array
    {
        $summary = $this->accounts->summary();
        $trading = array_map(fn (AccountStatus $status) => $status->value, AccountDirectory::TRADING);

        $withoutSales = DB::table('business_accounts')
            ->whereIn('status', $trading)
            ->whereNotExists(fn (Builder $q) => $q->from('orders')
                ->whereColumn('orders.business_account_id', 'business_accounts.id')
                ->whereNotNull('orders.placed_at')
                ->tap(fn (Builder $inner) => $this->between($inner, 'orders.placed_at', $filters->start, $filters->end)))
            ->count();

        return [
            'snapshot' => [
                'total' => $summary['total'],
                'active' => $summary['active'],
                'kyc_pending' => $summary['kyc_pending'],
                'payment_pending' => $summary['payment_pending'],
                'approval_pending' => $summary['approval_pending'],
                'suspended' => $summary['suspended'],
                'expired' => $summary['expired'],
            ],
            'new' => Metric::count(
                $this->countBetween(DB::table('business_accounts'), 'created_at', $filters->start, $filters->end),
                $filters->hasComparison() ? $this->countBetween(DB::table('business_accounts'), 'created_at', $filters->previousStart, $filters->previousEnd) : null,
            ),
            'activated' => Metric::count($this->countBetween(DB::table('business_accounts'), 'activated_at', $filters->start, $filters->end)),
            'without_sales' => $withoutSales,
            'href' => route('admin.accounts.index'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function websites(DashboardFilters $filters): array
    {
        $scope = fn () => DB::table('websites')->where('websites.is_manual_channel', false)
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('id', $filters->websiteId));

        $byStatus = $scope()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();
        $count = fn (array $statuses) => array_sum(array_map(fn (WebsiteStatus $s) => $byStatus[$s->value] ?? 0, $statuses));

        $failedUpdates = (int) DB::query()
            ->fromSub(
                DB::table('store_updates')
                    ->selectRaw('distinct on (website_id) website_id, status')
                    ->when($filters->accountId !== null || $filters->websiteId !== null, fn (Builder $q) => $q->whereIn('website_id', $scope()->select('id')))
                    ->orderBy('website_id')
                    ->orderByDesc('created_at'),
                'latest',
            )
            ->whereIn('status', ['failed', 'rolled_back', 'unreachable'])
            ->count();

        return [
            'total' => array_sum($byStatus),
            'live' => $count(array_filter(WebsiteStatus::cases(), fn (WebsiteStatus $s) => $s->isLive())),
            'being_built' => $count(array_filter(WebsiteStatus::cases(), fn (WebsiteStatus $s) => $s->isBeingBuilt())),
            'suspended' => $count([WebsiteStatus::Suspended, WebsiteStatus::TemporarilyDisabled, WebsiteStatus::PackageExpired]),
            'maintenance' => $count([WebsiteStatus::Maintenance]),
            'connection_problems' => $scope()->whereIn('connection_health', ['degraded', 'failing'])->count(),
            'failed_updates' => $failedUpdates,
            'domains_expiring' => DB::table('website_domains')
                ->whereIn('website_id', $scope()->select('id'))
                ->whereNotNull('expires_at')
                ->whereBetween('expires_at', [CarbonImmutable::now(), CarbonImmutable::now()->addDays(30)])
                ->count(),
            'href' => route('admin.websites.index'),
        ];
    }

    /**
     * Customer accounts belong to one website each (D53); never merged across them.
     *
     * @return array<string, mixed>
     */
    public function customers(DashboardFilters $filters): array
    {
        $scope = fn () => DB::table('website_customers')
            ->join('websites', 'websites.id', '=', 'website_customers.website_id')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('websites.business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('websites.id', $filters->websiteId));

        return [
            'registered' => $scope()->where('website_customers.is_guest', false)->whereNotNull('website_customers.registered_at')->count(),
            'guests' => $scope()->where('website_customers.is_guest', true)->count(),
            'verified_mobiles' => $scope()->whereNotNull('website_customers.mobile_verified_at')->count(),
            'new_registered' => Metric::count(
                $this->countBetween($scope()->where('website_customers.is_guest', false), 'website_customers.registered_at', $filters->start, $filters->end),
                $filters->hasComparison() ? $this->countBetween($scope()->where('website_customers.is_guest', false), 'website_customers.registered_at', $filters->previousStart, $filters->previousEnd) : null,
            ),
            'flagged' => DB::table('risk_list_entries')->count(),
        ];
    }

    /**
     * Central stock, now. Value uses today's cost and suggested price — there is
     * no snapshot of historical cost.
     *
     * @return array<string, mixed>
     */
    public function inventory(): array
    {
        $stock = DB::table('stock_items')
            ->leftJoin('products', 'products.id', '=', 'stock_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'stock_items.product_variant_id')
            ->whereNull('stock_items.deleted_at')
            ->selectRaw('coalesce(sum(stock_items.available), 0) as available')
            ->selectRaw('coalesce(sum(stock_items.reserved), 0) as reserved')
            ->selectRaw('coalesce(sum(stock_items.damaged), 0) as damaged')
            ->selectRaw('coalesce(sum(stock_items.returned), 0) as returned')
            ->selectRaw('count(*) filter (where stock_items.available = 0) as out_of_stock')
            ->selectRaw('count(*) filter (where stock_items.low_stock_threshold > 0 and stock_items.available > 0 and stock_items.available <= stock_items.low_stock_threshold) as low_stock')
            ->selectRaw('coalesce(sum(stock_items.available * coalesce(product_variants.base_cost, products.base_cost)), 0)::numeric(19,2)::text as cost_value')
            ->selectRaw('coalesce(sum(stock_items.available * products.suggested_selling_price), 0)::numeric(19,2)::text as retail_value')
            ->first();

        return [
            'products' => DB::table('products')->whereNull('deleted_at')->count(),
            'active_products' => DB::table('products')->whereNull('deleted_at')->where('status', 'active')->count(),
            'variants' => DB::table('product_variants')->where('is_active', true)->count(),
            'categories' => DB::table('categories')->count(),
            'available' => (int) ($stock->available ?? 0),
            'reserved' => (int) ($stock->reserved ?? 0),
            'damaged' => (int) ($stock->damaged ?? 0),
            'returned' => (int) ($stock->returned ?? 0),
            'out_of_stock' => (int) ($stock->out_of_stock ?? 0),
            'low_stock' => (int) ($stock->low_stock ?? 0),
            'cost_value' => Metric::money(Metric::decimal($stock->cost_value ?? null)),
            'retail_value' => Metric::money(Metric::decimal($stock->retail_value ?? null)),
            'href' => route('admin.inventory.stock.index'),
        ];
    }

    /**
     * Partner wallets now, plus what moved in the period.
     *
     * @return array<string, mixed>
     */
    public function wallets(DashboardFilters $filters): array
    {
        $account = fn (Builder $q, string $column = 'business_account_id') => $q->when($filters->accountId !== null, fn (Builder $inner) => $inner->where($column, $filters->accountId));

        $balances = DB::table('wallets')->where('currency_code', 'BDT')->tap(fn ($q) => $account($q))
            ->selectRaw('coalesce(sum(total), 0)::text as total, coalesce(sum(platform_credit), 0)::text as credit, coalesce(sum(reserved), 0)::text as reserved, coalesce(sum(hold), 0)::text as hold')
            ->first();

        $smsPending = Metric::decimal(DB::table('sms_messages')->where('charge_status', 'pending')->tap(fn ($q) => $account($q))
            ->selectRaw('coalesce(sum(charge_amount), 0)::text as total')->value('total'));
        $receivables = Metric::decimal(DB::table('order_receivable_collections')->whereIn('status', self::RECEIVABLE_OUTSTANDING)->tap(fn ($q) => $account($q))
            ->selectRaw('coalesce(sum(amount), 0)::text as total')->value('total'));

        // What partners owe Banij and have not paid, the same three their
        // wallets are recovered for ({@see PartnerOwed}): losses on storefront
        // sales (D72, D86), and delivery and return charges a wallet could not carry.
        $owed = bcadd(
            Metric::decimal(DB::table('partner_payables')->whereIn('status', ['pending', 'partially_paid'])->where('currency_code', 'BDT')->tap(fn ($q) => $account($q))
                ->selectRaw('coalesce(sum(original_amount + increased_amount - recovered_amount - reversed_amount), 0)::text as total')->value('total')),
            bcadd(
                Metric::decimal(DB::table('order_delivery_charges')->where('entry_type', 'charge')->where('party', 'partner')->where('status', 'outstanding')->where('currency_code', 'BDT')->tap(fn ($q) => $account($q))
                    ->selectRaw('coalesce(sum(amount), 0)::text as total')->value('total')),
                Metric::decimal(DB::table('order_return_charges')->where('entry_type', 'charge')->where('status', 'outstanding')->where('currency_code', 'BDT')->tap(fn ($q) => $account($q))
                    ->selectRaw('coalesce(sum(amount), 0)::text as total')->value('total')),
                2,
            ),
            2,
        );

        $withdrawals = DB::table('account_withdrawals')->whereIn('status', self::WITHDRAWAL_OPEN)->tap(fn ($q) => $account($q))
            ->selectRaw('count(*) as total, coalesce(sum(amount), 0)::text as amount')->first();

        return [
            'balance' => Metric::money(Metric::decimal($balances->total ?? null)),
            'platform_credit' => Metric::money(Metric::decimal($balances->credit ?? null)),
            'reserved' => Metric::money(bcadd(Metric::decimal($balances->reserved ?? null), Metric::decimal($balances->hold ?? null), 2)),
            'profit_holding' => Metric::money(Metric::decimal(DB::table('partner_storefront_profits')->where('status', 'holding')
                // A loss waiting out the same hold is charged, not paid (D72).
                ->where('profit_amount', '>', 0)->tap(fn ($q) => $account($q))
                ->selectRaw('coalesce(sum(profit_amount), 0)::text as total')->value('total'))),
            'profit_released' => Metric::money($this->profitReleased($filters, $filters->start, $filters->end)),
            'withdrawals_open' => ['count' => (int) ($withdrawals->total ?? 0), ...Metric::money(Metric::decimal($withdrawals->amount ?? null))],
            'withdrawals_paid' => Metric::money(Metric::decimal(DB::table('account_withdrawals')->where('status', 'paid')->tap(fn ($q) => $account($q))
                ->tap(fn (Builder $q) => $this->between($q, 'paid_at', $filters->start, $filters->end))
                ->selectRaw('coalesce(sum(amount), 0)::text as total')->value('total'))),
            'deposits' => Metric::money(Metric::decimal(DB::table('payments')->whereIn('purpose', ['wallet_deposit', 'wallet_top_up'])->whereIn('status', ['paid', 'partially_refunded'])->tap(fn ($q) => $account($q))
                ->tap(fn (Builder $q) => $this->between($q, 'completed_at', $filters->start, $filters->end))
                ->selectRaw('coalesce(sum(amount), 0)::text as total')->value('total'))),
            'outstanding_deductions' => Metric::money(bcadd($smsPending, $receivables, 2)),
            'outstanding_sms' => Metric::money($smsPending),
            'outstanding_receivables' => Metric::money($receivables),
            'owed_by_partners' => Metric::money($owed),
            'ledger_check' => Metric::unavailable(__('dashboard.admin.reasons.ledger_check')),
            'href' => route('admin.wallets.index'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payments(DashboardFilters $filters): array
    {
        $scope = fn () => DB::table('payments')->where('currency_code', 'BDT')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('website_id', $filters->websiteId));

        $byStatus = $scope()->tap(fn (Builder $q) => $this->between($q, 'created_at', $filters->start, $filters->end))
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();

        $byGateway = $scope()->whereIn('status', ['paid', 'partially_refunded'])
            ->tap(fn (Builder $q) => $this->between($q, 'completed_at', $filters->start, $filters->end))
            ->selectRaw("coalesce(gateway, 'none') as gateway, count(*) as total, coalesce(sum(amount), 0)::text as amount")
            ->groupBy('gateway')->get()
            ->map(fn ($row) => ['gateway' => (string) $row->gateway, 'count' => (int) $row->total, ...Metric::money(Metric::decimal($row->amount))])
            ->values()->all();

        return [
            'succeeded' => ($byStatus['paid'] ?? 0) + ($byStatus['partially_refunded'] ?? 0),
            'pending' => ($byStatus['initiated'] ?? 0) + ($byStatus['pending'] ?? 0),
            'failed' => ($byStatus['failed'] ?? 0) + ($byStatus['cancelled'] ?? 0),
            'refunded' => ($byStatus['refunded'] ?? 0) + ($byStatus['partially_refunded'] ?? 0),
            'collected' => Metric::money(array_reduce($byGateway, fn (string $carry, array $row) => bcadd($carry, $row['value']['amount'], 2), '0.00')),
            'by_gateway' => $byGateway,
            'gateway_fees' => Metric::money(Metric::decimal($scope()->whereIn('status', ['paid', 'partially_refunded'])
                ->tap(fn (Builder $q) => $this->between($q, 'completed_at', $filters->start, $filters->end))
                ->selectRaw('coalesce(sum(gateway_fee), 0)::text as total')->value('total'))),
            'refunds_processed' => Metric::money(Metric::decimal(DB::table('refund_requests')->where('status', 'processed')
                ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
                ->tap(fn (Builder $q) => $this->between($q, 'processed_at', $filters->start, $filters->end))
                ->selectRaw('coalesce(sum(amount), 0)::text as total')->value('total'))),
            'needs_reconciliation' => $scope()->where('status', 'reconciliation_required')->count(),
            'href' => route('admin.payments.index'),
        ];
    }

    /**
     * Parcels booked in the period, by status and delivery zone.
     *
     * @return array<string, mixed>
     */
    public function couriers(DashboardFilters $filters): array
    {
        $scope = fn () => DB::table('shipments')
            ->join('orders', 'orders.id', '=', 'shipments.order_id')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('orders.business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('orders.website_id', $filters->websiteId))
            ->tap(fn (Builder $q) => $this->between($q, 'shipments.created_at', $filters->start, $filters->end));

        $byStatus = $scope()->selectRaw('shipments.status, count(*) as total')->groupBy('shipments.status')->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();
        $count = fn (string ...$statuses) => array_sum(array_map(fn (string $s) => $byStatus[$s] ?? 0, $statuses));

        $zones = $scope()->selectRaw("coalesce(orders.delivery_area, 'unknown') as zone, count(*) as total, count(*) filter (where shipments.status = 'delivered') as delivered")
            ->groupBy('zone')->get()
            ->map(fn ($row) => ['zone' => (string) $row->zone, 'count' => (int) $row->total, 'delivered' => (int) $row->delivered])
            ->values()->all();

        $money = $scope()->selectRaw('coalesce(sum(shipments.delivery_charge), 0)::text as charges, coalesce(sum(shipments.cod_amount), 0)::text as cod')->first();
        $finished = $count('delivered', 'partially_delivered', 'failed_delivery', 'returned_to_origin');

        return [
            'booked' => array_sum($byStatus),
            'in_transit' => $count('assigned', 'pickup_requested', 'picked_up', 'in_transit', 'out_for_delivery'),
            'delivered' => $count('delivered'),
            'failed' => $count('failed_delivery'),
            'returned' => $count('returned_to_origin'),
            'success' => Metric::rate($count('delivered'), $finished),
            'delivery_charges' => Metric::money(Metric::decimal($money->charges ?? null)),
            'cod_expected' => Metric::money(Metric::decimal($money->cod ?? null)),
            'zones' => $zones,
            'courier_settlements' => Metric::unavailable(__('dashboard.admin.reasons.courier_settlements')),
            'href' => route('admin.shipments.index'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function sms(DashboardFilters $filters): array
    {
        $scope = fn () => DB::table('sms_messages')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('website_id', $filters->websiteId))
            ->tap(fn (Builder $q) => $this->between($q, 'created_at', $filters->start, $filters->end));

        $row = $scope()
            ->selectRaw("count(*) filter (where status = 'sent') as sent")
            ->selectRaw("count(*) filter (where status = 'failed') as failed")
            ->selectRaw('count(*) filter (where event in ('.implode(',', array_fill(0, count(self::OTP_EVENTS), '?')).')) as otp', self::OTP_EVENTS)
            ->selectRaw("count(*) filter (where event = 'website_order_update') as orders")
            ->selectRaw("coalesce(sum(case when cost ~ '^[0-9]+(\\.[0-9]+)?$' then cost::numeric else 0 end), 0)::numeric(19,2)::text as provider_cost")
            ->selectRaw("coalesce(sum(charge_amount) filter (where charge_status = 'collected'), 0)::text as collected")
            ->first();

        return [
            'sent' => (int) ($row->sent ?? 0),
            'failed' => (int) ($row->failed ?? 0),
            'otp' => (int) ($row->otp ?? 0),
            'order_updates' => (int) ($row->orders ?? 0),
            'provider_cost' => Metric::money(Metric::decimal($row->provider_cost ?? null)),
            'charges_collected' => Metric::money(Metric::decimal($row->collected ?? null)),
            'charges_pending' => Metric::money(Metric::decimal(DB::table('sms_messages')->where('charge_status', 'pending')
                ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
                ->selectRaw('coalesce(sum(charge_amount), 0)::text as total')->value('total'))),
            'href' => route('admin.sms.index'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function suppliers(DashboardFilters $filters): array
    {
        $byStatus = DB::table('suppliers')->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();

        return [
            'total' => array_sum($byStatus),
            'approved' => $byStatus['approved'] ?? 0,
            'in_review' => ($byStatus['verification_pending'] ?? 0) + ($byStatus['kyc_pending'] ?? 0) + ($byStatus['under_review'] ?? 0) + ($byStatus['correction_required'] ?? 0),
            'suspended' => $byStatus['suspended'] ?? 0,
            'payables_open' => Metric::money($this->vendorsGet(DB::table('supplier_payables', 'payables')->whereIn('status', ['pending', 'eligible', 'on_hold']))),
            'payables_settled' => Metric::money($this->vendorsGet(DB::table('supplier_payables', 'payables')->whereNotNull('settled_at')
                ->tap(fn (Builder $q) => $this->between($q, 'settled_at', $filters->start, $filters->end)))),
            'purchase_orders' => Metric::unavailable(__('dashboard.admin.reasons.purchase_orders')),
            'href' => route('admin.suppliers.index'),
        ];
    }

    /**
     * What vendors get for these payables, as the payables' own pages say it: less the units
     * taken off them and the Platform fee (D140).
     *
     * @return numeric-string
     */
    protected function vendorsGet(Builder $payables): string
    {
        return Metric::decimal($payables
            ->selectRaw('coalesce(sum('.SupplierPayableBreakdowns::netSql().'), 0)::numeric(19,2)::text as total', [$this->breakdowns->rateInForce()])
            ->value('total'));
    }

    /**
     * @return array<string, mixed>
     */
    public function packages(DashboardFilters $filters): array
    {
        $byStatus = DB::table('user_packages')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();

        return [
            'active' => ($byStatus['active'] ?? 0) + ($byStatus['renewal_due'] ?? 0) + ($byStatus['grace_period'] ?? 0),
            'renewal_due' => ($byStatus['renewal_due'] ?? 0) + ($byStatus['grace_period'] ?? 0),
            'pending_payment' => $byStatus['pending_payment'] ?? 0,
            'expiring_soon' => DB::table('user_packages')->where('status', 'active')
                ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
                ->whereBetween('expires_at', [CarbonImmutable::now(), CarbonImmutable::now()->addDays(30)])->count(),
            'sold' => Metric::count($this->countBetween(DB::table('user_packages')->whereNotNull('started_at')
                ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId)), 'started_at', $filters->start, $filters->end)),
            'revenue' => Metric::money(Metric::decimal(DB::table('payments')
                ->whereIn('purpose', ['activation', 'package_renewal', 'package_upgrade', 'package_downgrade'])
                ->whereIn('status', ['paid', 'partially_refunded'])
                ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
                ->tap(fn (Builder $q) => $this->between($q, 'completed_at', $filters->start, $filters->end))
                ->selectRaw('coalesce(sum(revenue), 0)::text as total')->value('total'))),
            'href' => route('admin.packages.index'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function referrals(DashboardFilters $filters): array
    {
        $scope = fn () => DB::table('referral_commissions')->where('currency_code', 'BDT')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('beneficiary_account_id', $filters->accountId));

        $pending = $scope()->where('status', 'pending')->selectRaw('count(*) as total, coalesce(sum(amount), 0)::text as amount')->first();

        return [
            'referrals' => Metric::count($this->countBetween(DB::table('account_referrals'), 'created_at', $filters->start, $filters->end)),
            'pending' => ['count' => (int) ($pending->total ?? 0), ...Metric::money(Metric::decimal($pending->amount ?? null))],
            'paid' => Metric::money(Metric::decimal($scope()->where('status', 'paid')
                ->tap(fn (Builder $q) => $this->between($q, 'paid_at', $filters->start, $filters->end))
                ->selectRaw('coalesce(sum(amount), 0)::text as total')->value('total'))),
            'href' => route('admin.referral-commissions.index'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function support(DashboardFilters $filters): array
    {
        $scope = fn () => DB::table('support_tickets')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn (Builder $q) => $q->where('website_id', $filters->websiteId));

        $byStatus = $scope()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();

        $responded = $scope()->whereNotNull('first_response_at')
            ->tap(fn (Builder $q) => $this->between($q, 'first_response_at', $filters->start, $filters->end))
            ->selectRaw('count(*) as total, avg(extract(epoch from first_response_at - created_at)) as seconds')
            ->first();

        $ratings = $scope()->join('support_ticket_feedback', 'support_ticket_feedback.support_ticket_id', '=', 'support_tickets.id')
            ->tap(fn (Builder $q) => $this->between($q, 'support_ticket_feedback.created_at', $filters->start, $filters->end))
            ->selectRaw('count(*) as total, round(avg(support_ticket_feedback.rating)::numeric, 1)::text as average')
            ->first();

        return [
            ...collect(SupportTicketStatus::cases())->mapWithKeys(fn (SupportTicketStatus $s) => [$s->value => $byStatus[$s->value] ?? 0])->all(),
            'unassigned' => $scope()->whereNull('assigned_to')->whereIn('status', ['open', 'in_progress', 'awaiting_reply'])->count(),
            'first_response' => $responded === null || (int) $responded->total === 0
                ? Metric::unavailable(__('dashboard.admin.reasons.no_responses'))
                : ['kind' => 'duration', 'available' => true, 'formatted' => $this->duration((int) round((float) $responded->seconds))],
            'satisfaction' => $ratings === null || (int) $ratings->total === 0
                ? Metric::unavailable(__('dashboard.admin.reasons.no_ratings'))
                : ['kind' => 'rating', 'available' => true, 'formatted' => $ratings->average.' / 5', 'count' => (int) $ratings->total],
            'sla' => Metric::unavailable(__('dashboard.admin.reasons.support_sla')),
            'href' => route('admin.support.index'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function administration(DashboardFilters $filters): array
    {
        return [
            'staff' => DB::table('users')
                ->whereNotExists(fn (Builder $q) => $q->from('business_account_members')->whereColumn('business_account_members.user_id', 'users.id'))
                ->whereExists(fn (Builder $q) => $q->from('model_has_roles')->whereColumn('model_has_roles.model_id', 'users.id'))
                ->where('identity_status', 'active')
                ->count(),
            'sensitive_actions' => Metric::count($this->countBetween(DB::table('audit_logs')->where('is_sensitive', true), 'created_at', $filters->start, $filters->end)),
            'recent' => DB::table('audit_logs')
                ->leftJoin('users', 'users.id', '=', 'audit_logs.actor_id')
                ->orderByDesc('audit_logs.id')
                ->limit(6)
                ->get(['audit_logs.action', 'audit_logs.created_at', 'audit_logs.is_sensitive', 'users.name as actor'])
                ->map(fn ($row) => [
                    'action' => (string) $row->action,
                    'actor' => $row->actor === null ? null : (string) $row->actor,
                    'sensitive' => (bool) $row->is_sensitive,
                    'at' => CarbonImmutable::parse((string) $row->created_at)->toIso8601String(),
                ])
                ->values()->all(),
            'href' => route('admin.activity-log.index'),
        ];
    }

    /**
     * Background work as the health page sees it. Nothing here calls out to a
     * provider: those checks are slow and belong on their own screens.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $snapshot = $this->health->snapshot();

        return [
            'problems' => array_map(fn ($problem) => __('dashboard.admin.health.'.(string) $problem), (array) $snapshot['problems']),
            'waiting' => (int) $snapshot['waiting'],
            'failed_last_hour' => (int) $snapshot['failed_last_hour'],
            'failed_last_day' => (int) $snapshot['failed_last_day'],
            'scheduler_seen' => $snapshot['scheduler_seen'],
            'worker_seen' => $snapshot['worker_seen'],
            'checked_at' => $snapshot['checked_at'],
            'href' => route('admin.system-health.index'),
        ];
    }

    /**
     * Profit credited to partner wallets inside a window: the wallets panel's
     * figure, and the "Today" row's.
     */
    public function profitReleased(DashboardFilters $filters, ?CarbonImmutable $from, ?CarbonImmutable $to): string
    {
        return Metric::decimal(DB::table('partner_storefront_profits')
            ->when($filters->accountId !== null, fn (Builder $q) => $q->where('business_account_id', $filters->accountId))
            ->tap(fn (Builder $q) => $this->between($q, 'released_at', $from, $to))
            ->selectRaw('coalesce(sum(released_amount), 0)::text as total')->value('total'));
    }

    protected function between(Builder $query, string $column, ?CarbonImmutable $from, ?CarbonImmutable $to): void
    {
        $query
            ->when($from !== null, fn (Builder $q) => $q->where($column, '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where($column, '<=', $to));
    }

    protected function countBetween(Builder $query, string $column, ?CarbonImmutable $from, ?CarbonImmutable $to): int
    {
        return $query->whereNotNull($column)->tap(fn (Builder $q) => $this->between($q, $column, $from, $to))->count();
    }

    protected function duration(int $seconds): string
    {
        return $seconds >= 3600
            ? intdiv($seconds, 3600).'h '.intdiv($seconds % 3600, 60).'m'
            : max(1, intdiv($seconds, 60)).'m';
    }
}
