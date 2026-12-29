<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Supplier\Actions\AdvanceSupplierFulfilmentCommitment;
use App\Domain\Supplier\Actions\HandOverSupplierGoods;
use App\Domain\Supplier\Actions\PlaceSupplierStockOrder;
use App\Domain\Supplier\Actions\RecordSupplierGoodsReceipt;
use App\Domain\Supplier\Actions\ReleaseSupplierCommitment;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierGoodsReceipt;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Queries\StaffCommitmentSummary;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Search\Search;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Stock Banij orders from vendors for its own warehouse, with no customer
 * order behind it (D131, release 3): placed from a vendor offer, then taken
 * through the same vendor order steps as an order line (pickup instructions,
 * collection, Banij's check), from its own page.
 *
 * Seeing them needs `supplier_stock.view` and `supplier_pricing.view` (the
 * vendor's rate is shown); placing and moving them needs `supplier_stock.edit`.
 */
class SupplierStockOrderController extends Controller
{
    public function __construct(
        protected AdvanceSupplierFulfilmentCommitment $advance,
        protected HandOverSupplierGoods $handover,
        protected ReleaseSupplierCommitment $release,
    ) {}

    public function index(Request $request): Response
    {
        $this->mayView($request);

        $orders = SupplierFulfilmentCommitment::query()
            ->whereNull('order_item_id')
            ->with(['offer.supplier:id,business_name', 'offer.product:id,name', 'offer.variant.values', 'warehouse:id,name', 'stockOrderPayable'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->tap(fn ($query) => Search::in($query, $request->string('search')->toString(), [
                Search::code('supplier_fulfilment_commitments.reference'),
                Search::related('supplier_fulfilment_commitments.supplier_offer_id', SupplierOffer::query()->select('supplier_offers.id'), [Search::product('supplier_offers.product_id'), Search::vendor('supplier_offers.supplier_id')]),
                Search::related('supplier_fulfilment_commitments.warehouse_id', Warehouse::query()->select('warehouses.id'), [Search::text('warehouses.name')]),
            ]))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (SupplierFulfilmentCommitment $order) => $this->row($order));

        return Inertia::render('admin/supplier-stock-orders/index', [
            'orders' => $orders,
            'statuses' => array_map(
                fn (FulfilmentCommitmentStatus $case) => ['value' => $case->value, 'label' => $case->label()],
                FulfilmentCommitmentStatus::cases(),
            ),
        ]);
    }

    public function show(Request $request, string $order): Response
    {
        $this->mayView($request);

        $model = $this->stockOrder($order, ['offer.supplier', 'offer.product', 'offer.variant.values', 'warehouse', 'requestedBy', 'receipt', 'statusHistory.changedBy', 'stockOrderPayable']);
        $canManage = $this->canManage($request);

        return Inertia::render('admin/supplier-stock-orders/show', [
            'order' => [
                ...$this->row($model),
                'requested_by' => $model->requestedBy?->name,
                'payable_id' => $model->stockOrderPayable?->public_id,
                'commitment' => StaffCommitmentSummary::for($model, $model->offer, $canManage),
            ],
        ]);
    }

    public function store(Request $request, PlaceSupplierStockOrder $place): RedirectResponse
    {
        $validated = $request->validate([
            'offer' => ['required', 'string'],
            'warehouse' => ['required', 'string'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'pickup_instructions' => ['nullable', 'string', 'max:1000'],
        ]);

        $offer = SupplierOffer::query()->where('public_id', $validated['offer'])->firstOrFail();
        $warehouse = Warehouse::query()->where('public_id', $validated['warehouse'])->firstOrFail();

        try {
            $placed = $place->handle($offer, $warehouse, (int) $validated['quantity'], $this->actor($request), $validated['pickup_instructions'] ?? null);
        } catch (AuthorizationException) {
            abort(403);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['quantity' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('supplier.admin.stock_orders.placed')]);

        return to_route('admin.supplier-stock-orders.show', $placed->public_id);
    }

    public function advance(Request $request, string $order): RedirectResponse
    {
        $model = $this->managed($request, $order);
        $actor = $this->actor($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['confirm', 'start_preparing', 'mark_ready', 'collect', 'fail', 'cancel'])],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:action,fail,cancel'],
        ]);

        try {
            match ($validated['action']) {
                'confirm' => $this->advance->confirm($model, $actor),
                'start_preparing' => $this->advance->startPreparing($model, $actor),
                'mark_ready' => $this->advance->markReady($model, $actor),
                'collect' => $this->handover->collected($model, $actor, $validated['reason'] ?? null),
                'fail' => $this->release->handle($model, $validated['reason'], $actor, SupplierStatusChangeSource::Staff, failed: true),
                'cancel' => $this->release->handle($model, $validated['reason'], $actor, SupplierStatusChangeSource::Staff),
                default => throw new InvalidArgumentException("Unknown action [{$validated['action']}]."),
            };
        } catch (InvalidArgumentException|IllegalStateTransition $exception) {
            throw ValidationException::withMessages(['action' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.commitment_updated')]);

        return back();
    }

    public function check(Request $request, string $order, RecordSupplierGoodsReceipt $record): RedirectResponse
    {
        $model = $this->managed($request, $order);

        $validated = $request->validate([
            'received' => ['required', 'integer', 'min:0'],
            'approved' => ['required', 'integer', 'min:0', 'lte:received'],
            'condition' => ['required', Rule::in(SupplierGoodsReceipt::CONDITIONS)],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $record->handle($model, $this->actor($request), (int) $validated['received'], (int) $validated['approved'], $validated['condition'], $validated['note'] ?? null);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['approved' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.vendor_goods_checked')]);

        return back();
    }

    public function pickup(Request $request, string $order): RedirectResponse
    {
        $model = $this->managed($request, $order);

        $validated = $request->validate(['pickup_instructions' => ['nullable', 'string', 'max:1000']]);

        if ($model->status->isHandedOver() || $model->status->isTerminal()) {
            throw ValidationException::withMessages(['pickup_instructions' => __('orders.admin.vendor_pickup_closed')]);
        }

        $text = trim((string) ($validated['pickup_instructions'] ?? ''));
        $model->forceFill(['pickup_instructions' => $text === '' ? null : $text])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.vendor_pickup_saved')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(SupplierFulfilmentCommitment $order): array
    {
        $supplied = $order->suppliedItem();
        $rate = $supplied['rate'];

        return [
            'id' => $order->public_id,
            'reference' => $order->reference,
            'supplier' => $order->offer->supplier->business_name,
            'product_name' => $supplied['product_name'],
            'variant' => $supplied['variant'],
            'quantity' => $order->quantity,
            'warehouse' => $order->warehouse?->name,
            'rate' => $rate?->jsonSerialize(),
            'total' => $rate?->multipliedBy($order->quantity)->jsonSerialize(),
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'status_tone' => $order->status->tone(),
            'created_at' => $order->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>  $with
     */
    protected function stockOrder(string $order, array $with = []): SupplierFulfilmentCommitment
    {
        /** @var SupplierFulfilmentCommitment $model */
        $model = SupplierFulfilmentCommitment::query()
            ->whereNull('order_item_id')
            ->where('public_id', $order)
            ->with($with)
            ->firstOrFail();

        return $model;
    }

    protected function managed(Request $request, string $order): SupplierFulfilmentCommitment
    {
        abort_unless($this->canManage($request), 403);

        return $this->stockOrder($order, ['offer']);
    }

    protected function mayView(Request $request): void
    {
        $user = $this->actor($request);

        abort_unless(
            $user->can(PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::View))
            && $user->can(PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View)),
            403,
        );
    }

    protected function canManage(Request $request): bool
    {
        $user = $this->actor($request);

        return $user->can(PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::Edit))
            && $user->can(PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View));
    }

    protected function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
