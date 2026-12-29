<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Order\Enums\AdminOrderTab;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderPrint;
use App\Domain\Order\StuckOrderThresholds;
use App\Domain\Website\Models\Website;
use App\Support\Search\Search;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * The platform's order list (§18.4, §18.5): every order from every source,
 * found by status tab, by what staff know about it, and in the order they ask.
 *
 * Filtering, counting, sorting and paging all happen in the database. The tab
 * counts are read with the same filters as the list except the tab and the
 * single status, so a count always says how many orders that tab would show.
 *
 * Everything a filter takes from the request is normalised in
 * {@see self::filters()} first: an unknown value is dropped, never passed on.
 */
class AdminOrderIndex
{
    public function __construct(protected StuckOrderThresholds $stuck) {}

    /** Sortable columns, by the column key the table sends. */
    public const SORTS = [
        'reference' => 'orders.reference',
        'total' => 'orders.total',
        'placed' => 'orders.placed_at',
    ];

    /** Printed or not yet, as the filter offers it: `{kind}_printed` / `{kind}_unprinted`. */
    public const PRINTING = ['invoice_printed', 'invoice_unprinted', 'label_printed', 'label_unprinted'];

    /** How an order is paid for, as the filter offers it. */
    public const METHODS = ['cod', 'online', 'partner_gateway'];

    /**
     * The two sections of the list: orders taken on a Partner's storefront,
     * and wholesale — every other order, which Banij sells under its own name.
     */
    public const SECTIONS = ['store', 'wholesale'];

    /**
     * @return array{tab: string, search: string|null, status: string|null, source: string|null, website: string|null, partner: string|null, payment: string|null, method: string|null, courier: string|null, tracking: string|null, product: string|null, district: string|null, area: string|null, from: string|null, to: string|null, printing: string|null, section: string|null, sort: string|null, direction: string, stuck: bool}
     */
    public static function filters(Request $request): array
    {
        $text = function (string $key, int $max = 120) use ($request): ?string {
            $value = trim($request->string($key)->toString());

            return $value === '' ? null : mb_substr($value, 0, $max);
        };
        $publicId = function (string $key) use ($request): ?string {
            $value = trim($request->string($key)->toString());

            return preg_match('/^[0-9A-Za-z]{26}$/', $value) === 1 ? $value : null;
        };
        $date = function (string $key) use ($request): ?string {
            $value = $request->string($key)->toString();

            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : null;
        };
        $sort = $request->string('sort')->toString();
        $courier = $request->string('courier')->toString();
        $district = $request->string('district')->toString();

        return [
            'tab' => (AdminOrderTab::tryFrom($request->string('tab')->toString()) ?? AdminOrderTab::All)->value,
            'search' => $text('search'),
            'status' => OrderStatus::tryFrom($request->string('status')->toString())?->value,
            'source' => OrderSource::tryFrom($request->string('source')->toString())?->value,
            // One storefront, by its public id: the link from a website's own admin page.
            'website' => $publicId('website'),
            // One Partner, by its public id (what the Store Orders list filtered by).
            'partner' => $publicId('partner'),
            'payment' => OrderPaymentState::tryFrom($request->string('payment')->toString())?->value,
            'method' => in_array($request->string('method')->toString(), self::METHODS, true) ? $request->string('method')->toString() : null,
            'courier' => preg_match('/^[a-z0-9_]{1,40}$/', $courier) === 1 ? $courier : null,
            'tracking' => $text('tracking', 80),
            'product' => $text('product', 120),
            // A district by the directory's own source id, never a database id.
            'district' => preg_match('/^[0-9A-Za-z_-]{1,40}$/', $district) === 1 ? $district : null,
            'area' => DeliveryArea::tryFrom($request->string('area')->toString())?->value,
            'from' => $date('from'),
            'to' => $date('to'),
            'printing' => in_array($request->string('printing')->toString(), self::PRINTING, true) ? $request->string('printing')->toString() : null,
            // The list's own address names it; the query is the older way.
            'section' => in_array($section = is_string($request->route('section')) ? $request->route('section') : $request->string('section')->toString(), self::SECTIONS, true) ? $section : null,
            'sort' => array_key_exists($sort, self::SORTS) ? $sort : null,
            'direction' => $request->string('direction')->toString() === 'asc' ? 'asc' : 'desc',
            // Only the orders standing too long in their stage (D58).
            'stuck' => $request->boolean('stuck'),
        ];
    }

    /**
     * One page of the list.
     *
     * @param  array{tab: string, search: string|null, status: string|null, source: string|null, website: string|null, partner: string|null, payment: string|null, method: string|null, courier: string|null, tracking: string|null, product: string|null, district: string|null, area: string|null, from: string|null, to: string|null, printing: string|null, section: string|null, sort: string|null, direction: string, stuck: bool}  $filters
     * @return LengthAwarePaginator<int, Order>
     */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        $query = $this->filtered($filters)
            // A tab is a stage (D50); "All" shows every order.
            ->when(AdminOrderTab::from($filters['tab'])->stage(), fn (Builder $query, OrderStage $stage) => $query->where('orders.stage', $stage->value))
            ->when($filters['status'] !== null, fn (Builder $query) => $query->where('orders.status', $filters['status']))
            // On "All" a status means its home tab's, so it finds what that tab's own box says.
            ->when($filters['status'] !== null && $filters['tab'] === AdminOrderTab::All->value, fn (Builder $query) => $query->where('orders.stage', OrderStatus::from((string) $filters['status'])->homeStage()->value))
            ->select('orders.*')
            ->with([
                'businessAccount:id,name',
                'payment:id,status,gateway,gateway_ownership',
                'storefrontProfit:id,order_id,status',
                'website:id,name',
                'shipments:id,order_id,courier_provider_id,tracking_number,external_id,status',
                'shipments.courierProvider:id,code,name',
            ]);

        if ($filters['sort'] !== null) {
            $query->orderBy(self::SORTS[$filters['sort']], $filters['direction'] === 'asc' ? 'asc' : 'desc');
        } else {
            // What somebody has to act on first: held orders, then waiting ones.
            $query->orderByRaw("CASE orders.status WHEN 'on_hold' THEN 0 WHEN 'payment_pending' THEN 1 ELSE 2 END")
                ->orderByDesc('orders.placed_at');
        }

        /** @var LengthAwarePaginator<int, Order> $page */
        $page = $query->orderByDesc('orders.id')->paginate($perPage)->withQueryString();

        return $page;
    }

    /**
     * How many orders each tab would show under the current filters.
     *
     * One grouped read over the statuses, folded into tabs here — not one
     * count per tab.
     *
     * @param  array{tab: string, search: string|null, status: string|null, source: string|null, website: string|null, partner: string|null, payment: string|null, method: string|null, courier: string|null, tracking: string|null, product: string|null, district: string|null, area: string|null, from: string|null, to: string|null, printing: string|null, section: string|null, sort: string|null, direction: string, stuck: bool}  $filters
     * @return array<string, int>
     */
    public function counts(array $filters): array
    {
        $byStage = $this->filtered($filters)
            ->toBase()
            ->selectRaw('orders.stage as stage, count(*) as aggregate')
            ->groupBy('orders.stage')
            ->pluck('aggregate', 'stage')
            ->map(fn (mixed $count) => (int) $count);

        $counts = [];

        foreach (AdminOrderTab::cases() as $tab) {
            $stage = $tab->stage();
            $counts[$tab->value] = $stage === null ? (int) $byStage->sum() : (int) ($byStage[$stage->value] ?? 0);
        }

        return $counts;
    }

    /**
     * The statuses the "Any status" box offers (owner, 2026-12-26): only the
     * ones each section is managed by, and only those orders have now, each
     * with how many, under every other filter.
     *
     * A status belongs to one section, its home tab ({@see OrderStatus::homeStage()}),
     * and counts only the orders standing in it: a parcel the courier brought
     * back still reads In transit, but it is Returned's, and In transit is not
     * a status Returned is managed by. So a tab offers its own statuses, and
     * "All" offers every tab's, grouped by tab on the page, with the same
     * counts each tab's own box shows ({@see paginate()} finds them the same way).
     *
     * A status with no orders is left out, unless it is the one chosen, so the
     * box never offers a choice that shows nothing. They come in the order of
     * the tabs, then as the lifecycle declares them.
     *
     * @param  array{tab: string, search: string|null, status: string|null, source: string|null, website: string|null, partner: string|null, payment: string|null, method: string|null, courier: string|null, tracking: string|null, product: string|null, district: string|null, area: string|null, from: string|null, to: string|null, printing: string|null, section: string|null, sort: string|null, direction: string, stuck: bool}  $filters
     * @return list<array{value: string, count: int, group: string}>
     */
    public function statusOptions(array $filters): array
    {
        $rows = $this->filtered($filters)
            ->when(AdminOrderTab::from($filters['tab'])->stage(), fn (Builder $query, OrderStage $stage) => $query->where('orders.stage', $stage->value))
            ->toBase()
            ->selectRaw('orders.stage as stage, orders.status as status, count(*) as aggregate')
            ->groupBy('orders.stage', 'orders.status')
            ->get();

        // Orders standing in their status's home section; and every order, for a status chosen outside it.
        $home = [];
        $any = [];

        foreach ($rows as $row) {
            $status = OrderStatus::tryFrom((string) $row->status);

            if ($status === null) {
                continue;
            }

            $any[$status->value] = ($any[$status->value] ?? 0) + (int) $row->aggregate;

            if ($status->homeStage()->value === $row->stage) {
                $home[$status->value] = (int) $row->aggregate;
            }
        }

        $tabOrder = array_flip(array_map(fn (AdminOrderTab $tab) => $tab->value, AdminOrderTab::cases()));

        $statuses = array_values(array_filter(
            OrderStatus::cases(),
            fn (OrderStatus $status) => isset($home[$status->value]) || $filters['status'] === $status->value,
        ));

        // By tab, then as the lifecycle declares them within one tab.
        usort($statuses, fn (OrderStatus $a, OrderStatus $b) => $tabOrder[$a->homeStage()->value] <=> $tabOrder[$b->homeStage()->value]);

        return array_map(fn (OrderStatus $status) => [
            'value' => $status->value,
            'count' => $home[$status->value] ?? ($filters['tab'] === AdminOrderTab::All->value ? 0 : ($any[$status->value] ?? 0)),
            'group' => $status->homeStage()->value,
        ], $statuses);
    }

    /**
     * The sources the Source box offers: only those some order came from, in
     * the order the enum declares them (owner 2026-12-26). A source no order
     * has (Manual, API, Admin, today) would only offer an empty list; the one
     * chosen stays, so the box can always show what is in force.
     *
     * @return list<string>
     */
    public function sourcesInUse(?string $chosen): array
    {
        $used = array_flip(Order::query()->toBase()->distinct()->pluck('source')->map(fn (mixed $source) => (string) $source)->all());

        return array_values(array_map(
            fn (OrderSource $source) => $source->value,
            array_filter(OrderSource::cases(), fn (OrderSource $source) => isset($used[$source->value]) || $chosen === $source->value),
        ));
    }

    /**
     * How many orders each section would show under the other filters.
     *
     * @param  array{tab: string, search: string|null, status: string|null, source: string|null, website: string|null, partner: string|null, payment: string|null, method: string|null, courier: string|null, tracking: string|null, product: string|null, district: string|null, area: string|null, from: string|null, to: string|null, printing: string|null, section: string|null, sort: string|null, direction: string, stuck: bool}  $filters
     * @return array{all: int, store: int, wholesale: int}
     */
    public function sectionCounts(array $filters): array
    {
        $row = $this->filtered([...$filters, 'section' => null])
            ->toBase()
            ->selectRaw('count(*) as total, count(*) filter (where orders.source = ?) as store', [OrderSource::Website->value])
            ->first();

        $total = (int) ($row->total ?? 0);
        $store = (int) ($row->store ?? 0);

        return ['all' => $total, 'store' => $store, 'wholesale' => $total - $store];
    }

    /**
     * The choices the filters offer.
     *
     * @return array{partners: list<array{value: string, label: string}>, storefronts: list<array{value: string, label: string}>, couriers: list<array{value: string, label: string}>, districts: list<array{value: string, label: string}>}
     */
    public function options(string $locale): array
    {
        return [
            // For narrowing storefront orders: which Partner, which storefront.
            'partners' => array_values(BusinessAccount::query()
                ->whereIn('id', Website::query()->withManualChannel()->select('business_account_id'))
                ->orderBy('name')
                ->get(['public_id', 'name'])
                ->map(fn (BusinessAccount $account) => ['value' => $account->public_id, 'label' => $account->name])
                ->all()),
            'storefronts' => array_values(Website::query()->orderBy('name')->get(['public_id', 'name'])
                ->map(fn (Website $website) => ['value' => $website->public_id, 'label' => $website->name])
                ->all()),
            'couriers' => array_values(CourierProvider::query()->orderBy('name')->get(['code', 'name'])
                ->map(fn (CourierProvider $provider) => ['value' => $provider->code->value, 'label' => $provider->name])
                ->all()),
            'districts' => array_values(BdLocation::query()
                ->ofType(BdLocationType::District)
                ->where('is_active', true)
                ->orderBy('name_en')
                ->get(['source_id', 'name_en', 'name_bn'])
                ->map(fn (BdLocation $district) => [
                    'value' => $district->source_id,
                    'label' => $locale === 'bn' && $district->name_bn !== '' ? $district->name_bn : $district->name_en,
                ])
                ->all()),
        ];
    }

    /**
     * Every filter but the tab and the single status.
     *
     * @param  array{tab: string, search: string|null, status: string|null, source: string|null, website: string|null, partner: string|null, payment: string|null, method: string|null, courier: string|null, tracking: string|null, product: string|null, district: string|null, area: string|null, from: string|null, to: string|null, printing: string|null, section: string|null, sort: string|null, direction: string, stuck: bool}  $filters
     * @return EloquentBuilder<Order>
     */
    protected function filtered(array $filters): EloquentBuilder
    {
        $term = $filters['search'];
        $needsPayment = $filters['payment'] !== null || $filters['method'] !== null;
        $timezone = (string) config('app.timezone');

        return Order::query()
            ->when($filters['stuck'], fn (EloquentBuilder $query) => $this->stuck->scope($query))
            ->when($needsPayment, fn (Builder $query) => $query->leftJoin('payments as p', 'p.id', '=', 'orders.payment_id'))
            ->when($filters['section'] === 'store', fn (Builder $query) => $query->where('orders.source', OrderSource::Website->value))
            ->when($filters['section'] === 'wholesale', fn (Builder $query) => $query->where('orders.source', '!=', OrderSource::Website->value))
            ->when($filters['source'] !== null, fn (Builder $query) => $query->where('orders.source', $filters['source']))
            ->when($filters['website'] !== null, fn (Builder $query) => $query
                ->whereIn('orders.website_id', Website::query()->select('id')->where('public_id', $filters['website'])))
            ->when($filters['partner'] !== null, fn (Builder $query) => $query
                ->whereIn('orders.business_account_id', BusinessAccount::query()->select('id')->where('public_id', $filters['partner'])))
            ->when($filters['payment'] !== null, fn (Builder $query) => $query
                ->whereRaw('('.OrderPaymentState::sqlWithProfit('orders', 'p').') = ?', [$filters['payment']]))
            ->when($filters['method'] !== null, fn (Builder $query) => match ($filters['method']) {
                // The same reading as Order::isCashOnDelivery().
                'cod' => $query->where('orders.source', OrderSource::Website->value)
                    ->whereNotNull('orders.payment_id')
                    ->whereNull('p.gateway'),
                'partner_gateway' => $query->where('p.gateway_ownership', GatewayOwnership::Partner->value),
                default => $query->whereNotNull('p.gateway')
                    ->where(fn (Builder $inner) => $inner
                        ->whereNull('p.gateway_ownership')
                        ->orWhere('p.gateway_ownership', '!=', GatewayOwnership::Partner->value)),
            })
            ->when($filters['courier'] !== null, fn (Builder $query) => $query
                ->whereIn('orders.id', Shipment::query()->select('order_id')
                    ->whereIn('courier_provider_id', CourierProvider::query()->select('id')->where('code', $filters['courier']))))
            // A tracking number or consignment id, exactly: they are pasted whole.
            ->when($filters['tracking'] !== null, fn (Builder $query) => $query
                ->whereIn('orders.id', Shipment::query()->select('order_id')
                    ->where(fn (Builder $inner) => $inner
                        ->where('tracking_number', $filters['tracking'])
                        ->orWhere('external_id', $filters['tracking']))))
            // A product by its exact SKU, or by any part of its name, on a line the order still has.
            ->when($filters['product'] !== null, fn (Builder $query) => $query
                ->whereIn('orders.id', DB::table('order_items')->select('order_id')
                    ->whereNull('superseded_by_revision_id')
                    ->where(fn ($inner) => $inner
                        ->where('sku', $filters['product'])
                        ->orWhere('product_name', 'ilike', '%'.$this->escapeLike((string) $filters['product']).'%'))))
            ->when($filters['district'] !== null, fn (Builder $query) => $query
                ->whereIn('orders.delivery_district_id', BdLocation::query()->select('id')
                    ->ofType(BdLocationType::District)
                    ->where('source_id', $filters['district'])))
            ->when($filters['area'] !== null, fn (Builder $query) => $query->where('orders.delivery_area', $filters['area']))
            ->when($filters['from'] !== null, fn (Builder $query) => $query
                ->where('orders.placed_at', '>=', CarbonImmutable::parse((string) $filters['from'], $timezone)->startOfDay()))
            ->when($filters['to'] !== null, fn (Builder $query) => $query
                ->where('orders.placed_at', '<', CarbonImmutable::parse((string) $filters['to'], $timezone)->addDay()->startOfDay()))
            ->when($filters['printing'] !== null, function (Builder $query) use ($filters) {
                [$kind, $state] = explode('_', (string) $filters['printing'], 2);
                $printed = OrderPrint::query()->select('order_id')->where('kind', $kind);

                return $state === 'printed'
                    ? $query->whereIn('orders.id', $printed)
                    : $query->whereNotIn('orders.id', $printed);
            })
            ->when($term !== null, fn (Builder $query) => Search::in($query, $term, [
                Search::code('orders.reference'),
                Search::code('orders.storefront_order_reference'),
                // The partner, by anything they are known by, and the store by its name.
                Search::partner('orders.business_account_id'),
                Search::custom(word: fn ($any, string $word) => $any
                    ->orWhereIn('orders.website_id', Website::query()->withManualChannel()->select('id')->where('name', 'ilike', Search::contains($word)))),
                // The customer, by the name or number they gave.
                Search::text('orders.customer->name'),
                Search::text('orders.customer->contact_name'),
                Search::phone("orders.customer->>'mobile'"),
                // The parcel, by the courier's tracking ID or consignment ID.
                Search::custom(word: fn ($any, string $word) => $any
                    ->orWhereIn('orders.id', Shipment::query()->select('order_id')
                        ->tap(fn (Builder $parcel) => Search::in($parcel, $word, [Search::code('shipments.tracking_number'), Search::code('shipments.external_id')])))),
            ]));
    }

    /**
     * A product name typed into the filter is matched as text, so `%` and `_`
     * in it are literal characters, not wildcards.
     */
    protected function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
