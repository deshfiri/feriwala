<?php

namespace App\Domain\Supplier\Queries;

use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Supplier\Data\SupplierAllocatedLine;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Support\Search\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The order lines allocated to one Supplier, for its own screens (D25, P13-21).
 *
 * A line reaches a Supplier in one of two ways, and both are read here:
 *
 * - **At checkout** (wholesale, preferred offer): the Supplier is snapshotted on
 *   the line itself, `order_items.supplier_id`.
 * - **By staff** ({@see AllocateOrderLineSource}): an
 *   `order_item_allocations` row names the Supplier and the line is left as it
 *   was. Store-order lines only ever arrive this way. Only an allocation still
 *   `active` counts: a superseded or released one is no longer the Supplier's.
 *
 * Everything shown is this Supplier's own share. The payable eager load is
 * constrained to the Supplier, because a line split between sources carries a
 * payable for each — `OrderItem::supplierPayable()` alone would hand one
 * Supplier whichever payable the database returned first.
 */
class SupplierAllocatedLines
{
    public const PER_PAGE = 20;

    /**
     * Newest first, each line presented as this Supplier's share of it.
     * Searched by the order, the product, or this Supplier's own payable.
     *
     * @return LengthAwarePaginator<int, SupplierAllocatedLine>
     */
    public function paginate(Supplier $supplier, ?string $search = null): LengthAwarePaginator
    {
        return $this->query($supplier, withReversals: false)
            // As the order stands: a line a change replaced is nothing to supply (D71).
            ->whereNull('superseded_by_revision_id')
            ->tap(fn (Builder $query) => Search::in($query, $search, [
                Search::related('order_items.order_id', Order::query()->select('orders.id'), [Search::code('orders.reference')]),
                Search::text('order_items.product_name'),
                Search::related('order_items.id', SupplierPayable::query()->where('supplier_payables.supplier_id', $supplier->id)->select('supplier_payables.order_item_id'), [Search::code('supplier_payables.reference')]),
            ]))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (OrderItem $item) => $this->present($item, $supplier));
    }

    /**
     * One line by its public id, or a 404 when it is not this Supplier's.
     *
     * @throws ModelNotFoundException<OrderItem>
     */
    public function find(Supplier $supplier, string $publicId): SupplierAllocatedLine
    {
        /** @var OrderItem $item */
        $item = $this->query($supplier, withReversals: true)
            ->where('public_id', $publicId)
            ->firstOrFail();

        return $this->present($item, $supplier);
    }

    /**
     * @return Builder<OrderItem>
     */
    protected function query(Supplier $supplier, bool $withReversals): Builder
    {
        $reversals = $withReversals ? ['reversals'] : [];

        return OrderItem::query()
            ->where(fn (Builder $query) => $query
                ->where('supplier_id', $supplier->id)
                ->orWhereHas('activeAllocations', fn (Builder $allocation) => $allocation->where('supplier_id', $supplier->id)))
            ->with([
                'order:id,reference,status,placed_at',
                'product:id,name',
                'variant:id,public_id',
                // The checkout payable: this Supplier's, and not one raised by an allocation.
                'supplierPayable' => fn (Relation $payable) => $payable
                    ->where('supplier_id', $supplier->id)
                    ->whereNull('order_item_allocation_id')
                    ->with($reversals),
                'activeAllocations' => fn (Relation $allocation) => $allocation
                    ->where('supplier_id', $supplier->id)
                    ->with(['payable' => fn (Relation $payable) => $payable->with($reversals)]),
            ]);
    }

    protected function present(OrderItem $item, Supplier $supplier): SupplierAllocatedLine
    {
        if ($item->supplier_id === $supplier->id) {
            return new SupplierAllocatedLine(
                item: $item,
                quantity: $item->supplier_allocated_quantity,
                supplierRate: $item->supplier_rate,
                allocatedAt: $item->supplier_allocated_at,
                payable: $item->supplierPayable,
            );
        }

        $allocations = $item->activeAllocations;
        $rates = $allocations->map(fn (OrderItemAllocation $allocation) => $allocation->unit_cost)
            ->unique(fn ($rate) => $rate->currency->value.':'.$rate->toDecimal());

        /** @var OrderItemAllocation|null $latest */
        $latest = $allocations->sortByDesc('id')->first();

        return new SupplierAllocatedLine(
            item: $item,
            quantity: (int) $allocations->sum('quantity'),
            supplierRate: $rates->count() === 1 ? $rates->first() : null,
            allocatedAt: $allocations->min('allocated_at'),
            payable: $latest?->payable,
        );
    }
}
