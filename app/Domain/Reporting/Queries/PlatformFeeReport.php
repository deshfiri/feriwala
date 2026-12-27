<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Notification\Enums\StaffQueue;
use App\Domain\Order\Actions\SettleExchangeShare;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\ReceivableCollectionStatus;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\PlatformFee\Actions\SettlePlatformFee;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Reporting\Data\PlatformFeeReportFilters;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\Search\Search;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What the Platform fee has brought in, what was given back and what is still to come
 * (D140), one category at a time and record by record.
 *
 *   - **Collected** and **refunded** are read from the fee's own entries, each written with
 *     the money it moved ({@see SettlePlatformFee}), on the day it was. **Net** is the one
 *     less the other. Nothing is worked out here, so the report and the wallets agree.
 *   - **Pending** is an estimate: what the fee would come to, if it were taken now, on each
 *     order and vendor payable it has not been taken on yet, by the day that was placed. At
 *     the rate it would be taken at ({@see PlatformFeeTerms}), so it follows a new rate until
 *     the order is paid. Below zero where a fee is still to be given back.
 *
 * An order nothing of the fee will come from has no record: cancelled, returned, charged
 * nothing at 0%, or settled under the COD fee before there was a Platform fee.
 */
class PlatformFeeReport
{
    public const PER_PAGE = 25;

    public const COLLECTED = PlatformFeeEntry::COLLECTED;

    public const REFUNDED = PlatformFeeEntry::REFUNDED;

    public const PENDING = 'pending';

    public const TYPES = [self::COLLECTED, self::REFUNDED, self::PENDING];

    /** How an order is paid, as its own payment says. A vendor's payable has none. */
    public const METHODS = ['cod', 'online', 'wallet', 'wallet_online'];

    /** Website orders with no profit worked out yet, because they are still on their way. */
    protected const ON_THE_WAY = [
        OrderStage::Pending,
        OrderStage::Confirmed,
        OrderStage::Processing,
        OrderStage::Packed,
        OrderStage::Shipped,
        OrderStage::OutForDelivery,
        OrderStage::OnHold,
        OrderStage::DeliveryFailed,
    ];

    /** One of {@see METHODS}, over `orders` and the `payments` row each was placed with. */
    protected const METHOD = <<<'SQL'
        case
            when orders.source = 'website' and payments.gateway is null then 'cod'
            when orders.source = 'website' then 'online'
            when payments.gateway = 'wallet' then 'wallet'
            when exists (select 1 from payments as wallet_parts where wallet_parts.wallet_part_of_payment_id = payments.id) then 'wallet_online'
            when payments.gateway is not null then 'online'
        end
        SQL;

    /** A website order's category: how it is paid decides its rate. */
    protected const SELLING = "case when payments.gateway is null then 'partner_cod' else 'partner_online' end";

    /** The rate it will be charged: its own once that is fixed, until then the one in force. */
    protected const PERCENT = 'coalesce(fees.percent, case when payments.gateway is null then rates.cod else rates.online end)';

    public function __construct(protected PlatformFeeRates $rates) {}

    /**
     * The figures of each category there can be a fee in, and all of them together.
     *
     * @return array{total: array<string, array<string, mixed>>, categories: list<array<string, mixed>>}
     */
    public function figures(PlatformFeeReportFilters $filters): array
    {
        $sums = $this->matching($filters)
            ->groupBy('records.category')
            ->select('records.category')
            ->selectRaw("coalesce(sum(records.amount) filter (where records.type = 'collected'), 0)::text as collected")
            ->selectRaw("coalesce(-sum(records.amount) filter (where records.type = 'refunded'), 0)::text as refunded")
            ->selectRaw("coalesce(sum(records.amount) filter (where records.type = 'pending'), 0)::text as pending")
            ->get()
            ->keyBy('category');

        $figures = function (string $collected, string $refunded, string $pending): array {
            $collected = $this->money($collected);
            $refunded = $this->money($refunded);

            return ['collected' => $collected, 'refunded' => $refunded, 'net' => $collected->minus($refunded), 'pending' => $this->money($pending)];
        };
        $total = $figures('0', '0', '0');
        $categories = [];

        foreach (PlatformFeeCategory::cases() as $category) {
            if (! $filters->mayHold($category)) {
                continue;
            }

            $sum = $sums->get($category->value);
            $own = $figures((string) ($sum->collected ?? '0'), (string) ($sum->refunded ?? '0'), (string) ($sum->pending ?? '0'));

            foreach ($own as $key => $amount) {
                $total[$key] = $total[$key]->plus($amount);
            }

            $categories[] = [
                'category' => $category->value,
                'label' => $category->label(),
                ...$this->serialised($own),
            ];
        }

        return ['total' => $this->serialised($total), 'categories' => $categories];
    }

    /**
     * Every record behind those figures, the newest first.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginate(PlatformFeeReportFilters $filters, User $reader): LengthAwarePaginator
    {
        $page = $this->matching($filters)
            ->when($filters->type !== null, fn (Builder $query) => $query->where('records.type', $filters->type))
            ->when($filters->search !== null, fn (Builder $query) => Search::in($query, $filters->search, [
                Search::custom(word: fn ($any, string $word) => $any
                    ->orWhereIn('records.order_id', Order::query()->select('orders.id')
                        ->tap(fn (EloquentBuilder $orders) => Search::in($orders, $word, [Search::code('orders.reference')])))
                    ->orWhereIn('records.supplier_payable_id', SupplierPayable::query()->select('supplier_payables.id')
                        ->tap(fn (EloquentBuilder $payables) => Search::in($payables, $word, [Search::code('supplier_payables.reference')])))),
                Search::partner('records.business_account_id'),
                Search::vendor('records.supplier_id'),
            ]))
            ->orderByDesc('records.at')
            ->orderByDesc('records.record_id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $rows = collect($page->items());
        $about = [
            'orders' => Order::query()->whereIn('id', $rows->pluck('order_id')->filter()->unique())->get(['id', 'public_id', 'reference'])->keyBy('id'),
            'payables' => SupplierPayable::query()->whereIn('id', $rows->pluck('supplier_payable_id')->filter()->unique())->get(['id', 'public_id', 'reference'])->keyBy('id'),
            'partners' => BusinessAccount::query()->whereIn('id', $rows->pluck('business_account_id')->filter()->unique())->get(['id', 'public_id', 'name'])->keyBy('id'),
            'vendors' => Supplier::query()->whereIn('id', $rows->pluck('supplier_id')->filter()->unique())->get(['id', 'public_id', 'business_name'])->keyBy('id'),
            'entries' => PlatformFeeEntry::query()->with(['walletTransaction.wallet:id,public_id', 'supplierLedgerEntry.wallet:id,public_id', 'subject'])->whereIn('id', $rows->pluck('entry_id')->filter())->get()->keyBy('id'),
        ];
        $opens = array_map(fn (PermissionModule $module): bool => $reader->can(PermissionCatalogue::name($module, PermissionAction::View)), [
            'orders' => PermissionModule::Order,
            'payables' => PermissionModule::SupplierPayable,
            'partners' => PermissionModule::Account,
            'vendors' => PermissionModule::Supplier,
            'wallets' => PermissionModule::Wallet,
            'payments' => PermissionModule::Payment,
        ]);

        return $page->through(fn (stdClass $row): array => $this->row($row, $about, $opens));
    }

    /**
     * What the filters offer: every category, and of the rest only who was charged, the
     * payment methods and the order statuses there is a record of, so none of them finds
     * nothing on its own.
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    public function choices(): array
    {
        $used = DB::query()
            ->fromSub($this->records(), 'records')
            ->where('records.amount', '!=', 0)
            ->select('records.business_account_id', 'records.supplier_id', 'records.method', 'records.stage')
            ->distinct()
            ->get();

        return [
            'partners' => array_values(BusinessAccount::query()
                ->whereIn('id', $used->pluck('business_account_id')->filter()->unique())
                ->orderBy('name')
                ->get(['public_id', 'name'])
                ->map(fn (BusinessAccount $partner): array => ['value' => $partner->public_id, 'label' => $partner->name])
                ->all()),
            'vendors' => array_values(Supplier::query()
                ->whereIn('id', $used->pluck('supplier_id')->filter()->unique())
                ->orderBy('business_name')
                ->get(['public_id', 'business_name'])
                ->map(fn (Supplier $vendor): array => ['value' => $vendor->public_id, 'label' => $vendor->business_name])
                ->all()),
            'categories' => array_map(
                fn (PlatformFeeCategory $category): array => ['value' => $category->value, 'label' => $category->label()],
                PlatformFeeCategory::cases(),
            ),
            'methods' => array_map(
                fn (string $method): array => ['value' => $method, 'label' => (string) __('platform_fee.report.methods.'.$method)],
                array_values(array_filter(self::METHODS, fn (string $method): bool => $used->contains('method', $method))),
            ),
            'stages' => array_map(
                fn (OrderStage $stage): array => ['value' => $stage->value, 'label' => $stage->label()],
                array_values(array_filter([...OrderStage::steps(), ...OrderStage::exceptions()], fn (OrderStage $stage): bool => $used->contains('stage', $stage->value))),
            ),
        ];
    }

    /**
     * @param  array{orders: EloquentCollection<int, Order>, payables: EloquentCollection<int, SupplierPayable>, partners: EloquentCollection<int, BusinessAccount>, vendors: EloquentCollection<int, Supplier>, entries: EloquentCollection<int, PlatformFeeEntry>}  $about
     * @param  array<string, bool>  $opens  the pages this reader may open
     * @return array<string, mixed>
     */
    protected function row(stdClass $row, array $about, array $opens): array
    {
        $category = PlatformFeeCategory::from((string) $row->category);
        $payable = $about['payables']->get((int) $row->supplier_payable_id);
        $order = $about['orders']->get((int) $row->order_id);
        $partner = $about['partners']->get((int) $row->business_account_id);
        $vendor = $about['vendors']->get((int) $row->supplier_id);
        $entry = $about['entries']->get((int) $row->entry_id);
        $amount = $this->money((string) $row->amount);
        $charged = $vendor === null
            ? ['name' => $partner?->name, 'url' => $partner !== null && $opens['partners'] ? route('admin.accounts.show', $partner->public_id) : null]
            : ['name' => $vendor->business_name, 'url' => $opens['vendors'] ? route('admin.suppliers.show', $vendor->public_id) : null];

        return [
            'id' => (string) $row->record_id,
            'type' => (string) $row->type,
            'type_label' => __('platform_fee.report.types.'.$row->type),
            'type_tone' => match ($row->type) {
                self::COLLECTED => 'success',
                self::REFUNDED => 'neutral',
                default => 'info',
            },
            'at' => CarbonImmutable::parse((string) $row->at)->toIso8601String(),
            // A vendor's is on what Banij owes them, anybody else's on an order.
            'on' => $payable === null
                ? ['reference' => $order?->reference, 'url' => $order !== null && $opens['orders'] ? route('admin.orders.show', $order->public_id) : null]
                : ['reference' => $payable->reference, 'url' => $opens['payables'] ? route('admin.supplier-payables.show', $payable->public_id) : null],
            'charged' => $charged,
            'category_label' => $category->label(),
            // Nothing to say of one taken in the ordinary way, with what it is on.
            'cause' => $row->cause === null || $row->cause === PlatformFeeEntry::SETTLED ? null : __('platform_fee.report.causes.'.$row->cause),
            'products' => $this->money((string) $row->products)->jsonSerialize(),
            'percent' => PlatformFeeRates::shown((string) $row->percent),
            // As a wallet's entry says it: how much, and whether it goes back to who paid it.
            'amount' => $amount->absolute()->jsonSerialize(),
            'given_back' => $amount->isNegative(),
            'transaction' => $entry === null ? null : $this->transaction($entry, $opens),
        ];
    }

    /**
     * The movement of money the fee was taken or given back with, to check it against: a
     * payment made through a gateway, else the wallet's own entry, else the refund or the
     * due that stands for it.
     *
     * @param  array<string, bool>  $opens
     * @return array{reference: string, url: string|null}|null
     */
    protected function transaction(PlatformFeeEntry $entry, array $opens): ?array
    {
        $to = fn (string $reference, bool $may, string $route, mixed $parameters): array => [
            'reference' => $reference,
            'url' => $may ? route($route, $parameters) : null,
        ];
        /** @var Model|null $subject */
        $subject = $entry->subject;
        $posting = $entry->walletTransaction;
        $vendorPosting = $entry->supplierLedgerEntry;

        return match (true) {
            $subject instanceof Payment && ! WalletPaymentMethod::is($subject->gateway) => $to($subject->reference, $opens['payments'], 'admin.payments.show', $subject->public_id),
            $posting !== null => $to($posting->reference, $opens['wallets'], 'admin.wallets.transactions.show', [$posting->wallet->public_id, $posting->public_id]),
            $vendorPosting !== null => $to($vendorPosting->reference, $opens['payables'], 'admin.supplier-wallets.show', $vendorPosting->wallet->public_id),
            $subject instanceof RefundRequest => $to(StaffQueue::RefundRequest->referenceFor($subject), $opens['payments'], 'admin.refunds.show', $subject->public_id),
            $subject instanceof PartnerPayable => $to($subject->reference, $opens['wallets'], 'admin.partner-payables.show', $subject->public_id),
            default => null,
        };
    }

    /**
     * The records the page's own filters leave: all but the kind of record and the search.
     */
    protected function matching(PlatformFeeReportFilters $filters): Builder
    {
        $period = $filters->period;

        return DB::query()
            ->fromSub($this->records(), 'records')
            // Nothing is charged at 0%, and nothing is left of what was all given back already.
            ->where('records.amount', '!=', 0)
            ->when($period->start !== null, fn (Builder $query) => $query->where('records.at', '>=', $period->start))
            ->where('records.at', '<=', $period->end)
            ->when($period->accountId !== null, fn (Builder $query) => $query->where('records.business_account_id', $period->accountId))
            ->when($filters->vendor !== null, fn (Builder $query) => $query->where('records.supplier_id', $filters->vendor?->id))
            ->when($filters->category !== null, fn (Builder $query) => $query->where('records.category', $filters->category?->value))
            ->when($filters->method !== null, fn (Builder $query) => $query->where('records.method', $filters->method))
            ->when($filters->stage !== null, fn (Builder $query) => $query->where('records.stage', $filters->stage?->value));
    }

    /**
     * Every fee taken, given back or still to come, each kind in the same columns.
     */
    protected function records(): Builder
    {
        $rates = $this->ratesInForce();

        return $this->settled()
            ->unionAll($this->workedOut())
            ->unionAll($this->onTheirWay($rates))
            ->unionAll($this->waitingForAPartner())
            ->unionAll($this->exchanged($rates))
            ->unionAll($this->unpaidWholesale())
            ->unionAll($this->unpaidVendors($rates));
    }

    /** Taken and given back: the fee's own entries. */
    protected function settled(): Builder
    {
        return DB::table('platform_fee_entries as entries')
            ->join('platform_fees as fees', 'fees.id', '=', 'entries.platform_fee_id')
            ->leftJoin('supplier_payables as payables', 'payables.id', '=', 'fees.supplier_payable_id')
            // A vendor's goods are for an order too, unless Banij bought them for its own stock.
            ->leftJoin('orders', fn (JoinClause $join) => $join->whereRaw('orders.id = coalesce(fees.order_id, payables.order_id)'))
            ->leftJoin('payments', 'payments.id', '=', 'orders.payment_id')
            ->where('entries.currency_code', Currency::base()->value)
            ->selectRaw(
                'entries.type::text as type, entries.category::text as category, '
                .'case when fees.supplier_payable_id is null then '.self::METHOD.' end as method, '
                .'orders.stage::text as stage, entries.created_at as at, entries.public_id::text as record_id, entries.id as entry_id, '
                .'orders.id as order_id, fees.supplier_payable_id, fees.business_account_id, fees.supplier_id, '
                .'entries.percent, entries.base_amount as products, '
                ."case when entries.type = 'refunded' then -entries.amount else entries.amount end as amount, "
                .'entries.cause::text as cause',
            );
    }

    /**
     * Partner Selling: a profit worked out and not paid yet, with the fee that will come off
     * it. None will of a parcel that came back, or was stopped on its way: its profit still
     * holds the whole order's figures, and is never paid.
     */
    protected function workedOut(): Builder
    {
        return $this->ofOrders(DB::table('partner_storefront_profits as profits')->join('orders', 'orders.id', '=', 'profits.order_id'))
            ->whereIn('profits.status', array_map(fn (StorefrontProfitStatus $status): string => $status->value, StorefrontProfitStatus::owing()))
            ->whereNotIn('orders.delivery_status', [OrderDeliveryStatus::Returned->value, OrderDeliveryStatus::Refunded->value])
            ->where(fn (Builder $query) => $query
                ->whereNotNull('profits.delivered_at')
                ->orWhere(fn (Builder $undelivered) => $undelivered
                    ->whereNotIn('orders.stage', [OrderStage::Returned->value, OrderStage::Cancelled->value])
                    ->where('orders.delivery_status', '!=', OrderDeliveryStatus::ReturnRequested->value)))
            // Without a rate it is under the COD fee.
            ->whereRaw("profits.breakdown->>'platform_fee_percent' is not null")
            ->selectRaw(
                "'pending' as type, ".self::SELLING.' as category, '.self::METHOD.' as method, '
                .'orders.stage::text as stage, coalesce(orders.placed_at, orders.created_at) as at, orders.public_id::text as record_id, null::bigint as entry_id, '
                .'orders.id as order_id, null::bigint as supplier_payable_id, orders.business_account_id, null::bigint as supplier_id, '
                ."(profits.breakdown->>'platform_fee_percent')::numeric as percent, (profits.breakdown->>'platform_fee_products')::numeric as products, "
                ."(profits.breakdown->>'platform_fee')::numeric - ".self::standing("'sale'").' as amount, '
                .'null::text as cause',
            );
    }

    /**
     * Partner Selling: placed, and nothing about its profit worked out yet. One paid online
     * before there was a Platform fee has none.
     */
    protected function onTheirWay(Builder $rates): Builder
    {
        // After their discounts, without any tax inside their price.
        $goods = DB::table('order_items as items')
            ->whereColumn('items.order_id', 'orders.id')
            ->whereNull('items.superseded_by_revision_id')
            ->selectRaw('coalesce(sum(items.line_subtotal - items.discount - items.tax_included), 0) as products');

        return $this->ofOrders(DB::table('orders'))
            ->leftJoin('platform_fees as fees', 'fees.order_id', '=', 'orders.id')
            ->crossJoinSub($rates, 'rates')
            ->joinLateral($goods, 'goods')
            ->where('orders.source', OrderSource::Website->value)
            ->whereNotNull('orders.payment_id')
            ->whereNotNull('orders.placed_at')
            ->whereNull('orders.cancelled_at')
            ->where('orders.status', '!=', OrderStatus::Draft->value)
            ->whereIn('orders.stage', array_map(fn (OrderStage $stage): string => $stage->value, self::ON_THE_WAY))
            ->whereRaw('(payments.gateway is null or payments.completed_at is null or fees.id is not null)')
            ->whereNotExists(fn (Builder $profit) => $profit->from('partner_storefront_profits')->whereColumn('partner_storefront_profits.order_id', 'orders.id'))
            ->selectRaw(
                "'pending' as type, ".self::SELLING.' as category, '.self::METHOD.' as method, '
                .'orders.stage::text as stage, orders.placed_at as at, orders.public_id::text as record_id, null::bigint as entry_id, '
                .'orders.id as order_id, null::bigint as supplier_payable_id, orders.business_account_id, null::bigint as supplier_id, '
                .self::PERCENT.' as percent, goods.products, round(goods.products * '.self::PERCENT.' / 100, 2) as amount, '
                .'null::text as cause',
            );
    }

    /** Partner Selling, paid to the Partner's own gateway (D36): part of what Banij waits to take from their wallet. */
    protected function waitingForAPartner(): Builder
    {
        return $this->ofOrders(DB::table('order_receivable_collections as collections')->join('orders', 'orders.id', '=', 'collections.order_id'))
            ->join('platform_fees as fees', 'fees.order_id', '=', 'orders.id')
            ->whereIn('collections.status', [
                ReceivableCollectionStatus::PendingCollection->value,
                ReceivableCollectionStatus::WalletInsufficient->value,
                ReceivableCollectionStatus::ReservationRecoveryRequired->value,
            ])
            ->whereNull('orders.cancelled_at')
            ->selectRaw(
                "'pending' as type, fees.category::text as category, ".self::METHOD.' as method, '
                .'orders.stage::text as stage, coalesce(orders.placed_at, orders.created_at) as at, orders.public_id::text as record_id, null::bigint as entry_id, '
                .'orders.id as order_id, null::bigint as supplier_payable_id, orders.business_account_id, null::bigint as supplier_id, '
                .'fees.percent, fees.base_amount as products, '
                .'fees.amount - '.self::standing("'sale'").' as amount, '
                .'null::text as cause',
            );
    }

    /**
     * The price difference of an exchange, worked out and not shared yet: from the delivery
     * of the replacement on. Below zero when it costs less. Worked out again when it is
     * shared, so here at the rate it will be.
     */
    protected function exchanged(Builder $rates): Builder
    {
        return $this->ofOrders(DB::table('order_returns as cases')->join('orders', 'orders.id', '=', 'cases.original_order_id'))
            ->leftJoin('platform_fees as fees', 'fees.order_id', '=', 'orders.id')
            ->crossJoinSub($rates, 'rates')
            ->whereIn('cases.exchange_share_status', [
                SettleExchangeShare::HOLDING,
                SettleExchangeShare::REVIEW,
                SettleExchangeShare::BLOCKED,
                SettleExchangeShare::FAILED,
            ])
            ->whereRaw("cases.exchange_share_breakdown->>'platform_fee_percent' is not null")
            ->selectRaw(
                "'pending' as type, ".self::SELLING.' as category, '.self::METHOD.' as method, '
                .'orders.stage::text as stage, cases.created_at as at, cases.public_id::text as record_id, null::bigint as entry_id, '
                .'orders.id as order_id, null::bigint as supplier_payable_id, orders.business_account_id, null::bigint as supplier_id, '
                .self::PERCENT." as percent, abs((cases.exchange_share_breakdown->>'platform_fee_products')::numeric) as products, "
                ."round((cases.exchange_share_breakdown->>'platform_fee_products')::numeric * ".self::PERCENT.' / 100, 2) - '.self::standing("'exchange:' || cases.public_id").' as amount, '
                ."'exchanged'::text as cause",
            );
    }

    /** Wholesale: placed and not paid yet, its fee already part of what it comes to. */
    protected function unpaidWholesale(): Builder
    {
        return $this->ofOrders(DB::table('orders'))
            ->join('platform_fees as fees', 'fees.order_id', '=', 'orders.id')
            ->where('orders.source', OrderSource::ErpWholesale->value)
            ->where('orders.status', OrderStatus::PaymentPending->value)
            ->whereNull('orders.cancelled_at')
            ->selectRaw(
                "'pending' as type, fees.category::text as category, ".self::METHOD.' as method, '
                .'orders.stage::text as stage, coalesce(orders.placed_at, orders.created_at) as at, orders.public_id::text as record_id, null::bigint as entry_id, '
                .'orders.id as order_id, null::bigint as supplier_payable_id, orders.business_account_id, null::bigint as supplier_id, '
                .'fees.percent, fees.base_amount as products, orders.platform_fee as amount, '
                .'null::text as cause',
            );
    }

    /** Vendors: goods Banij has yet to pay for, by the rule of {@see SupplierPayableBreakdowns::netSql()}. */
    protected function unpaidVendors(Builder $rates): Builder
    {
        return DB::table('supplier_payables as payables')
            ->leftJoin('orders', 'orders.id', '=', 'payables.order_id')
            ->crossJoinSub($rates, 'rates')
            ->whereNull('payables.settled_at')
            ->whereIn('payables.status', ['pending', 'eligible', 'on_hold'])
            ->whereNotExists(fn (Builder $codFee) => $codFee->from('delivery_success_fees')->whereColumn('delivery_success_fees.supplier_payable_id', 'payables.id'))
            ->where('payables.currency_code', Currency::base()->value)
            ->selectRaw(
                "'pending' as type, 'vendor' as category, null::text as method, "
                .'orders.stage::text as stage, payables.created_at as at, payables.public_id::text as record_id, null::bigint as entry_id, '
                .'orders.id as order_id, payables.id as supplier_payable_id, null::bigint as business_account_id, payables.supplier_id, '
                .'rates.vendor as percent, '.SupplierPayableBreakdowns::standingSql().' as products, '
                .'round('.SupplierPayableBreakdowns::standingSql().' * rates.vendor / 100, 2) as amount, '
                .'null::text as cause',
            );
    }

    /** Orders in Taka, each with the payment it was placed with. */
    protected function ofOrders(Builder $query): Builder
    {
        return $query
            ->leftJoin('payments', 'payments.id', '=', 'orders.payment_id')
            ->where('orders.currency_code', Currency::base()->value);
    }

    /**
     * SQL for what an order's fee stands at on one track: taken, less what was given back.
     *
     * @param  literal-string  $track
     * @return literal-string
     */
    protected static function standing(string $track): string
    {
        return "coalesce((select sum(case when taken.type = 'refunded' then -taken.amount else taken.amount end) "
            .'from platform_fee_entries as taken join platform_fees as taken_on on taken_on.id = taken.platform_fee_id '
            ."where taken_on.order_id = orders.id and taken.track = {$track}), 0)";
    }

    /** What is charged now, in one row: nothing in a category whose fee is off. */
    protected function ratesInForce(): Builder
    {
        $rates = $this->rates->all();

        return DB::query()->selectRaw('?::numeric as cod, ?::numeric as online, ?::numeric as vendor', array_map(
            fn (PlatformFeeCategory $category): string => $rates[$category->value]->charged(),
            [PlatformFeeCategory::PartnerCod, PlatformFeeCategory::PartnerOnline, PlatformFeeCategory::Vendor],
        ));
    }

    /**
     * @param  array<string, Money>  $figures
     * @return array<string, array<string, mixed>>
     */
    protected function serialised(array $figures): array
    {
        return array_map(fn (Money $amount): array => $amount->jsonSerialize(), $figures);
    }

    protected function money(string $amount): Money
    {
        return Money::fromDecimal(bcadd(is_numeric($amount) ? $amount : '0', '0', 2), Currency::base());
    }
}
