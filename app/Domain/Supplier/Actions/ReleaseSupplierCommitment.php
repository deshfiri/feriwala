<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Order\Actions\AdvanceOrderFulfilmentStatus;
use App\Domain\Order\Actions\GiveBackOrderStock;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\SupplierStockLedger;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use LogicException;

/**
 * A vendor's commitment that will not be supplied, given back whole (D131):
 * the vendor declined it, staff cancelled or failed it, or nobody confirmed it
 * in time.
 *
 * In one transaction: the commitment is cancelled (or failed), any stock held
 * for it goes back to the vendor's available units, its pending payable is
 * cancelled, the allocation is released, and the order line returns to
 * "source allocation pending" so staff can give it to another vendor. Before
 * D131 a vendor's decline only cancelled the commitment and left the
 * allocation and its payable live.
 *
 * The vendor is told when staff cancel it (2026-12-29). The line of an order that has ended
 * needs no other source, and goes back to nobody.
 */
class ReleaseSupplierCommitment
{
    public function __construct(
        protected AdvanceSupplierFulfilmentCommitment $advance,
        protected CancelSupplierPayable $cancelPayable,
        protected AdvanceOrderFulfilmentStatus $advanceFulfilment,
        protected GiveBackOrderStock $stock,
        protected HandOverSupplierGoods $handover,
        protected SupplierStockLedger $ledger,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws InvalidArgumentException when no reason is given, or the commitment is already over
     */
    public function handle(
        SupplierFulfilmentCommitment $commitment,
        string $reason,
        ?User $actor,
        SupplierStatusChangeSource $source,
        bool $failed = false,
    ): SupplierFulfilmentCommitment {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required.');
        }

        return $this->database->transaction(function () use ($commitment, $reason, $actor, $source, $failed) {
            /** @var SupplierFulfilmentCommitment $locked */
            $locked = SupplierFulfilmentCommitment::query()->lockForUpdate()->findOrFail($commitment->id);

            if ($locked->status->isTerminal()) {
                throw new InvalidArgumentException('This order has already been closed.');
            }

            $failed
                ? $this->advance->fail($locked, $actor, $reason, $source)
                : $this->advance->cancel($locked, $actor, $reason, $source);

            // It did not end this itself, so it hears of it.
            if (! $failed && $source === SupplierStatusChangeSource::Staff) {
                WithdrawSupplierCommitment::tell($locked);
            }

            // A stock order Banij placed for its own warehouse: give the held
            // units back and cancel its payable; there is no order (D131).
            if ($locked->isStockOrder()) {
                $this->releaseStockOrder($locked, $reason, $actor, $source, $failed);

                return $locked->refresh();
            }

            // A staff allocation's, or a line checkout gave the vendor (D131).
            /** @var OrderItemAllocation|null $allocation */
            $allocation = $locked->order_item_allocation_id === null
                ? null
                : OrderItemAllocation::query()->lockForUpdate()->findOrFail($locked->order_item_allocation_id);
            $item = $locked->orderItem;

            if ($item === null) {
                throw new LogicException('A vendor order for an order line names its line.');
            }

            $order = $item->order;
            $needed = $locked->isNeeded();

            $reservation = $allocation !== null
                ? $allocation->reservation
                : OrderLineReservation::current($item);

            if ($reservation !== null && ($allocation !== null || $reservation->supplier_offer_stock_id !== null)) {
                $this->stock->giveBack($reservation, $order, $order->reference.': '.$reason);
            }

            $payable = $allocation !== null
                ? $allocation->payable
                : SupplierPayable::query()->where('order_item_id', $item->id)->whereNull('order_item_allocation_id')->latest('id')->first();

            if ($payable !== null) {
                $this->cancelPayable->cancelOne($payable, $reason, $actor?->id);
            }

            if ($allocation !== null && $allocation->status === AllocationStatus::Active) {
                $allocation->forceFill([
                    'status' => AllocationStatus::Released,
                    'released_by' => $actor?->id,
                    'released_at' => now(),
                    'release_reason' => $reason,
                ])->save();
            }

            if ($needed && $order->canTransitionTo(OrderFulfillmentStatus::SourceAllocationPending, 'fulfillment_status')) {
                $this->advanceFulfilment->handle(
                    $order,
                    OrderFulfillmentStatus::SourceAllocationPending,
                    $actor,
                    $reason,
                    $actor === null ? OrderStatusChangeSource::System : OrderStatusChangeSource::Staff,
                );
            }

            $this->audit->handle(new AuditEntry(
                action: $failed ? 'supplier_commitment.failed' : 'supplier_commitment.released',
                actorId: $actor?->id,
                actorType: match ($source) {
                    SupplierStatusChangeSource::Supplier => 'supplier',
                    SupplierStatusChangeSource::System, SupplierStatusChangeSource::Scheduler => 'system',
                    default => 'user',
                },
                actorLabel: $source === SupplierStatusChangeSource::Supplier ? $locked->offer->supplier->business_name : null,
                auditableType: SupplierFulfilmentCommitment::class,
                auditableId: $locked->id,
                after: ['allocation' => AllocationStatus::Released->value, 'order' => $order->reference],
                reason: $reason,
                module: PermissionModule::SupplierPricing->value,
            ));

            return $locked->refresh();
        });
    }

    protected function releaseStockOrder(SupplierFulfilmentCommitment $commitment, string $reason, ?User $actor, SupplierStatusChangeSource $source, bool $failed): void
    {
        $held = $this->handover->heldForStockOrder($commitment);

        if ($held !== null && ! $commitment->status->isHandedOver()) {
            $this->ledger->move(
                $held,
                StockBucket::Reserved,
                StockBucket::Available,
                $commitment->quantity,
                'stock_order_released',
                idempotencyKey: 'stock-order-released:'.$commitment->public_id,
                reason: $commitment->reference.': '.$reason,
            );
        }

        $payable = SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $commitment->id)->first();

        if ($payable !== null) {
            $this->cancelPayable->cancelOne($payable, $reason, $actor?->id);
        }

        $this->audit->handle(new AuditEntry(
            action: $failed ? 'supplier_commitment.failed' : 'supplier_commitment.released',
            actorId: $actor?->id,
            actorType: match ($source) {
                SupplierStatusChangeSource::Supplier => 'supplier',
                SupplierStatusChangeSource::System, SupplierStatusChangeSource::Scheduler => 'system',
                default => 'user',
            },
            actorLabel: $source === SupplierStatusChangeSource::Supplier ? $commitment->offer->supplier->business_name : null,
            auditableType: SupplierFulfilmentCommitment::class,
            auditableId: $commitment->id,
            after: ['stock_order' => $commitment->reference],
            reason: $reason,
            module: PermissionModule::SupplierStock->value,
        ));
    }
}
