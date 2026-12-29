<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Supplier\Actions\AdvanceSupplierFulfilmentCommitment;
use App\Domain\Supplier\Actions\HandOverSupplierGoods;
use App\Domain\Supplier\Actions\ReleaseSupplierCommitment;
use App\Domain\Supplier\Actions\WithdrawSupplierCommitment;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Enums\SupplyMode;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Http\Controllers\Controller;
use App\Support\Search\Search;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * A Supplier's own fulfilment commitments (Advanced Order Management batch,
 * Commit 2) — the self-service counterpart to the admin Order Detail panel,
 * built in the Supplier Bulk Product Listing batch, D25's authorization
 * boundary.
 *
 * Scoped through the authenticated Supplier's own offers, the same `whereHas`
 * pattern {@see AllocationController}/{@see PayableController} already use:
 * a commitment belonging to a different Supplier is a 404, never a chance to
 * act on it. The payload is deliberately narrow — product, SKU, quantity,
 * dates, status, this Supplier's own rate context — never the buyer's
 * identity or address, and never another Supplier's rate (nothing here ever
 * touches another offer).
 */
class FulfilmentController extends Controller
{
    public const PER_PAGE = 20;

    public function __construct(
        protected AdvanceSupplierFulfilmentCommitment $advance,
        protected ReleaseSupplierCommitment $release,
        protected HandOverSupplierGoods $handover,
        protected SupplierPayableBreakdowns $breakdowns,
    ) {}

    public function index(Request $request): Response
    {
        $supplier = $this->supplier($request);

        $commitments = SupplierFulfilmentCommitment::query()
            ->whereHas('offer', fn ($query) => $query->where('supplier_id', $supplier->id))
            ->with(['offer.product', 'offer.variant.values', 'allocation', 'orderItem.order', 'receipt', 'stockOrderPayable'])
            ->tap(fn ($query) => Search::in($query, $request->string('search')->toString(), [
                Search::code('supplier_fulfilment_commitments.reference'),
                Search::related('supplier_fulfilment_commitments.order_item_id', OrderItem::query()->select('order_items.id'), [
                    Search::text('order_items.product_name'),
                    Search::text('order_items.variant_label'),
                    Search::code('order_items.sku'),
                    Search::related('order_items.order_id', Order::query()->select('orders.id'), [Search::code('orders.reference')]),
                ]),
                Search::related('supplier_fulfilment_commitments.supplier_offer_id', SupplierOffer::query()->select('supplier_offers.id'), [
                    Search::product('supplier_offers.product_id'),
                    Search::related('supplier_offers.product_variant_id', ProductVariant::query()->select('product_variants.id'), [Search::code('product_variants.sku')]),
                ]),
            ]))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (SupplierFulfilmentCommitment $commitment) => $this->row($commitment));

        return Inertia::render('supplier/fulfilment/index', ['commitments' => $commitments]);
    }

    public function show(Request $request, string $commitment): Response
    {
        $supplier = $this->supplier($request);
        $model = $this->commitment($supplier, $commitment, ['offer.product', 'offer.variant.values', 'allocation', 'orderItem.order', 'receipt', 'statusHistory', 'stockOrderPayable']);

        return Inertia::render('supplier/fulfilment/show', ['commitment' => [
            ...$this->row($model, detailed: true),
            'platform_fee' => $this->platformFee($model),
        ]]);
    }

    /**
     * Confirm, decline, start preparing or mark ready — the Supplier's own
     * moves on their commitment. Decline (= the existing `Cancelled`
     * transition, recorded with this Supplier as its source — there is no
     * separate Declined status) requires a reason. A Supplier never marks a
     * commitment Failed themselves; that stays a staff-initiated move.
     */
    public function advance(Request $request, string $commitment): RedirectResponse
    {
        $supplier = $this->supplier($request);
        $model = $this->commitment($supplier, $commitment, ['offer']);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['confirm', 'decline', 'start_preparing', 'mark_ready', 'confirm_handover'])],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:action,decline'],
            'expected_ready_at' => ['nullable', 'date', 'after:now'],
        ]);

        $expectedReadyAt = isset($validated['expected_ready_at'])
            ? CarbonImmutable::parse($validated['expected_ready_at'])
            : null;

        try {
            match ($validated['action']) {
                'confirm' => $this->advance->confirm($model, null, SupplierStatusChangeSource::Supplier, $expectedReadyAt),
                'decline' => $this->release->handle($model, $validated['reason'], null, SupplierStatusChangeSource::Supplier),
                'start_preparing' => $this->advance->startPreparing($model, null, SupplierStatusChangeSource::Supplier),
                'mark_ready' => $this->advance->markReady($model, null, SupplierStatusChangeSource::Supplier),
                'confirm_handover' => $this->handover->byVendor($model),
                default => throw new InvalidArgumentException("Unknown fulfilment commitment action [{$validated['action']}]."),
            };
        } catch (IllegalStateTransition) {
            throw ValidationException::withMessages(['action' => __('supplier.fulfilment.moved_on')]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['action' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('supplier.fulfilment.updated')]);

        return back();
    }

    /**
     * The Platform fee on what the vendor is paid for this order (D140), with the units
     * taken off before it, or null when there is none.
     *
     * @return array{state: string, taken_off: list<array{label: string, quantity: int, amount: array<string, mixed>}>, percent: string, base: array<string, mixed>, amount: array<string, mixed>, net: array<string, mixed>}|null
     */
    protected function platformFee(SupplierFulfilmentCommitment $commitment): ?array
    {
        $payable = $commitment->findPayable();
        $breakdown = $payable === null ? null : $this->breakdowns->of($payable)->toArray();

        return $breakdown === null || $breakdown['platform_fee'] === null ? null : [
            ...$breakdown['platform_fee'],
            'state' => $breakdown['state'],
            'taken_off' => $breakdown['taken_off'],
            'net' => $breakdown['net'],
        ];
    }

    /**
     * @param  array<int, string>  $with
     */
    protected function commitment(Supplier $supplier, string $publicId, array $with = []): SupplierFulfilmentCommitment
    {
        /** @var SupplierFulfilmentCommitment $model */
        $model = SupplierFulfilmentCommitment::query()
            ->whereHas('offer', fn ($query) => $query->where('supplier_id', $supplier->id))
            ->where('public_id', $publicId)
            ->with($with)
            ->firstOrFail();

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(SupplierFulfilmentCommitment $commitment, bool $detailed = false): array
    {
        $offer = $commitment->offer;
        $supplied = $commitment->suppliedItem();
        $rate = $supplied['rate'];

        // The verbs a Supplier sees for themselves -- "Decline", never
        // "Cancel" -- derived from the same transitionsTo() the admin panel
        // reads, so no route this Supplier may legally take is ever missing
        // a button. `fail` is never offered: a Supplier does not mark their
        // own commitment Failed.
        $actionsByTransition = [
            FulfilmentCommitmentStatus::Confirmed->value => 'confirm',
            FulfilmentCommitmentStatus::Preparing->value => 'start_preparing',
            FulfilmentCommitmentStatus::Ready->value => 'mark_ready',
            FulfilmentCommitmentStatus::HandedOver->value => 'confirm_handover',
            FulfilmentCommitmentStatus::Cancelled->value => 'decline',
        ];

        return [
            'id' => $commitment->public_id,
            'reference' => $commitment->reference,
            'status' => $commitment->status->value,
            'status_label' => $commitment->status->label(),
            'status_tone' => $commitment->status->tone(),
            'is_terminal' => $commitment->status->isTerminal(),
            'product_name' => $supplied['product_name'],
            'sku' => $supplied['sku'],
            'variant' => $supplied['variant'],
            'quantity' => $commitment->quantity,
            // A purchase request from Banij (D131): its number, the agreed
            // rate and total, when it was given, and how to hand it over.
            // Never the customer, a partner, Banij's price or its margin.
            'order_reference' => $supplied['order_reference'],
            // Banij ordering stock for its own warehouse: no customer order (D131).
            'is_stock_order' => $commitment->isStockOrder(),
            'rate' => $rate?->jsonSerialize(),
            'total' => $rate?->multipliedBy($commitment->quantity)->jsonSerialize(),
            'allocated_at' => $commitment->created_at?->toIso8601String(),
            'pickup_instructions' => $commitment->pickup_instructions,
            'handed_over_at' => $commitment->handed_over_at?->toIso8601String(),
            'receipt' => $commitment->receipt === null ? null : [
                'received' => $commitment->receipt->received_quantity,
                'approved' => $commitment->receipt->approved_quantity,
                'rejected' => $commitment->receipt->rejected_quantity,
                'condition' => $commitment->receipt->condition,
                'note' => $commitment->receipt->note,
            ],
            'supply_mode' => $offer->supply_mode->value,
            'supply_mode_label' => $offer->supply_mode->label(),
            'lead_time_days' => $offer->lead_time_days,
            'due_at' => $commitment->due_at?->toIso8601String(),
            'confirmation_due_at' => $commitment->confirmation_due_at?->toIso8601String(),
            // Asked for only when nothing already fixes a date -- the offer
            // declared neither an expected-availability date nor a lead time.
            'needs_expected_ready_at' => $offer->supply_mode !== SupplyMode::ReadyStock
                && $offer->expected_availability_at === null
                && $offer->lead_time_days === null,
            'expected_ready_at' => $commitment->expected_ready_at?->toIso8601String(),
            'failed_reason' => $commitment->failed_reason,
            'cancelled_reason' => WithdrawSupplierCommitment::inWords($commitment->cancelled_reason),
            // The vendor turned it down itself, or Banij cancelled it.
            'was_declined' => $detailed && $commitment->wasDeclined(),
            'available_actions' => array_values(array_filter(array_map(
                fn (FulfilmentCommitmentStatus $to) => $actionsByTransition[$to->value] ?? null,
                $commitment->status->transitionsTo(),
            ))),
            'history' => $detailed ? $commitment->statusHistory->map(fn ($change) => [
                'previous_status' => $change->previous_status?->label(),
                'new_status' => $change->new_status->label(),
                'changed_by' => $change->source->label(),
                'changed_at' => $change->changed_at->toIso8601String(),
                'reason' => WithdrawSupplierCommitment::inWords($change->reason),
            ])->all() : null,
        ];
    }

    protected function supplier(Request $request): Supplier
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        return $supplier;
    }
}
