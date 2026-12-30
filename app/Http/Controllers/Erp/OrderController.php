<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\ExternalStore\ExternalOrderStatusDisplay;
use App\Domain\ExternalStore\Models\ExternalOrder;
use App\Domain\ExternalStore\Models\ExternalOrderItem;
use App\Domain\Order\Enums\AdminOrderTab;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\BusinessOrderIndex;
use App\Domain\Order\Queries\CreatableStorefronts;
use App\Domain\Order\Queries\OrderTimeline;
use App\Domain\Order\Queries\PartnerOrderEditor;
use App\Domain\Order\Queries\PartnerOrderQuickView;
use App\Domain\Order\Queries\SellsToCustomers;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Risk\Queries\CustomerSuccessRates;
use App\Domain\Risk\RiskSettings;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The business's orders, from every source, in one place (D29): all of them,
 * or one of its two lists (D68) — storefront orders (its websites and
 * connected stores) or its own wholesale orders.
 *
 * Read-only, and the reader needs `order:view` in their own account. Every
 * query starts from that account; an order of another business is not found.
 * An external order is the store's own record: no Banij action changes it.
 */
class OrderController extends Controller
{
    use ResolvesBusinessAccount;

    public const PER_PAGE = 25;

    public function __construct(
        protected BusinessOrderIndex $orders,
        protected OrderTimeline $timeline,
        protected CreatableStorefronts $creatable,
    ) {}

    /**
     * All orders, or one list of them (D68): storefront orders or wholesale
     * orders, each with its own way of adding one. Each list has its own
     * address — /orders/storefront and /orders/wholesale — and the older
     * ?section= address moves there.
     */
    public function index(Request $request, CustomerSuccessRates $successRates, RiskSettings $risk, Entitlements $entitlements, SellsToCustomers $sellsToCustomers): Response|RedirectResponse
    {
        if ($request->route('section') === null && is_string($section = $request->query('section'))) {
            $route = ['store' => 'orders.storefront', 'wholesale' => 'orders.wholesale'][$section] ?? 'orders.index';

            return redirect()->route($route, $request->except('section'), 301);
        }

        $account = $this->readerAccount($request);
        $filters = $this->filters($request);
        $sells = $sellsToCustomers->allows($account);

        // A business that only buys at wholesale has the one list, under its own name.
        if (! $sells && $filters['section'] !== 'wholesale') {
            return redirect()->route('orders.wholesale', $request->except(['section', 'source', 'store']));
        }

        // A source from the other list is not this list's.
        if ($filters['section'] !== null && $filters['source'] !== null && ! in_array($filters['source'], BusinessOrderIndex::SECTIONS[$filters['section']], true)) {
            $filters['source'] = null;
        }
        $orders = $this->orders->paginate($account, $filters, self::PER_PAGE);

        // Each order's delivery number, as the couriers last rated it (D47) — a
        // storefront customer's, or the business's own on a wholesale order —
        // like the admin list: only while staff let Partners see customer history.
        if ($risk->on('partner_history')) {
            $models = Order::query()
                ->where('business_account_id', $account->id)
                ->whereIn('public_id', collect($orders->items())->whereIn('kind', ['website', 'wholesale'])->pluck('id')->all())
                ->get();
            $rates = $successRates->for($models);
            $byPublicId = $models->mapWithKeys(fn (Order $order) => [$order->public_id => $rates[$order->id] ?? null])->all();

            $orders->through(fn (array $row) => [...$row, 'success_rate' => $byPublicId[$row['id']] ?? null]);
        }

        return Inertia::render('orders/index', [
            'orders' => $orders,
            'filters' => $filters,
            'sells_to_customers' => $sells,
            // All orders and each list, with how many each would show under the other filters.
            'section_counts' => $this->orders->sectionCounts($account, $filters),
            // One tile per stage (D50), as Banij staff's list has, with how many each would show.
            'tabs' => AdminOrderTab::board(),
            'counts' => $this->orders->stageCounts($account, $filters),
            'options' => [
                ...$this->orders->options($account),
                'sources' => array_map(fn (string $source) => [
                    'value' => $source,
                    'label' => __('orders.unified.sources.'.$source),
                ], BusinessOrderIndex::SOURCES),
            ],
            // The "New order" page: only the storefronts this person may take an order on.
            'creatable_storefronts' => $request->user() instanceof User ? $this->creatable->for($request->user(), $account->id) : [],
            'create_urls' => [
                ...$this->creatable->urls(),
                // Buying wholesale, for a business whose package allows it.
                'wholesale' => $account->canTransact() && $entitlements->allows($account, PackageFeature::WholesaleEnabled)
                    ? route('catalog.index')
                    : null,
            ],
        ]);
    }

    /**
     * The filtered list as CSV, this account's rows only. Cells that a
     * spreadsheet would run as a formula are neutralised.
     */
    public function export(Request $request): StreamedResponse
    {
        $account = $this->readerAccount($request);
        $filters = $this->filters($request);
        $rows = $this->orders->rows($account, $filters);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            // A byte-order mark, so a spreadsheet opens Bangla names as Bangla (D6).
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(fn (string $column) => __('orders.unified.csv.'.$column), [
                'number', 'source', 'store', 'customer', 'phone', 'total', 'currency',
                'payment', 'status', 'fulfillment', 'delivery', 'placed_at',
            ]));

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn (mixed $value) => $this->cell($value), [
                    $row['number'],
                    $row['kind_label'],
                    $row['store'],
                    $row['customer'],
                    $row['customer_phone'],
                    $row['total']['amount'] ?? null,
                    $row['total']['currency'] ?? null,
                    $row['payment_label'],
                    $row['status_label'],
                    $row['fulfillment']['label'] ?? null,
                    $row['delivery']['label'] ?? null,
                    $row['placed_at'],
                ]));
            }

            fclose($out);
        }, 'orders-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * One order for the list's "View" drawer: the same shape for a store
     * order, a wholesale purchase and an external store's order. Found only
     * through the reader's own account; anything else is a 404.
     */
    public function quickView(Request $request, string $kind, string $order, PartnerOrderQuickView $view, PartnerOrderEditor $editor): JsonResponse
    {
        $account = $this->readerAccount($request);

        if ($kind === 'external') {
            $found = ExternalOrder::query()
                ->where('business_account_id', $account->id)
                ->where('public_id', $order)
                ->firstOrFail();

            return new JsonResponse(['data' => $view->external($found)]);
        }

        $found = Order::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $order)
            ->whereIn('source', $kind === 'website'
                ? [OrderSource::Website->value, OrderSource::Exchange->value]
                : [OrderSource::ErpWholesale->value])
            ->firstOrFail();

        $website = $kind === 'website' && $found->website_id !== null ? Website::query()->withManualChannel()->find($found->website_id) : null;
        $user = $request->user();

        return new JsonResponse(['data' => $view->order(
            $found,
            $kind === 'website'
                ? $editor->for($found, $user instanceof User && $website !== null && Gate::forUser($user)->allows('manage', $website))
                // A wholesale order is edited as on its own page: by whoever may
                // cancel it, through the wholesale details address.
                : $editor->for(
                    $found,
                    $user instanceof User && Gate::forUser($user)->allows('cancel', $found),
                    route('wholesale.orders.details', $found->public_id),
                ),
        )]);
    }

    public function showExternal(Request $request, string $order): Response
    {
        $account = $this->readerAccount($request);

        /** @var ExternalOrder|null $found */
        $found = ExternalOrder::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $order)
            ->with(['store', 'items', 'events', 'externalCustomer'])
            ->first();

        abort_if($found === null, 404);

        return Inertia::render('orders/external', [
            'order' => $this->externalDetail($found),
            'timeline' => $this->timeline->forExternalOrder($found),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function externalDetail(ExternalOrder $order): array
    {
        $customer = $order->externalCustomer;

        return [
            'id' => $order->public_id,
            'number' => $order->order_number,
            'external_id' => $order->external_id,
            'platform' => $order->platform->label(),
            'store' => [
                'id' => $order->store->public_id,
                'name' => $order->store->name,
                'status' => $order->store->status->value,
                'status_label' => $order->store->status->label(),
                'status_tone' => $order->store->status->tone(),
            ],
            'status' => $order->source_status,
            'status_label' => ExternalOrderStatusDisplay::label($order->source_status),
            'status_tone' => ExternalOrderStatusDisplay::tone($order->source_status),
            'payment_status' => $order->payment_status,
            'payment_label' => ExternalOrderStatusDisplay::label($order->payment_status),
            'payment_tone' => ExternalOrderStatusDisplay::tone($order->payment_status),
            'payment_method' => $order->payment_method,
            'placed_at' => $order->placed_at->toIso8601String(),
            'source_updated_at' => $order->source_updated_at?->toIso8601String(),
            'last_synced_at' => $order->last_synced_at->toIso8601String(),
            'customer' => [
                'id' => $customer?->public_id,
                'name' => $order->customer['name'] ?? null,
                'phone' => $order->customer['phone'] ?? null,
                'email' => $order->customer['email'] ?? null,
            ],
            'shipping_address' => $order->shipping_address,
            'billing_address' => $order->billing_address,
            'note' => $order->note,
            'cancel_reason' => $order->cancel_reason,
            'coupon_code' => $order->coupon_code,
            'totals' => [
                'subtotal' => $order->subtotal->jsonSerialize(),
                'discount' => $order->discount->jsonSerialize(),
                'shipping' => $order->shipping_total->jsonSerialize(),
                'tax' => $order->tax->jsonSerialize(),
                'total' => $order->total->jsonSerialize(),
                'paid' => $order->paid_total?->jsonSerialize(),
            ],
            'lines' => $order->items->map(fn (ExternalOrderItem $item) => [
                'line' => $item->line_number,
                'name' => $item->name,
                'sku' => $item->sku,
                'variant' => $item->variant_label,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price->jsonSerialize(),
                'total' => $item->line_total->jsonSerialize(),
            ])->all(),
        ];
    }

    /**
     * @return array{search: string|null, source: string|null, store: string|null, status: string|null, payment: string|null, from: string|null, to: string|null, sort: string, direction: string, section: string|null}
     */
    protected function filters(Request $request): array
    {
        $text = fn (string $key, int $max) => ($value = trim($request->string($key)->toString())) === '' ? null : mb_substr($value, 0, $max);
        $date = fn (string $key) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->string($key)->toString()) === 1
            ? $request->string($key)->toString()
            : null;

        $source = $request->string('source')->toString();
        $sort = $request->string('sort')->toString();
        // The list's own address names it; the query is the older way.
        $routeSection = $request->route('section');
        $section = is_string($routeSection) ? $routeSection : $request->string('section')->toString();

        return [
            'search' => $text('search', 120),
            'source' => in_array($source, BusinessOrderIndex::SOURCES, true) ? $source : null,
            'store' => $text('store', 64),
            'status' => $text('status', 40),
            'payment' => $text('payment', 40),
            'from' => $date('from'),
            'to' => $date('to'),
            'sort' => array_key_exists($sort, BusinessOrderIndex::SORTS) ? $sort : 'placed_at',
            'direction' => $request->string('direction')->toString() === 'asc' ? 'asc' : 'desc',
            'section' => array_key_exists($section, BusinessOrderIndex::SECTIONS) ? $section : null,
        ];
    }

    /**
     * A value a spreadsheet will not run: anything starting like a formula is
     * prefixed so it is read as text.
     */
    protected function cell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }

    protected function readerAccount(Request $request): BusinessAccount
    {
        $account = $this->businessAccountFor($request);

        $user = $request->user();

        abort_unless($user instanceof User && ($user->accountRole()?->hasPermission(AccountPermission::ViewOrders) ?? false), 403);

        return $account;
    }
}
