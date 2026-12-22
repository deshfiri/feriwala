<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Queries\PartnerSearch;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\PartnerStockTransfer;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\Policies\InventoryPolicy;
use App\Domain\Inventory\Queries\PartnerStockCheck;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Partners' stored units, by Banij warehouse, with the stock check beside them
 * (step 6 of the My Products plan) -- staff with `inventory.view` only.
 *
 * A Partner never reaches this: {@see InventoryPolicy} refuses anyone who
 * belongs to a business account, and it is the only place warehouse names are
 * put next to a Partner's stock. Like central stock, no price is part of these
 * rows: the screen counts units.
 */
class PartnerStockController extends Controller
{
    public const PER_PAGE = 25;

    public function __construct(
        protected PartnerStockCheck $check,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        abort_unless(InventoryPolicy::canViewAny($actor), 403);

        $filters = $this->filters($request);
        $warehouses = $this->warehouses();

        $page = $this->query($filters, $warehouses)->paginate(self::PER_PAGE)->withQueryString();
        $figures = $this->check->forItems($page->getCollection());

        return Inertia::render('admin/inventory/partner-stock', [
            'items' => $page->through(fn (PartnerStockItem $item) => $this->row($item, $figures[$item->id] ?? null, $warehouses)),
            'filters' => $filters,
            'warehouses' => $warehouses->map(fn (Warehouse $warehouse) => $this->warehouse($warehouse))->values()->all(),
            'summary' => $this->check->summary(),
        ]);
    }

    /**
     * One Partner's units of one product: where they are, the lots behind them,
     * and every move between warehouses.
     */
    public function show(Request $request, string $item): Response
    {
        $actor = $this->actor($request);

        abort_unless(InventoryPolicy::canViewAny($actor), 403);

        /** @var PartnerStockItem $record */
        $record = PartnerStockItem::query()
            ->with(['account:id,public_id,name', 'product:id,public_id,name,sku,deleted_at', 'variant:id,public_id,product_id,sku'])
            ->where('public_id', $item)
            ->firstOrFail();

        $warehouses = $this->warehouses();
        $figures = $this->check->forItems([$record]);

        return Inertia::render('admin/inventory/partner-stock-item', [
            'item' => $this->row($record, $figures[$record->id] ?? null, $warehouses),

            // The lots still holding free units, oldest first: the order a sale
            // or a move takes them in.
            'lots' => PartnerStockCostLot::query()
                ->with('sourceOrder:id,reference')
                ->where('partner_stock_item_id', $record->id)
                ->where('remaining_quantity', '>', 0)
                ->orderBy('purchased_at')
                ->orderBy('id')
                ->get()
                ->map(fn (PartnerStockCostLot $lot) => [
                    'id' => $lot->public_id,
                    'warehouse' => $this->warehouseOf($lot->warehouse_id, $warehouses),
                    'provenance' => $lot->provenance,
                    'provenance_label' => __('inventory.partner_stock.provenance.'.$lot->provenance),
                    'order' => $lot->sourceOrder?->reference,
                    'purchased_at' => $lot->purchased_at->toIso8601String(),
                    'remaining' => $lot->remaining_quantity,
                    'quantity' => $lot->purchased_quantity,
                ])
                ->all(),

            'transfers' => PartnerStockTransfer::query()
                ->with('actor:id,name')
                ->where('partner_stock_item_id', $record->id)
                ->orderByDesc('id')
                ->limit(50)
                ->get()
                ->map(fn (PartnerStockTransfer $transfer) => [
                    'id' => $transfer->public_id,
                    'from' => $this->warehouseOf($transfer->from_warehouse_id, $warehouses),
                    'to' => $this->warehouseOf($transfer->to_warehouse_id, $warehouses),
                    'quantity' => $transfer->quantity,
                    'reason' => $transfer->reason,
                    'actor' => $transfer->actor?->name,
                    'created_at' => $transfer->created_at->toIso8601String(),
                ])
                ->all(),

            // Where units may be moved to: a switched-off warehouse takes none.
            'destinations' => $warehouses
                ->filter(fn (Warehouse $warehouse) => $warehouse->is_active)
                ->map(fn (Warehouse $warehouse) => $this->warehouse($warehouse))
                ->values()
                ->all(),

            'can' => [
                'transfer' => InventoryPolicy::canEdit($actor),
            ],
        ]);
    }

    /**
     * @return array{search: string|null, warehouse: string|null, check: string|null}
     */
    protected function filters(Request $request): array
    {
        $search = trim($request->string('search')->toString());
        $warehouse = $request->string('warehouse')->toString();

        return [
            'search' => $search === '' ? null : mb_substr($search, 0, 100),
            'warehouse' => preg_match('/^[0-9A-Za-z]{26}$/', $warehouse) === 1 ? $warehouse : null,
            'check' => $request->string('check')->toString() === 'attention' ? 'attention' : null,
        ];
    }

    /**
     * @param  array{search: string|null, warehouse: string|null, check: string|null}  $filters
     * @param  Collection<int, Warehouse>  $warehouses
     * @return EloquentBuilder<PartnerStockItem>
     */
    protected function query(array $filters, Collection $warehouses): EloquentBuilder
    {
        $term = $filters['search'] === null ? null : '%'.addcslashes($filters['search'], '%_\\').'%';
        $warehouse = $filters['warehouse'] === null ? null : $warehouses->firstWhere('public_id', $filters['warehouse']);

        $query = PartnerStockItem::query()
            ->with(['account:id,public_id,name', 'product:id,public_id,name,sku,deleted_at', 'variant:id,public_id,product_id,sku'])
            ->when($term !== null, fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereIn('business_account_id', app(PartnerSearch::class)->ids((string) $filters['search']) ?? [])
                // The relation already includes a deleted Product.
                ->orWhereHas('product', fn (Builder $product) => $product
                    ->where(fn (Builder $match) => $match->where('name', 'ilike', $term)->orWhere('sku', 'ilike', $term)))
                ->orWhereHas('variant', fn (Builder $variant) => $variant->where('sku', 'ilike', $term))));

        if ($filters['warehouse'] !== null) {
            // An unknown warehouse id matches nothing rather than everything.
            $query = PartnerStockCheck::inWarehouse($query, $warehouse instanceof Warehouse ? $warehouse->id : 0);
        }

        if ($filters['check'] === 'attention') {
            $query = PartnerStockCheck::needingAttention($query);
        }

        return $query->orderByDesc('updated_at')->orderByDesc('id');
    }

    /**
     * @param  array{warehouses: array<int, array{free: int, held: int}>, issues: list<array{code: string, message: string}>}|null  $figures
     * @param  Collection<int, Warehouse>  $warehouses
     * @return array<string, mixed>
     */
    protected function row(PartnerStockItem $item, ?array $figures, Collection $warehouses): array
    {
        return [
            'id' => $item->public_id,
            'business' => [
                'id' => $item->account->public_id,
                'name' => $item->account->name,
            ],
            'sku' => $item->variant->sku ?? $item->product->sku,
            'product' => [
                'name' => $item->product->name,
                'deleted' => $item->product->trashed(),
            ],
            'buckets' => $item->buckets(),
            'warehouses' => collect($figures['warehouses'] ?? [])
                ->map(fn (array $units, int $warehouseId) => [
                    'warehouse' => $this->warehouseOf($warehouseId === 0 ? null : $warehouseId, $warehouses),
                    'free' => $units['free'],
                    'held' => $units['held'],
                ])
                ->values()
                ->all(),
            'issues' => $figures['issues'] ?? [],
            'updated_at' => $item->updated_at->toIso8601String(),
        ];
    }

    /**
     * @return Collection<int, Warehouse>
     */
    protected function warehouses(): Collection
    {
        return Warehouse::query()->inPriorityOrder()->get()->keyBy('id');
    }

    /**
     * @return array{id: string, code: string, name: string, is_active: bool}
     */
    protected function warehouse(Warehouse $warehouse): array
    {
        return [
            'id' => $warehouse->public_id,
            'code' => $warehouse->code,
            'name' => $warehouse->name,
            'is_active' => $warehouse->is_active,
        ];
    }

    /**
     * A warehouse by id, or null when it is not known.
     *
     * @param  Collection<int, Warehouse>  $warehouses
     * @return array{id: string, code: string, name: string, is_active: bool}|null
     */
    protected function warehouseOf(?int $warehouseId, Collection $warehouses): ?array
    {
        $warehouse = $warehouseId === null ? null : $warehouses->get($warehouseId);

        return $warehouse instanceof Warehouse ? $this->warehouse($warehouse) : null;
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
