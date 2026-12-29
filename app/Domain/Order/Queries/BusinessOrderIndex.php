<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\ExternalStore\ExternalOrderStatusDisplay;
use App\Domain\Order\Enums\AdminOrderTab;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\Search\Search;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Every order a business has, from every source, as one list (D29).
 *
 * A read across three kinds that stay what they are:
 *
 *   - **website** — orders its Banij-hosted websites took (Banij is the
 *     merchant of record, D12);
 *   - **wholesale** — what the business bought from Banij;
 *   - **external** — the mirror of orders its own stores took elsewhere (D29).
 *
 * Nothing is merged or converted: each row keeps its kind, its own status
 * vocabulary and its own detail screen. Filtering, searching, sorting and paging
 * all happen in the database over a `UNION ALL`, each arm already restricted to
 * this account — so no other account's order can appear however the request
 * is shaped, and no full list is ever loaded.
 */
class BusinessOrderIndex
{
    public const SOURCES = ['website', 'wholesale', 'external'];

    /**
     * The list's two sections, by the kinds each holds: orders customers placed
     * on the business's stores, and the business's own wholesale orders.
     *
     * @var array<string, list<string>>
     */
    public const SECTIONS = ['store' => ['website', 'external'], 'wholesale' => ['wholesale']];

    /** Sortable columns, by the name the request uses. */
    public const SORTS = ['placed_at' => 'placed_at', 'total' => 'total', 'number' => 'number'];

    /**
     * @param  array{search: string|null, source: string|null, store: string|null, status: string|null, payment: string|null, from: string|null, to: string|null, sort: string, direction: string, section?: string|null}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginate(BusinessAccount $account, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        return $this->filtered($account, $filters)
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (stdClass $row) => $this->row($row));
    }

    /**
     * The same rows, unpaged, for an export — capped by the caller.
     *
     * @param  array{search: string|null, source: string|null, store: string|null, status: string|null, payment: string|null, from: string|null, to: string|null, sort: string, direction: string, section?: string|null}  $filters
     * @return iterable<int, array<string, mixed>>
     */
    public function rows(BusinessAccount $account, array $filters, int $limit): iterable
    {
        foreach ($this->filtered($account, $filters)->limit($limit)->cursor() as $row) {
            yield $this->row($row);
        }
    }

    /**
     * How many orders each section would show under the other filters.
     *
     * @param  array{search: string|null, source: string|null, store: string|null, status: string|null, payment: string|null, from: string|null, to: string|null, sort: string, direction: string, section?: string|null}  $filters
     * @return array{all: int, store: int, wholesale: int}
     */
    public function sectionCounts(BusinessAccount $account, array $filters): array
    {
        $byKind = $this->filtered($account, [...$filters, 'section' => null, 'source' => null])
            ->reorder()
            ->selectRaw('kind, count(*) as aggregate')
            ->groupBy('kind')
            ->pluck('aggregate', 'kind')
            ->map(fn (mixed $count) => (int) $count);

        return [
            'all' => (int) $byKind->sum(),
            'store' => (int) $byKind->only(self::SECTIONS['store'])->sum(),
            'wholesale' => (int) $byKind->only(self::SECTIONS['wholesale'])->sum(),
        ];
    }

    /**
     * How many orders stand at each stage under the other filters, for the
     * same tabs Banij staff have. "All" counts every order, a connected
     * store's own statuses included.
     *
     * @param  array{search: string|null, source: string|null, store: string|null, status: string|null, payment: string|null, from: string|null, to: string|null, sort: string, direction: string, section?: string|null}  $filters
     * @return array<string, int>
     */
    public function stageCounts(BusinessAccount $account, array $filters): array
    {
        return AdminOrderTab::countsFrom($this->filtered($account, [...$filters, 'status' => null])
            ->reorder()
            ->selectRaw('stage_key, count(*) as aggregate')
            ->groupBy('stage_key')
            ->pluck('aggregate', 'stage_key')
            ->map(fn (mixed $count) => (int) $count));
    }

    /**
     * The filter choices that exist for this account: its stores, and the
     * statuses and payment states its orders have actually been in.
     *
     * @return array{stores: array<int, array{value: string, label: string}>, statuses: array<int, array{value: string, label: string}>, payments: array<int, array{value: string, label: string}>}
     */
    public function options(BusinessAccount $account): array
    {
        $union = DB::query()->fromSub($this->union($account), 'business_orders');

        $stores = (clone $union)
            ->whereNotNull('store_key')
            ->select('store_key', 'store_name')
            ->distinct()
            ->orderBy('store_name')
            ->get()
            ->map(fn (stdClass $row) => ['value' => (string) $row->store_key, 'label' => (string) $row->store_name])
            ->values()
            ->all();

        // An order of Banij's by its stage (D50); an external store's by its own words.
        $statuses = (clone $union)
            ->select('kind', 'stage_key')
            ->distinct()
            ->get()
            ->mapWithKeys(fn (stdClass $row) => [(string) $row->stage_key => $this->statusLabel((string) $row->kind, (string) $row->stage_key)])
            ->sort()
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();

        $payments = (clone $union)
            ->whereNotNull('payment_state')
            ->select('payment_state')
            ->distinct()
            ->orderBy('payment_state')
            ->pluck('payment_state')
            ->map(fn (mixed $state) => ['value' => (string) $state, 'label' => $this->paymentLabel((string) $state)])
            ->values()
            ->all();

        return ['stores' => $stores, 'statuses' => $statuses, 'payments' => $payments];
    }

    /**
     * @param  array{search: string|null, source: string|null, store: string|null, status: string|null, payment: string|null, from: string|null, to: string|null, sort: string, direction: string, section?: string|null}  $filters
     */
    protected function filtered(BusinessAccount $account, array $filters): Builder
    {
        $term = $filters['search'];
        $column = self::SORTS[$filters['sort']] ?? 'placed_at';
        $direction = $filters['direction'] === 'asc' ? 'asc' : 'desc';

        return DB::query()
            ->fromSub($this->union($account), 'business_orders')
            ->when(isset(self::SECTIONS[$filters['section'] ?? '']), fn (Builder $query) => $query->whereIn('kind', self::SECTIONS[(string) $filters['section']]))
            ->when($filters['source'] !== null, fn (Builder $query) => $query->where('kind', $filters['source']))
            ->when($filters['store'] !== null, fn (Builder $query) => $query->where('store_key', $filters['store']))
            ->when($filters['status'] !== null, fn (Builder $query) => $query->where('stage_key', $filters['status']))
            ->when($filters['payment'] !== null, fn (Builder $query) => $query->where('payment_state', $filters['payment']))
            ->when($filters['from'] !== null, fn (Builder $query) => $query->whereDate('placed_at', '>=', $filters['from']))
            ->when($filters['to'] !== null, fn (Builder $query) => $query->whereDate('placed_at', '<=', $filters['to']))
            ->when($term !== null, fn (Builder $query) => Search::in($query, $term, [
                Search::code('business_orders.number'),
                Search::code('business_orders.secondary_number'),
                Search::text('business_orders.customer_name'),
                Search::phone('business_orders.customer_phone'),
            ]))
            ->orderBy($column, $direction)
            ->orderBy('kind')
            ->orderBy('public_id', $direction);
    }

    /**
     * The three arms, each restricted to this account before anything else.
     */
    protected function union(BusinessAccount $account): Builder
    {
        /*
         * A delivered cash-on-delivery order (a payment with no gateway) is paid:
         * the courier collected the cash at the door. A Storefront order is still
         * awaiting payment until the Partner's profit on it is credited. The same
         * rule as OrderPaymentState::withProfit().
         */
        $paymentState = OrderPaymentState::sqlWithProfit('o', 'p');

        $website = DB::table('orders as o')
            ->leftJoin('websites as w', 'w.id', '=', 'o.website_id')
            ->leftJoin('payments as p', 'p.id', '=', 'o.payment_id')
            ->where('o.business_account_id', $account->id)
            ->where('o.source', OrderSource::Website->value)
            ->selectRaw("'website' as kind")
            ->addSelect(['o.public_id', 'o.reference as number', 'o.storefront_order_reference as secondary_number'])
            ->selectRaw("'website:' || w.public_id as store_key, w.name as store_name, w.public_id as store_public_id")
            ->selectRaw("o.customer->>'name' as customer_name, o.customer->>'mobile' as customer_phone")
            ->addSelect(['o.total', 'o.currency_code'])
            ->selectRaw("{$paymentState} as payment_state")
            // How it is paid: at the door, online through Banij, or on the Partner's own gateway.
            ->selectRaw("CASE WHEN p.id IS NULL THEN NULL WHEN p.gateway IS NULL THEN 'cod' WHEN p.gateway_ownership = 'partner' THEN 'partner_gateway' ELSE 'online' END as payment_method")
            ->addSelect(['o.status', 'o.fulfillment_status', 'o.delivery_status', 'o.placed_at'])
            // What the list shows and filters by: the order's stage (D50).
            ->selectRaw('o.stage as stage_key');

        $wholesale = DB::table('orders as o')
            ->leftJoin('payments as p', 'p.id', '=', 'o.payment_id')
            ->where('o.business_account_id', $account->id)
            ->where('o.source', OrderSource::ErpWholesale->value)
            ->selectRaw("'wholesale' as kind")
            ->addSelect(['o.public_id', 'o.reference as number'])
            ->selectRaw('NULL as secondary_number, NULL as store_key, NULL as store_name, NULL as store_public_id')
            // Whoever the parcel goes to, from the delivery address; the business's
            // own contact when the address names nobody.
            ->selectRaw("COALESCE(NULLIF(o.shipping_address->>'contact_name', ''), NULLIF(o.customer->>'name', ''), NULLIF(o.customer->>'contact_name', '')) as customer_name")
            ->selectRaw("COALESCE(NULLIF(o.shipping_address->>'contact_mobile', ''), NULLIF(o.customer->>'mobile', '')) as customer_phone")
            ->addSelect(['o.total', 'o.currency_code'])
            ->selectRaw("{$paymentState} as payment_state")
            // A wholesale order is paid from the wallet or online.
            ->selectRaw("CASE WHEN p.id IS NULL THEN NULL WHEN p.gateway IS NULL THEN 'wallet' ELSE 'online' END as payment_method")
            ->addSelect(['o.status', 'o.fulfillment_status', 'o.delivery_status', 'o.placed_at'])
            // What the list shows and filters by: the order's stage (D50).
            ->selectRaw('o.stage as stage_key');

        $external = DB::table('external_orders as eo')
            ->join('external_stores as es', 'es.id', '=', 'eo.external_store_id')
            ->where('eo.business_account_id', $account->id)
            ->where('es.business_account_id', $account->id)
            ->selectRaw("'external' as kind")
            ->addSelect(['eo.public_id', 'eo.order_number as number'])
            ->selectRaw("NULL as secondary_number, 'external:' || es.public_id as store_key, es.name as store_name, es.public_id as store_public_id")
            ->selectRaw("eo.customer->>'name' as customer_name, eo.customer->>'phone' as customer_phone")
            ->addSelect(['eo.total', 'eo.currency_code'])
            ->selectRaw('eo.payment_status as payment_state')
            ->selectRaw('NULL as payment_method')
            ->selectRaw('eo.source_status as status, NULL as fulfillment_status, NULL as delivery_status')
            ->addSelect('eo.placed_at')
            // An external store's order keeps the store's own status words.
            ->selectRaw('eo.source_status as stage_key');

        return $website->unionAll($wholesale)->unionAll($external);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(stdClass $row): array
    {
        $kind = (string) $row->kind;
        $status = (string) $row->status;
        $fulfilment = $row->fulfillment_status === null ? null : OrderFulfillmentStatus::tryFrom((string) $row->fulfillment_status);
        $delivery = $row->delivery_status === null ? null : OrderDeliveryStatus::tryFrom((string) $row->delivery_status);
        $currency = Currency::tryFrom((string) $row->currency_code) ?? Currency::base();

        return [
            'id' => (string) $row->public_id,
            'kind' => $kind,
            'kind_label' => __('orders.unified.sources.'.$kind),
            'number' => (string) $row->number,
            'secondary_number' => $row->secondary_number === null ? null : (string) $row->secondary_number,
            'store' => $row->store_name === null ? null : (string) $row->store_name,
            'customer' => $row->customer_name === null ? null : (string) $row->customer_name,
            'customer_phone' => $row->customer_phone === null ? null : (string) $row->customer_phone,
            'total' => Money::fromDecimal((string) $row->total, $currency)->jsonSerialize(),
            'payment_state' => $row->payment_state === null ? null : (string) $row->payment_state,
            'payment_label' => $row->payment_state === null ? null : $this->paymentLabel((string) $row->payment_state),
            'payment_tone' => $this->paymentTone($row->payment_state === null ? null : (string) $row->payment_state),
            'payment_method' => $row->payment_method === null ? null : (string) $row->payment_method,
            'status' => $status,
            // What the list says: the stage of an order of Banij's (D50), an external store's own status.
            'stage' => $kind === 'external' ? null : (string) $row->stage_key,
            'status_label' => $this->statusLabel($kind, (string) $row->stage_key),
            // The exact status beneath the stage, as Banij staff's list shows it.
            'status_detail' => $kind === 'external' ? null : OrderStatus::tryFrom($status)?->label(),
            'status_tone' => $kind === 'external'
                ? ExternalOrderStatusDisplay::tone($status)
                : (OrderStage::tryFrom((string) $row->stage_key)?->tone() ?? 'neutral'),
            'fulfillment' => $fulfilment === null ? null : ['label' => $fulfilment->label(), 'tone' => $fulfilment->tone()],
            'delivery' => $delivery === null ? null : ['label' => $delivery->label(), 'tone' => $delivery->tone()],
            'placed_at' => CarbonImmutable::parse((string) $row->placed_at)->toIso8601String(),
            'href' => match ($kind) {
                // Opens on the Orders page's own order view, not inside the website (D68).
                'website' => route('store-orders.show', (string) $row->public_id),
                'wholesale' => route('wholesale.orders.show', (string) $row->public_id),
                default => route('orders.external.show', (string) $row->public_id),
            },
        ];
    }

    protected function statusLabel(string $kind, string $status): string
    {
        if ($kind === 'external') {
            return (string) ExternalOrderStatusDisplay::label($status);
        }

        return OrderStage::tryFrom($status)?->label() ?? $status;
    }

    protected function paymentLabel(string $state): string
    {
        $key = 'orders.unified.payment_states.'.$state;
        $line = __($key);

        return $line === $key ? (string) ExternalOrderStatusDisplay::label($state) : $line;
    }

    protected function paymentTone(?string $state): string
    {
        return match ($state) {
            'paid' => 'success',
            'awaiting', 'confirming', 'unpaid', 'pending', 'partially_paid' => 'warning',
            'failed', 'reconciliation' => 'danger',
            null => 'neutral',
            default => 'neutral',
        };
    }
}
