<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Exceptions\SensitiveActionRefused;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Order\Actions\CorrectCodCollection;
use App\Domain\Order\Actions\CorrectExchangeProfits;
use App\Domain\Order\Actions\CorrectStorefrontProfitCost;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Enums\ReturnCaseType;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitLine;
use App\Domain\Order\Models\PartnerStorefrontProfitReversal;
use App\Domain\Order\Queries\ExchangeProfitReview;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use App\Support\Search\Search;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Partner Storefront profits, platform-wide.
 *
 * Seen with `order.view`. Confirming a COD collection and retrying a credit that
 * failed for a technical reason need `order.edit`. Deciding an unproven cost is a
 * wallet-adjusting decision: `wallet.adjust_wallet`, a freshly confirmed password
 * (on the route) and two-factor (in the action).
 */
class StorefrontProfitController extends Controller
{
    /** @var list<string> what a person settles by hand, filterable on the list */
    public const QUEUE_REASONS = ['awaiting_collection', 'kept_not_recorded', 'possible_duplicate', 'delivered_time_unproven', 'cost_unproven', 'negative_profit', 'collection_mismatch'];

    /**
     * Exchanges whose original sale had its profit taken back before the sale
     * stood (decided 2026-12-14, Project Owner: report first, then decide).
     * Read-only: Finance sees what would be given back; nothing is changed here.
     */
    public function exchangeReview(Request $request, ExchangeProfitReview $review): Response
    {
        // Staff who see orders, and wallet staff who may give it back.
        abort_unless(Gate::any([
            PermissionCatalogue::name(PermissionModule::Order, PermissionAction::View),
            PermissionCatalogue::name(PermissionModule::Wallet, PermissionAction::AdjustWallet),
        ]), 403);

        $rows = collect($review->rows());
        $page = max(1, (int) $request->integer('page', 1));
        $total = $rows->reduce(fn (?Money $sum, array $row) => $row['give_back'] === null ? $sum : ($sum ?? Money::zero(Currency::from($row['give_back']['currency'])))->plus(Money::fromDecimal($row['give_back']['amount'], Currency::from($row['give_back']['currency']))));

        $user = $this->person($request);
        $canCorrect = $user->can(PermissionCatalogue::name(PermissionModule::Wallet, PermissionAction::AdjustWallet));

        // A search narrows the list only: the figures are what an approval gives back, which is all of it.
        $listed = $this->searchedExchangeRows($rows, $request->string('search')->toString());

        return Inertia::render('admin/storefront-profits/exchange-review', [
            'rows' => new LengthAwarePaginator($listed->forPage($page, 25)->values(), $listed->count(), 25, $page, ['path' => $request->url(), 'query' => $request->query()]),
            'summary' => [
                'orders' => $rows->count(),
                'unproven' => $rows->whereNull('give_back')->count(),
                'give_back' => $total?->jsonSerialize(),
                // What an approval gives back: the orders with an amount, and their total.
                'payable_orders' => $rows->whereNotNull('give_back')->count(),
            ],
            'can_correct' => $canCorrect,
            'give_back_url' => $canCorrect ? route('admin.storefront-profits.exchange-review.give-back') : null,
        ]);
    }

    /**
     * The rows of the review found by their order, their exchange or their partner.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function searchedExchangeRows(Collection $rows, string $search): Collection
    {
        if (Search::clean($search) === '') {
            return $rows;
        }

        $found = PartnerStorefrontProfit::query()
            ->whereIn('public_id', $rows->pluck('id'))
            ->tap(fn ($query) => Search::in($query, $search, [
                Search::related('partner_storefront_profits.order_id', Order::query()->select('orders.id'), [Search::code('orders.reference')]),
                Search::related(
                    'partner_storefront_profits.order_id',
                    OrderReturn::query()->where('order_returns.case_type', ReturnCaseType::Exchange->value)->select('order_returns.order_id'),
                    [Search::code('order_returns.exchange_number')],
                ),
                Search::partner('partner_storefront_profits.business_account_id'),
            ]))
            ->pluck('public_id');

        return $rows->whereIn('id', $found)->values();
    }

    /**
     * Give back what the review shows — only the figures the approver saw,
     * behind the password, with a reason (decided 2026-12-14).
     */
    public function giveBackExchangeProfits(Request $request, CorrectExchangeProfits $correct): RedirectResponse
    {
        Gate::authorize(PermissionCatalogue::name(PermissionModule::Wallet, PermissionAction::AdjustWallet));

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:'.CorrectExchangeProfits::MINIMUM_REASON, 'max:1000'],
            'expected_total' => ['required', 'string', 'max:32'],
            'expected_orders' => ['required', 'integer', 'min:1'],
        ]);

        $actor = $this->person($request);

        try {
            $done = $correct->handle(
                $actor,
                $validated['reason'],
                $validated['expected_total'],
                (int) $validated['expected_orders'],
                // Behind RequirePassword on the route: reaching here is the confirmation.
                passwordConfirmed: true,
                twoFactorEnabled: $actor->hasEnabledTwoFactorAuthentication(),
            );
        } catch (InvalidArgumentException|SensitiveActionRefused $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('storefront_profit.exchange_review.correction.done', [
            'amount' => $done['given']?->format() ?? '',
            'count' => $done['orders'],
        ])]);

        return to_route('admin.storefront-profits.exchange-review');
    }

    /**
     * Staff have checked a held profit — the earlier credit is not this one, or
     * the Delivered time is right — and release it to its facts again. A
     * wallet-affecting decision: `wallet.adjust_wallet`, a confirmed password
     * (on the route) and a reason, audited.
     */
    public function clearHold(Request $request, string $profit, SettleStorefrontProfit $settle): RedirectResponse
    {
        Gate::authorize(PermissionCatalogue::name(PermissionModule::Wallet, PermissionAction::AdjustWallet));

        $validated = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);

        try {
            $settle->clearReviewHold($this->person($request), $this->find($profit), $validated['reason']);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('storefront_profit.flash.hold_cleared')]);

        return back();
    }

    public function index(Request $request): Response
    {
        Gate::authorize(PermissionCatalogue::name(PermissionModule::Order, PermissionAction::View));

        $status = in_array($request->string('status')->toString(), StorefrontProfitStatus::values(), true) ? $request->string('status')->toString() : null;
        $reason = in_array($request->string('reason')->toString(), self::QUEUE_REASONS, true) ? $request->string('reason')->toString() : null;
        $search = trim($request->string('search')->toString());

        $profits = PartnerStorefrontProfit::query()
            ->with(['order:id,public_id,reference', 'businessAccount:id,name,partner_number'])
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($reason !== null, fn ($query) => $query->where('status_reason', $reason))
            ->when($search !== '', fn ($query) => Search::in($query, $search, [
                // The order it was earned on, by its reference.
                Search::custom(word: fn ($any, string $word) => $any->orWhereIn('partner_storefront_profits.order_id', Order::query()->select('orders.id')
                    ->tap(fn ($orders) => Search::in($orders, $word, [Search::code('orders.reference')])))),
                Search::partner('partner_storefront_profits.business_account_id'),
            ]))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (PartnerStorefrontProfit $profit) => $this->row($profit));

        return Inertia::render('admin/storefront-profits/index', [
            'profits' => $profits,
            'filters' => ['status' => $status, 'reason' => $reason, 'search' => $search === '' ? null : $search],
            'statuses' => array_map(fn (StorefrontProfitStatus $case) => ['value' => $case->value, 'label' => $case->label()], StorefrontProfitStatus::cases()),
            'summary' => $this->summary(),
            // The reconciliation queue: what a person has to settle by hand.
            'reasons' => array_map(fn (string $code) => ['value' => $code, 'label' => __('storefront_profit.reasons.'.$code)], self::QUEUE_REASONS),
        ]);
    }

    public function show(Request $request, string $profit, CorrectStorefrontProfitCost $corrections): Response
    {
        Gate::authorize(PermissionCatalogue::name(PermissionModule::Order, PermissionAction::View));

        $record = $this->find($profit);
        $record->load(['order.items.stockReservation', 'businessAccount', 'lines.orderItem', 'reversals']);
        $user = $this->person($request);

        $canCorrect = $user->can(PermissionCatalogue::name(PermissionModule::Wallet, PermissionAction::AdjustWallet))
            && $record->status->isUnsettled()
            && $record->status !== StorefrontProfitStatus::ReportedOnly;

        return Inertia::render('admin/storefront-profits/show', [
            'profit' => [
                ...$this->row($record),
                'collection_channel' => $record->collection_channel?->value,
                'collected_amount' => $record->collected_amount?->jsonSerialize(),
                'released_at' => $record->released_at?->toIso8601String(),
                'legacy_credited' => $record->legacy_credited_amount->jsonSerialize(),
                'attempts' => $record->attempts,
                'failure_message' => $record->failure_message,
                'lines' => $record->lines->map(fn (PartnerStorefrontProfitLine $line) => [
                    'id' => $line->orderItem->public_id,
                    'name' => $line->orderItem->product_name,
                    'sku' => $line->orderItem->sku,
                    'basis' => $line->cost_basis,
                    'quantity' => $line->quantity,
                    'returned' => $line->returned_quantity,
                    'selling' => $line->selling_amount->jsonSerialize(),
                    'cost' => $line->cost_amount?->jsonSerialize(),
                    'profit' => $line->profit_amount?->jsonSerialize(),
                    'unproven_reason' => $line->unproven_reason,
                    'lots' => $canCorrect && $line->unproven_reason !== null ? $this->candidateLots($line->orderItem) : [],
                ])->values(),
                'reversals' => $record->reversals->map(fn (PartnerStorefrontProfitReversal $reversal) => [
                    'id' => $reversal->public_id,
                    'amount' => $reversal->amount->jsonSerialize(),
                    'status' => $reversal->status,
                    'status_label' => __('storefront_profit.reversal_status.'.$reversal->status),
                    'cause' => $reversal->cause,
                    'posted_at' => $reversal->posted_at?->toIso8601String(),
                    'created_at' => $reversal->created_at->toIso8601String(),
                ])->values(),
                'corrections' => DB::table('partner_storefront_profit_corrections')
                    ->join('users', 'users.id', '=', 'partner_storefront_profit_corrections.actor_id')
                    ->where('partner_storefront_profit_id', $record->id)
                    ->orderByDesc('partner_storefront_profit_corrections.id')
                    ->get(['partner_storefront_profit_corrections.public_id', 'cost_amount', 'reason', 'reference', 'users.name as actor', 'partner_storefront_profit_corrections.created_at'])
                    ->map(fn (object $row) => [
                        'id' => $row->public_id,
                        'cost' => Money::fromDecimal((string) $row->cost_amount, Currency::from($record->currency_code))->jsonSerialize(),
                        'reason' => $row->reason,
                        'reference' => $row->reference,
                        'actor' => $row->actor,
                        'created_at' => (string) $row->created_at,
                    ]),
            ],
            'can_retry' => $record->status === StorefrontProfitStatus::Failed && $user->can(PermissionCatalogue::name(PermissionModule::Order, PermissionAction::Edit)),
            'review_hold' => $record->review_hold,
            'can_clear_hold' => $record->review_hold !== null && $user->can(PermissionCatalogue::name(PermissionModule::Wallet, PermissionAction::AdjustWallet)),
            'can_correct' => $canCorrect,
            'preview' => $canCorrect ? $this->preview($request, $record, $corrections) : null,
        ]);
    }

    /**
     * The cash actually collected on a delivered Storefront COD order, as
     * staff correct it from the order page (D55): saved as the order's next
     * delivery outcome, so the owner's settlement rules work the profit out.
     * Open until the profit is credited.
     */
    public function confirmCod(Request $request, string $order, CorrectCodCollection $correct): RedirectResponse
    {
        [$record, $amount, $reason] = $this->codCorrection($request, $order);

        try {
            $correct->handle($this->person($request), $record, $amount, $reason);
        } catch (InvalidArgumentException|IllegalStateTransition $refused) {
            throw ValidationException::withMessages(['amount_collected' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('storefront_profit.flash.cod_confirmed')]);

        return back();
    }

    /**
     * What the correction would do to the Partner's profit, written nowhere.
     */
    public function previewCod(Request $request, string $order, CorrectCodCollection $correct): JsonResponse
    {
        [$record, $amount, $reason] = $this->codCorrection($request, $order);

        try {
            $plan = $correct->preview($record, $amount, $reason);
        } catch (InvalidArgumentException $refused) {
            return response()->json(['valid' => false, 'message' => $refused->getMessage()]);
        }

        return response()->json([
            'valid' => true,
            'message' => null,
            'cod_adjustment' => $plan['cod_adjustment']->jsonSerialize(),
            'preview' => array_map(fn (Money|string|null $value) => $value instanceof Money ? $value->jsonSerialize() : $value, $plan['preview']),
        ]);
    }

    /**
     * @return array{0: Order, 1: Money, 2: string|null}
     */
    protected function codCorrection(Request $request, string $order): array
    {
        /** @var Order|null $record */
        $record = Order::query()->where('public_id', $order)->first();
        abort_if($record === null, 404);
        Gate::authorize('recordCodCollection', $record);

        $validated = $request->validate([
            'amount_collected' => ['required', new DecimalAmountRule],
            // Not "reason": that one is filled with "No reason given." when
            // left out, and a shortfall must say why.
            'adjustment_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        return [
            $record,
            DecimalAmount::parse($validated['amount_collected'], Currency::from($record->currency_code)),
            isset($validated['adjustment_reason']) ? trim((string) $validated['adjustment_reason']) : null,
        ];
    }

    public function retry(Request $request, string $profit, SettleStorefrontProfit $settle): RedirectResponse
    {
        Gate::authorize(PermissionCatalogue::name(PermissionModule::Order, PermissionAction::Edit));

        try {
            $settle->retry($this->person($request), $this->find($profit));
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['retry' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('storefront_profit.flash.retried')]);

        return back();
    }

    public function correct(Request $request, string $profit, CorrectStorefrontProfitCost $correct): RedirectResponse
    {
        Gate::authorize(PermissionCatalogue::name(PermissionModule::Wallet, PermissionAction::AdjustWallet));

        $record = $this->find($profit);
        $validated = $request->validate([
            'line' => ['required', 'string'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*' => ['integer', 'min:0'],
            'reason' => ['required', 'string', 'min:'.CorrectStorefrontProfitCost::MINIMUM_REASON, 'max:1000'],
            'reference' => ['required', 'string', 'max:191'],
        ]);

        $actor = $this->person($request);

        try {
            $correct->handle(
                $actor,
                $record,
                $this->line($record, $validated['line']),
                $validated['allocations'],
                $validated['reason'],
                $validated['reference'],
                // Behind RequirePassword on the route: reaching here is the confirmation.
                passwordConfirmed: true,
                twoFactorEnabled: $actor->hasEnabledTwoFactorAuthentication(),
            );
        } catch (InvalidArgumentException|SensitiveActionRefused $refused) {
            throw ValidationException::withMessages(['allocations' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('storefront_profit.flash.corrected')]);

        return to_route('admin.storefront-profits.show', $record->public_id);
    }

    /**
     * Where every Storefront profit stands, counted on the server: pending (not
     * yet due), due (its hold has ended), released, reversed, blocked and
     * unresolved (a person must decide).
     *
     * @return array<string, int>
     */
    protected function summary(): array
    {
        $by = PartnerStorefrontProfit::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $due = PartnerStorefrontProfit::query()->due(CarbonImmutable::now())->count();
        $count = fn (string ...$statuses) => (int) collect($statuses)->sum(fn (string $status) => (int) ($by[$status] ?? 0));

        return [
            'pending' => $count(StorefrontProfitStatus::AwaitingFacts->value, StorefrontProfitStatus::Holding->value) - $due,
            'due' => $due,
            'released' => $count(StorefrontProfitStatus::Released->value),
            'reversed' => $count(StorefrontProfitStatus::Reversed->value),
            'blocked' => $count(StorefrontProfitStatus::Blocked->value),
            'unresolved' => $count(StorefrontProfitStatus::ReviewRequired->value, StorefrontProfitStatus::Failed->value),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(PartnerStorefrontProfit $profit): array
    {
        return [
            'id' => $profit->public_id,
            'order' => ['id' => $profit->order->public_id, 'reference' => $profit->order->reference],
            'partner' => ['name' => $profit->businessAccount->name, 'number' => $profit->businessAccount->partner_number],
            'status' => $profit->status->value,
            'status_label' => $profit->status->label(),
            'status_tone' => $profit->status->tone(),
            'status_reason' => $profit->status_reason,
            'selling' => $profit->selling_amount?->jsonSerialize(),
            'cost' => $profit->cost_amount?->jsonSerialize(),
            'profit' => $profit->profit_amount?->jsonSerialize(),
            'payment_method' => $profit->breakdown['payment_method'] ?? null,
            'delivery_charge' => isset($profit->breakdown['delivery_charge']) ? Money::fromDecimal((string) $profit->breakdown['delivery_charge'], Currency::from($profit->currency_code))->jsonSerialize() : null,
            // The Platform fee, or on an order paid before it the COD charge: never both (D140).
            'platform_fee' => isset($profit->breakdown['platform_fee_percent']) ? Money::fromDecimal((string) $profit->breakdown['platform_fee'], Currency::from($profit->currency_code))->jsonSerialize() : null,
            'platform_fee_percent' => isset($profit->breakdown['platform_fee_percent']) ? PlatformFeeRates::shown((string) $profit->breakdown['platform_fee_percent']) : null,
            'cod_charge' => isset($profit->breakdown['cod_charge']) && ! isset($profit->breakdown['platform_fee_percent']) ? Money::fromDecimal((string) $profit->breakdown['cod_charge'], Currency::from($profit->currency_code))->jsonSerialize() : null,
            'gateway_fee' => isset($profit->breakdown['gateway_fee']) ? Money::fromDecimal((string) $profit->breakdown['gateway_fee'], Currency::from($profit->currency_code))->jsonSerialize() : null,
            'gateway_fee_percent' => $profit->breakdown['gateway_fee_percent'] ?? null,
            'gateway_fee_payer' => $profit->breakdown['gateway_fee_payer'] ?? null,
            'formula_version' => $profit->formula_version,
            // The first credit and any top-up since.
            'released' => $profit->creditedTotal()->jsonSerialize(),
            'reversed' => $profit->reversed_amount->jsonSerialize(),
            'delivered_at' => $profit->delivered_at?->toIso8601String(),
            'collected_at' => $profit->collected_at?->toIso8601String(),
            'release_at' => $profit->release_at?->toIso8601String(),
        ];
    }

    /**
     * The Partner's purchase lots of this line's product, bought before the sale
     * and with a known cost: what finance may choose from.
     *
     * @return list<array{id: string, purchased_at: string, quantity: int, unit_cost: array<string, mixed>|null, source: string|null}>
     */
    protected function candidateLots(OrderItem $item): array
    {
        $stockItemId = $item->stockReservation?->partner_stock_item_id;

        if ($stockItemId === null) {
            return [];
        }

        return array_values(PartnerStockCostLot::query()
            ->with('sourceOrder:id,reference')
            ->where('partner_stock_item_id', $stockItemId)
            ->where('cost_is_known', true)
            // A moved lot is a slice of a purchase lot already offered.
            ->where('provenance', '<>', PartnerStockCostLot::PROVENANCE_TRANSFER)
            ->where('purchased_at', '<=', $item->order->placed_at)
            ->orderBy('purchased_at')
            ->get()
            ->map(fn (PartnerStockCostLot $lot) => [
                'id' => $lot->public_id,
                'purchased_at' => $lot->purchased_at->toIso8601String(),
                'quantity' => $lot->purchased_quantity,
                'unit_cost' => $lot->unit_cost?->jsonSerialize(),
                'source' => $lot->sourceOrder?->reference,
            ])
            ->all());
    }

    /**
     * What a chosen set of lots would make the line cost — worked out here, never
     * in the browser. Null until something has been chosen.
     *
     * @return array<string, mixed>|null
     */
    protected function preview(Request $request, PartnerStorefrontProfit $profit, CorrectStorefrontProfitCost $corrections): ?array
    {
        $lineId = $request->string('preview_line')->toString();
        $allocations = array_filter(array_map('intval', (array) $request->input('preview_allocations', [])), fn (int $units) => $units > 0);

        if ($lineId === '' || $allocations === []) {
            return null;
        }

        try {
            $result = $corrections->preview($profit, $this->line($profit, $lineId), $allocations);
        } catch (InvalidArgumentException $refused) {
            return ['line' => $lineId, 'error' => $refused->getMessage()];
        }

        return [
            'line' => $lineId,
            'cost' => $result['cost']->jsonSerialize(),
            'line_profit' => $result['line_profit']->jsonSerialize(),
            'error' => null,
        ];
    }

    protected function find(string $profit): PartnerStorefrontProfit
    {
        /** @var PartnerStorefrontProfit|null $record */
        $record = PartnerStorefrontProfit::query()->with(['order', 'businessAccount'])->where('public_id', $profit)->first();
        abort_if($record === null, 404);

        return $record;
    }

    protected function line(PartnerStorefrontProfit $profit, string $line): OrderItem
    {
        /** @var OrderItem|null $item */
        $item = OrderItem::query()->with(['order', 'stockReservation'])->where('order_id', $profit->order_id)->where('public_id', $line)->first();
        abort_if($item === null, 404);

        return $item;
    }

    protected function person(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
