<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Queries\PendingActivationQuery;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Notification\Enums\StaffQueue;
use App\Domain\Notification\Policies\SmsSettingsPolicy;
use App\Domain\Notification\Queries\SubmissionVolume;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\DailyOrderVolume;
use App\Domain\Order\StuckOrderThresholds;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Insights;
use App\Domain\Reporting\Metric;
use App\Domain\Reporting\Performance;
use App\Domain\Reporting\Queries\BanijRevenueMetrics;
use App\Domain\Reporting\Queries\OrderMetrics;
use App\Domain\Reporting\Queries\PlatformPanels;
use App\Domain\Reporting\Timeline;
use App\Domain\Settings\Policies\BrandingPolicy;
use App\Domain\Supplier\Enums\ListingStatus;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\Models\SupplierProductListing;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Navigation\HomeRoute;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The Admin/Staff portal's home screen.
 *
 * There was no admin dashboard at all before this — staff landed directly on
 * whichever queue {@see HomeRoute} sent them to. This
 * adds an overview without changing that landing priority (a separate
 * decision), reachable from the Overview navigation group like the
 * Client/Partner and Supplier dashboards.
 *
 * Every card is a plain count against the same permission the screen it links
 * to already requires, so a viewer never sees a figure for a queue they could
 * not otherwise open — the dashboard adds no authorization surface of its
 * own. Money needs `report.view`, order counts `order.view`, and each area its
 * own view permission.
 *
 * The figures over time are one set ({@see Performance}): a total is the sum of
 * the line drawn under it, and the sentences beside it ({@see Insights}) are read
 * off the same numbers, so no two parts of the page can disagree. Somebody who
 * may see neither sales nor orders gets the work arriving day by day instead.
 */
class DashboardController extends Controller
{
    /**
     * Queues that get their card from {@see StaffQueue} rather than a bespoke
     * method. KYC, Supplier KYC and Supplier listings keep their own cards above.
     *
     * @var array<int, StaffQueue>
     */
    protected const QUEUE_CARDS = [
        StaffQueue::SupplierListingLot,
        StaffQueue::SupplierStockUpdate,
        StaffQueue::AccountWithdrawal,
        StaffQueue::SupplierWithdrawal,
        StaffQueue::OrderReturn,
        StaffQueue::RefundRequest,
        StaffQueue::WebsiteRequest,
        // No deletion cards: Banij no longer deletes accounts (config/accounts.php).
    ];

    public function __invoke(
        Request $request,
        PendingActivationQuery $pendingActivations,
        DailyOrderVolume $orderVolume,
        SubmissionVolume $submissionVolume,
        OrderMetrics $orders,
        BanijRevenueMetrics $revenue,
        PlatformPanels $panels,
    ): Response {
        $user = $this->actor($request);
        // Only staff who may look across partners can narrow to one; anyone
        // else always sees the platform as a whole (or, for most, nothing).
        $filters = DashboardFilters::fromRequest($this->mayFilterByPartner($user) ? $request : $request->duplicate($request->except(['partner', 'website'])));

        $cards = array_values(array_filter([
            $this->kycCard($user),
            $this->activationsCard($user, $pendingActivations),
            $this->ordersCard($user),
            $this->supplierKycCard($user),
            $this->supplierListingsCard($user),
            ...array_map(fn (StaffQueue $queue) => $this->queueCard($user, $queue), self::QUEUE_CARDS),
            ...$this->operationalCards($user),
        ]));

        $finance = $this->may($user, PermissionModule::Report);
        $viewsOrders = $this->may($user, PermissionModule::Order);

        $trend = array_values(array_filter([
            $user->can(PermissionCatalogue::name(PermissionModule::Order, PermissionAction::View))
                ? $orderVolume->series()
                : null,
            $submissionVolume->series($user),
        ]));

        return Inertia::render('admin/dashboard', [
            'greeting' => $this->greeting($user),
            'attention' => array_sum(array_column($cards, 'value')),
            'cards' => $cards,
            'trend' => $trend === [] ? null : $trend,
            // Said up front, so the page never draws one chart to take it away for the other.
            'hasPerformance' => $finance || $viewsOrders,

            // The business overview: one set of filters every part obeys, loaded in
            // a few requests side by side so a slow or failing part never holds
            // up the rest.
            'filters' => $filters->toArray(),
            'filterOptions' => $this->mayFilterByPartner($user) ? $this->filterOptions($filters) : ['partners' => [], 'websites' => []],
            'today' => Inertia::defer(fn () => $this->safely(fn () => $this->today($finance, $viewsOrders, $filters, $orders, $revenue)), 'today'),
            ...$this->performance($user, $finance, $viewsOrders, $filters, $orders, $revenue, $panels),
            'panels' => Inertia::defer(fn () => $this->panels($user, $filters, $panels), 'panels'),
            'lists' => Inertia::defer(fn () => $this->safely(fn () => $this->lists($user, $filters, $orders)), 'lists'),
        ]);
    }

    /**
     * Today and this month, whatever period the page is showing.
     *
     * @return array<string, mixed>
     */
    protected function today(bool $finance, bool $viewsOrders, DashboardFilters $filters, OrderMetrics $orders, BanijRevenueMetrics $revenue): array
    {
        if (! $finance && ! $viewsOrders) {
            return [];
        }

        $today = $orders->placedKpis($filters->over('today'));

        return array_filter([
            'sales' => $finance ? $today['gmv_placed'] : null,
            'orders' => $viewsOrders ? $today['orders'] : null,
            'gross_profit' => $finance ? $revenue->summary($filters->over('today'))['total'] : null,
            'month' => $finance ? $orders->placedKpis($filters->over('this_month'))['gmv_placed'] : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * The figures over time, where the orders stand, what Banij made and what it
     * adds up to — one request, as each is read off the same numbers.
     *
     * @return array<string, mixed>
     */
    protected function performance(User $user, bool $finance, bool $viewsOrders, DashboardFilters $filters, OrderMetrics $orders, BanijRevenueMetrics $revenue, PlatformPanels $panels): array
    {
        $loaded = [];

        $overTime = function () use (&$loaded, $finance, $viewsOrders, $filters, $orders, $revenue): array {
            return $loaded['over_time'] ??= $this->overTime($finance, $viewsOrders, $filters, $orders, $revenue);
        };
        $stages = function () use (&$loaded, $filters, $orders): array {
            return $loaded['stages'] ??= $orders->stages($filters);
        };

        return [
            'performance' => Inertia::defer(fn () => $this->safely(fn () => $overTime()['performance']), 'performance'),
            'revenue' => Inertia::defer(fn () => $this->safely(fn () => $overTime()['revenue']), 'performance'),
            'stages' => Inertia::defer(fn () => $this->safely(fn () => $viewsOrders ? $stages() : []), 'performance'),
            'insights' => Inertia::defer(fn () => $this->safely(function () use ($user, $finance, $viewsOrders, $filters, $orders, $panels, $overTime, $stages): array {
                $performance = $overTime()['performance'];
                $insights = (new Insights)->sales($performance);

                if ($viewsOrders) {
                    $insights->deliveries($stages());
                }

                // Who carries the platform, and who sells nothing: only while looking at all of it.
                if ($filters->accountId === null && $filters->websiteId === null) {
                    $insights->partners(
                        $finance ? $orders->topPartners($filters, 2) : [],
                        $performance,
                        $this->may($user, PermissionModule::Account) ? $panels->partnersWithoutSales($filters) : 0,
                    );
                }

                return ['items' => $insights->toArray()];
            }), 'performance'),
        ];
    }

    /**
     * @return array{performance: array{granularity: string, measures: list<array<string, mixed>>}, revenue: array<string, mixed>}
     */
    protected function overTime(bool $finance, bool $viewsOrders, DashboardFilters $filters, OrderMetrics $orders, BanijRevenueMetrics $revenue): array
    {
        if (! $finance && ! $viewsOrders) {
            return ['performance' => ['granularity' => Timeline::for($filters)->unit, 'measures' => []], 'revenue' => []];
        }

        $first = array_filter([$orders->firstPlacedAt($filters), $finance ? $revenue->firstFeeAt($filters) : null]);
        $timeline = Timeline::for($filters, $first === [] ? null : min($first));
        $before = $timeline->before($filters);
        $both = fn (callable $read): array => [
            $read($filters->start, $filters->end),
            $before === null ? null : $read($filters->previousStart, $filters->previousEnd),
        ];
        $words = fn (string $key) => [__("dashboard.admin.metrics.{$key}"), __("dashboard.admin.metrics.{$key}_hint")];

        $performance = new Performance($timeline, $before);
        $made = [];

        [$placed, $placedBefore] = $both(fn ($from, $to) => $orders->placedOverTime($filters, $timeline, $from, $to));

        if ($finance) {
            [$delivered, $deliveredBefore] = $both(fn ($from, $to) => $orders->deliveredOverTime($filters, $timeline, $from, $to));
            [$pieces, $piecesBefore] = $both(fn ($from, $to) => $revenue->overTime($filters, $timeline, $from, $to));

            $performance
                ->money('sales', ...$words('sales'), now: $placed['sales'], then: $placedBefore['sales'] ?? null)
                ->money('delivered', ...$words('delivered'), now: $delivered['sales'], then: $deliveredBefore['sales'] ?? null)
                ->money('gross_profit', ...$words('gross_profit'), now: BanijRevenueMetrics::together($pieces), then: $piecesBefore === null ? null : BanijRevenueMetrics::together($piecesBefore));

            $made = $revenue->present(array_map(Performance::sum(...), $pieces), $piecesBefore === null ? null : array_map(Performance::sum(...), $piecesBefore));
        }

        if ($viewsOrders) {
            $performance->count('orders', ...$words('orders'), now: $placed['orders'], then: $placedBefore['orders'] ?? null);
        }

        if ($finance) {
            $performance->average('average_order', ...$words('average_order'), amounts: $placed['sales'], counts: $placed['orders'], amountsBefore: $placedBefore['sales'] ?? null, countsBefore: $placedBefore['orders'] ?? null);
        }

        return ['performance' => $performance->toArray(), 'revenue' => $made];
    }

    /**
     * One summary per area the viewer may open, each computed on its own: a
     * failure in one becomes an error card, never a broken dashboard.
     *
     * @return array<string, mixed>
     */
    protected function panels(User $user, DashboardFilters $filters, PlatformPanels $panels): array
    {
        $allowed = [
            'partners' => $this->may($user, PermissionModule::Account),
            'websites' => $this->may($user, PermissionModule::Website),
            'customers' => $this->may($user, PermissionModule::Order),
            'payments' => $this->may($user, PermissionModule::Payment),
            'wallets' => $this->may($user, PermissionModule::Wallet),
            'couriers' => $this->may($user, PermissionModule::Courier),
            'inventory' => $this->may($user, PermissionModule::Inventory),
            'suppliers' => $this->may($user, PermissionModule::Supplier),
            'packages' => $this->may($user, PermissionModule::Package),
            'referrals' => $this->may($user, PermissionModule::Referral),
            'sms' => SmsSettingsPolicy::canView($user),
            'support' => $user->can(PermissionCatalogue::name(PermissionModule::Support, PermissionAction::Assign)),
            'administration' => $user->can(PermissionCatalogue::name(PermissionModule::Audit, PermissionAction::ViewAuditLogs)),
            'health' => BrandingPolicy::canManage($user),
        ];

        $out = [];

        foreach (array_keys(array_filter($allowed)) as $panel) {
            $out[$panel] = $this->safely(fn () => match ($panel) {
                'inventory' => $panels->inventory(),
                'health' => $panels->health(),
                default => $panels->{$panel}($filters),
            });
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    protected function lists(User $user, DashboardFilters $filters, OrderMetrics $orders): array
    {
        $finance = $this->may($user, PermissionModule::Report);

        return array_filter([
            'top_partners' => $finance ? $orders->topPartners($filters) : null,
            'best_sellers' => $finance ? $orders->bestSellers($filters) : null,
            'recent_orders' => $this->may($user, PermissionModule::Order) ? $orders->recent($filters, 6) : null,
            'recent_payments' => $this->may($user, PermissionModule::Payment) ? $this->recentPayments($filters) : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function recentPayments(DashboardFilters $filters): array
    {
        return array_values(DB::table('payments')
            ->leftJoin('business_accounts', 'business_accounts.id', '=', 'payments.business_account_id')
            ->whereIn('payments.status', ['paid', 'partially_refunded', 'refunded', 'failed', 'reconciliation_required'])
            ->when($filters->accountId !== null, fn ($q) => $q->where('payments.business_account_id', $filters->accountId))
            ->when($filters->websiteId !== null, fn ($q) => $q->where('payments.website_id', $filters->websiteId))
            ->orderByDesc('payments.id')
            ->limit(6)
            ->get(['payments.reference', 'payments.purpose', 'payments.status', 'payments.gateway', 'payments.amount', 'payments.currency_code', 'payments.created_at', 'business_accounts.name as partner'])
            ->map(fn ($row) => [
                'reference' => (string) $row->reference,
                'partner' => $row->partner === null ? null : (string) $row->partner,
                'purpose' => __('dashboard.admin.purposes.'.$row->purpose),
                'status' => (string) $row->status,
                'status_label' => __('status.payment.'.$row->status),
                'status_tone' => PaymentStatus::tryFrom((string) $row->status)?->tone() ?? 'neutral',
                'gateway' => $row->gateway === null ? null : strtoupper((string) $row->gateway),
                'amount' => Metric::money(Metric::decimal($row->amount))['formatted'],
                'at' => CarbonImmutable::parse((string) $row->created_at)->toIso8601String(),
            ])
            ->all());
    }

    /**
     * Partners and websites to filter by. Only names; a large list is trimmed.
     *
     * @return array{partners: list<array{value: string, label: string}>, websites: list<array{value: string, label: string}>}
     */
    protected function filterOptions(DashboardFilters $filters): array
    {
        return [
            'partners' => array_values(DB::table('business_accounts')->orderBy('name')->limit(1000)->get(['public_id', 'name'])
                ->map(fn ($row) => ['value' => (string) $row->public_id, 'label' => (string) $row->name])->all()),
            'websites' => array_values(DB::table('websites')
                ->when($filters->accountId !== null, fn ($q) => $q->where('business_account_id', $filters->accountId))
                ->orderBy('name')->limit(1000)->get(['public_id', 'name'])
                ->map(fn ($row) => ['value' => (string) $row->public_id, 'label' => (string) $row->name])->all()),
        ];
    }

    /**
     * Work waiting beyond the staff queues: stock, money, stores, jobs, tickets.
     *
     * @return list<array{key: string, label: string, value: int, href: string}>
     */
    protected function operationalCards(User $user): array
    {
        $cards = [];
        $card = fn (string $key, int $value, string $href) => ['key' => $key, 'label' => __('dashboard.admin.cards.'.$key), 'value' => $value, 'href' => $href];

        if ($this->may($user, PermissionModule::Order)) {
            $cards[] = $card('orders_processing', DB::table('orders')->whereNotNull('placed_at')->whereIn('stage', ['confirmed', 'processing'])->count(), route('admin.orders.index'));
            // Orders standing too long in one stage (D58).
            $cards[] = $card('orders_stuck', app(StuckOrderThresholds::class)->counts()['total'], route('admin.orders.index', ['stuck' => 1]));
        }

        if ($this->may($user, PermissionModule::Inventory)) {
            $cards[] = $card('low_stock', DB::table('stock_items')->whereNull('deleted_at')->where('low_stock_threshold', '>', 0)->whereColumn('available', '<=', 'low_stock_threshold')->count(), route('admin.inventory.stock.index'));
        }

        if ($this->may($user, PermissionModule::Payment)) {
            $cards[] = $card('reconciliation', DB::table('payments')->where('status', 'reconciliation_required')->count(), route('admin.payments.index'));
        }

        if ($this->may($user, PermissionModule::Website)) {
            $cards[] = $card('failed_updates', (int) DB::query()->fromSub(
                DB::table('store_updates')->selectRaw('distinct on (website_id) website_id, status')->orderBy('website_id')->orderByDesc('created_at'),
                'latest',
            )->whereIn('status', ['failed', 'rolled_back', 'unreachable'])->count(), route('admin.store-updates.index'));
        }

        if ($user->can(PermissionCatalogue::name(PermissionModule::Support, PermissionAction::Assign))) {
            $cards[] = $card('support_unassigned', DB::table('support_tickets')->whereNull('assigned_to')->whereIn('status', ['open', 'in_progress', 'awaiting_reply'])->count(), route('admin.support.index', ['assignee' => 'none', 'status' => 'active']));
        }

        if (BrandingPolicy::canManage($user)) {
            $cards[] = $card('failed_jobs', DB::table('failed_jobs')->where('failed_at', '>=', CarbonImmutable::now()->subDay())->count(), route('admin.system-health.index'));
        }

        return $cards;
    }

    /**
     * Whether this viewer may see the list of partners and websites and narrow
     * the dashboard to one: platform staff who may view partners, orders or
     * reports. Never a business identity.
     */
    protected function mayFilterByPartner(User $user): bool
    {
        return ! CatalogPolicy::isBusinessIdentity($user)
            && ($this->may($user, PermissionModule::Account) || $this->may($user, PermissionModule::Order) || $this->may($user, PermissionModule::Report));
    }

    protected function may(User $user, PermissionModule $module): bool
    {
        return $user->can(PermissionCatalogue::name($module, PermissionAction::View));
    }

    /**
     * Run one widget; if it fails, report it and send an error state instead.
     *
     * @param  callable(): array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    protected function safely(callable $widget): array
    {
        try {
            return $widget();
        } catch (Throwable $exception) {
            report($exception);

            return ['error' => true];
        }
    }

    /**
     * One pending-count card for a staff queue, or null when the viewer could
     * not open that queue's screen — the card never shows a figure for work its
     * viewer is not allowed to see.
     *
     * @return array{key: string, label: string, value: int, href: string}|null
     */
    protected function queueCard(User $user, StaffQueue $queue): ?array
    {
        if (! $queue->mayBeSeenBy($user)) {
            return null;
        }

        return [
            'key' => $queue->cardKey(),
            'label' => __('dashboard.admin.cards.'.$queue->cardKey()),
            'value' => $queue->waiting()->count(),
            'href' => $queue->route(),
        ];
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }

    /**
     * @return array{name: string, period: string}
     */
    protected function greeting(User $user): array
    {
        $hour = (int) now()->format('G');

        return [
            'name' => explode(' ', trim($user->name))[0],
            'period' => match (true) {
                $hour < 12 => 'morning',
                $hour < 17 => 'afternoon',
                default => 'evening',
            },
        ];
    }

    /**
     * @return array{key: string, label: string, value: int, href: string}|null
     */
    protected function kycCard(User $user): ?array
    {
        if (! $user->can(PermissionCatalogue::name(PermissionModule::Kyc, PermissionAction::View))) {
            return null;
        }

        // Mirrors KycStatus::awaitsReview() — a reviewer still has to act on
        // Submitted or UnderReview, and nothing else.
        $count = KycSubmission::query()
            ->whereIn('status', [KycStatus::Submitted->value, KycStatus::UnderReview->value])
            ->count();

        return [
            'key' => 'kyc',
            'label' => __('dashboard.admin.cards.kyc'),
            'value' => $count,
            'href' => route('admin.kyc.index'),
        ];
    }

    /**
     * @return array{key: string, label: string, value: int, href: string}|null
     */
    protected function activationsCard(User $user, PendingActivationQuery $query): ?array
    {
        if (! $user->can(PermissionCatalogue::name(PermissionModule::Account, PermissionAction::View))) {
            return null;
        }

        return [
            'key' => 'activations',
            'label' => __('dashboard.admin.cards.activations'),
            'value' => $query->builder()->count(),
            'href' => route('admin.activations.index'),
        ];
    }

    /**
     * @return array{key: string, label: string, value: int, href: string}|null
     */
    protected function ordersCard(User $user): ?array
    {
        if (! $user->can(PermissionCatalogue::name(PermissionModule::Order, PermissionAction::View))) {
            return null;
        }

        $count = Order::query()
            ->where('status', OrderStatus::PendingConfirmation->value)
            ->count();

        return [
            'key' => 'orders',
            'label' => __('dashboard.admin.cards.orders'),
            'value' => $count,
            'href' => route('admin.orders.index'),
        ];
    }

    /**
     * @return array{key: string, label: string, value: int, href: string}|null
     */
    protected function supplierKycCard(User $user): ?array
    {
        if (! $user->can(PermissionCatalogue::name(PermissionModule::SupplierKyc, PermissionAction::View))) {
            return null;
        }

        $count = SupplierKycSubmission::query()
            ->whereIn('status', [SupplierKycStatus::Submitted->value, SupplierKycStatus::UnderReview->value])
            ->count();

        return [
            'key' => 'supplier_kyc',
            'label' => __('dashboard.admin.cards.supplier_kyc'),
            'value' => $count,
            'href' => route('admin.suppliers.index'),
        ];
    }

    /**
     * @return array{key: string, label: string, value: int, href: string}|null
     */
    protected function supplierListingsCard(User $user): ?array
    {
        if (! $user->can(PermissionCatalogue::name(PermissionModule::SupplierListing, PermissionAction::View))) {
            return null;
        }

        $count = SupplierProductListing::query()
            ->whereIn('status', [ListingStatus::Submitted->value, ListingStatus::UnderReview->value])
            ->count();

        return [
            'key' => 'supplier_listings',
            'label' => __('dashboard.admin.cards.supplier_listings'),
            'value' => $count,
            'href' => route('admin.supplier-listings.index'),
        ];
    }
}
