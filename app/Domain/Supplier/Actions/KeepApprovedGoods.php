<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockLedger;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Models\User;
use Illuminate\Log\LogManager;

/**
 * Goods Banij approved, and so bought, go into its own stock (D131).
 *
 * A stock order's go into the warehouse Banij ordered them for. An order line's go out to
 * its customer; where the line is not going ahead, they stay with Banij and go into its
 * default warehouse, to be sold like the rest (2026-12-29: they were in nobody's stock).
 * As the vendor's own product: its offer may be for another one than the line's.
 *
 * Never goods Banij does not pay for: those are the vendor's still. That is one whose
 * payment ended with its order, as a payment on the rule before D131 does.
 *
 * Once for each vendor order, under the movement's key, whoever asks again.
 */
class KeepApprovedGoods
{
    public function __construct(
        protected StockLedger $ledger,
        protected LogManager $log,
    ) {}

    /** @param User|null $actor null when nobody in particular ended the order */
    public function handle(SupplierFulfilmentCommitment $vendorOrder, int $approved, ?User $actor): ?StockMovement
    {
        $payable = $vendorOrder->findPayable();

        if ($approved < 1 || $payable === null || $payable->status === PayableStatus::Cancelled) {
            return null;
        }

        $stock = self::stockFor($vendorOrder);

        if ($stock === null) {
            $this->log->channel('supplier')->error('Goods bought from a vendor have no warehouse to go into', [
                'vendor_order' => $vendorOrder->reference,
                'approved' => $approved,
            ]);

            return null;
        }

        return $this->ledger->move(
            $stock,
            null,
            StockBucket::Available,
            $approved,
            StockMovementType::Adjustment,
            new MovementContext(
                reason: $vendorOrder->isStockOrder()
                    ? 'Bought from the vendor on stock order '.$vendorOrder->reference.'.'
                    : 'Bought from the vendor on '.$vendorOrder->reference.', for an order line that did not go ahead.',
                actorId: $actor?->id,
                sourceType: $vendorOrder->isStockOrder() ? 'supplier_stock_order' : 'supplier_fulfilment_commitment',
                sourceId: $vendorOrder->id,
                idempotencyKey: self::key($vendorOrder),
            ),
        );
    }

    /**
     * Banij's stock record these goods belong in: the warehouse a stock order was for, else
     * the default one, as the vendor's own product. Null where Banij has no warehouse.
     */
    public static function stockFor(SupplierFulfilmentCommitment $vendorOrder): ?StockItem
    {
        $warehouseId = $vendorOrder->isStockOrder()
            ? $vendorOrder->warehouse_id
            : Warehouse::query()->active()->inPriorityOrder()->value('id');

        if ($warehouseId === null) {
            return null;
        }

        /** @var StockItem $stock */
        $stock = StockItem::query()->firstOrCreate([
            'warehouse_id' => $warehouseId,
            'product_id' => $vendorOrder->offer->product_id,
            'product_variant_id' => $vendorOrder->offer->product_variant_id,
        ]);

        return $stock;
    }

    /** Whether these goods went into Banij's stock here already. */
    public static function wasKept(SupplierFulfilmentCommitment $vendorOrder): bool
    {
        return StockMovement::query()->where('idempotency_key', self::key($vendorOrder))->exists();
    }

    protected static function key(SupplierFulfilmentCommitment $vendorOrder): string
    {
        return ($vendorOrder->isStockOrder() ? 'supplier-stock-order-received:' : 'supplier-goods-kept:').$vendorOrder->public_id;
    }
}
