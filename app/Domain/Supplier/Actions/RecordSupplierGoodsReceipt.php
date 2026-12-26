<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\StockLedger;
use App\Domain\Order\Actions\AdvanceOrderFulfilmentStatus;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierGoodsReceipt;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Models\User;
use App\Notifications\Supplier\SupplierGoodsChecked;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Banij checking what it collected from a vendor (D131, release 2): how many
 * units arrived, how many it approves, and their condition. Approving any
 * makes the order Approved and pays the vendor for the approved units at
 * once ({@see PaySupplierForApprovedGoods}); approving none makes it Rejected, and the line goes
 * back to staff for another source, its pending payable cancelled.
 *
 * Written once ({@see SupplierGoodsReceipt} is final). The vendor cannot do
 * this: it is staff-only, behind the order's fulfilment permission.
 */
class RecordSupplierGoodsReceipt
{
    public function __construct(
        protected CancelSupplierPayable $cancelPayable,
        protected PaySupplierForApprovedGoods $pay,
        protected StockLedger $ledger,
        protected AdvanceOrderFulfilmentStatus $advanceFulfilment,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function handle(
        SupplierFulfilmentCommitment $commitment,
        User $actor,
        int $received,
        int $approved,
        string $condition,
        ?string $note = null,
    ): SupplierGoodsReceipt {
        if (! in_array($condition, SupplierGoodsReceipt::CONDITIONS, true)) {
            throw new InvalidArgumentException('Choose the condition of the goods.');
        }

        if ($received < 0 || $approved < 0 || $approved > $received) {
            throw new InvalidArgumentException('The approved quantity cannot be more than what was received.');
        }

        return $this->database->transaction(function () use ($commitment, $actor, $received, $approved, $condition, $note) {
            /** @var SupplierFulfilmentCommitment $locked */
            $locked = SupplierFulfilmentCommitment::query()->lockForUpdate()->with(['offer', 'allocation', 'orderItem.order'])->findOrFail($commitment->id);

            if ($locked->status !== FulfilmentCommitmentStatus::UnderVerification) {
                throw new InvalidArgumentException('Only collected goods can be checked.');
            }

            if ($received > $locked->quantity) {
                throw new InvalidArgumentException("At most {$locked->quantity} units were ordered from the vendor.");
            }

            $note = trim((string) $note) === '' ? null : trim((string) $note);

            // A stock order's approved units arrive in the warehouse Banij
            // ordered them for (D131); an order line's go out to its customer.
            $movement = $locked->isStockOrder() && $approved > 0
                ? $this->intoWarehouse($locked, $approved, $actor)
                : null;

            $receipt = SupplierGoodsReceipt::create([
                'supplier_fulfilment_commitment_id' => $locked->id,
                'supplier_id' => $locked->offer->supplier_id,
                'received_quantity' => $received,
                'approved_quantity' => $approved,
                'rejected_quantity' => $received - $approved,
                'condition' => $received === 0 ? 'not_received' : $condition,
                'note' => $note,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'stock_movement_id' => $movement?->id,
            ]);

            $accepted = $approved > 0;

            $locked->transitionWithHistory(
                $accepted ? FulfilmentCommitmentStatus::Approved : FulfilmentCommitmentStatus::Rejected,
                new StatusChange(actorId: $actor->id, reason: $accepted
                    ? "Banij approved {$approved} of {$locked->quantity}."
                    : 'Banij approved none of the goods.'),
                ['source' => SupplierStatusChangeSource::Staff],
            );

            if ($accepted) {
                // The vendor is paid for the approved units, now (D131, release 3).
                $this->pay->handle($locked, $receipt);
            } else {
                $this->giveLineBack($locked, $actor, $note ?? 'The goods were not approved.');
            }

            $this->audit->handle(new AuditEntry(
                action: 'supplier_goods.checked',
                actorId: $actor->id,
                auditableType: SupplierGoodsReceipt::class,
                auditableId: $receipt->id,
                after: [
                    'commitment' => $locked->reference,
                    'ordered' => $locked->quantity,
                    'received' => $received,
                    'approved' => $approved,
                    'condition' => $receipt->condition,
                ],
                note: $note,
                accountId: $locked->offer->supplier_id,
                module: PermissionModule::SupplierStock->value,
            ));

            $supplier = $locked->offer->supplier;

            DB::afterCommit(fn () => $supplier->notify((new SupplierGoodsChecked($locked, $receipt))->locale($supplier->locale)));

            return $receipt;
        });
    }

    protected function intoWarehouse(SupplierFulfilmentCommitment $commitment, int $approved, User $actor): StockMovement
    {
        /** @var StockItem $stock */
        $stock = StockItem::query()->firstOrCreate([
            'warehouse_id' => $commitment->warehouse_id,
            'product_id' => $commitment->offer->product_id,
            'product_variant_id' => $commitment->offer->product_variant_id,
        ]);

        return $this->ledger->move(
            $stock,
            null,
            StockBucket::Available,
            $approved,
            StockMovementType::Adjustment,
            new MovementContext(
                reason: 'Bought from the vendor on stock order '.$commitment->reference.'.',
                actorId: $actor->id,
                sourceType: 'supplier_stock_order',
                sourceId: $commitment->id,
                idempotencyKey: 'supplier-stock-order-received:'.$commitment->public_id,
            ),
        );
    }

    /** Nothing approved: the line needs another source, and earns this vendor nothing. */
    protected function giveLineBack(SupplierFulfilmentCommitment $commitment, User $actor, string $reason): void
    {
        if ($commitment->isStockOrder()) {
            $payable = SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $commitment->id)->first();

            if ($payable !== null) {
                $this->cancelPayable->cancelOne($payable, $reason, $actor->id);
            }

            return;
        }

        $payable = $commitment->allocation !== null
            ? $commitment->allocation->payable
            : SupplierPayable::query()->where('order_item_id', $commitment->order_item_id)->whereNull('order_item_allocation_id')->latest('id')->first();

        if ($payable !== null) {
            $this->cancelPayable->cancelOne($payable, $reason, $actor->id);
        }

        if ($commitment->allocation !== null && $commitment->allocation->status === AllocationStatus::Active) {
            $commitment->allocation->forceFill([
                'status' => AllocationStatus::Released,
                'released_by' => $actor->id,
                'released_at' => now(),
                'release_reason' => $reason,
            ])->save();
        }

        $order = $commitment->orderItem?->order;

        if ($order === null) {
            return;
        }

        if ($order->canTransitionTo(OrderFulfillmentStatus::SourceAllocationPending, 'fulfillment_status')) {
            $this->advanceFulfilment->handle($order, OrderFulfillmentStatus::SourceAllocationPending, $actor, $reason, OrderStatusChangeSource::Staff);
        }
    }
}
