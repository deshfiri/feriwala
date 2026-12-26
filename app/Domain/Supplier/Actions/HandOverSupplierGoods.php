<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOfferStock;
use App\Domain\Supplier\Models\SupplierStockMovement;
use App\Domain\Supplier\SupplierStockLedger;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Goods leaving a vendor for Banij (D131, release 2): the vendor confirming it
 * handed them over, or Banij's collection team recording that it collected
 * them (which also counts as handed over when the vendor did not press it).
 *
 * The first of the two moves the vendor's units: those held for the line go
 * from reserved (or committed) to supplied (`sold`), once, under an
 * idempotency key; made-to-order and pre-order lines held no units. From then
 * on the units are Banij's: cancelling the order no longer gives them back to
 * the vendor ({@see GiveBackOrderStock::giveBack()} checks this movement).
 */
class HandOverSupplierGoods
{
    public function __construct(
        protected StockReservations $reservations,
        protected SupplierStockLedger $ledger,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /** The vendor's own "handed over". */
    public function byVendor(SupplierFulfilmentCommitment $commitment): SupplierFulfilmentCommitment
    {
        return $this->database->transaction(function () use ($commitment) {
            $locked = $this->lock($commitment);

            if ($locked->status !== FulfilmentCommitmentStatus::Ready) {
                throw new InvalidArgumentException('Only an order ready for pickup can be handed over.');
            }

            $this->moveStock($locked);

            $locked->forceFill(['handed_over_at' => now()]);
            $locked->transitionWithHistory(
                FulfilmentCommitmentStatus::HandedOver,
                new StatusChange(reason: 'Handed over to Banij by the vendor.'),
                ['source' => SupplierStatusChangeSource::Supplier],
            );

            $this->record($locked, 'supplier_commitment.handed_over', null);

            return $locked->refresh();
        });
    }

    /** Banij's collection team: the goods are with Banij and wait to be checked. */
    public function collected(SupplierFulfilmentCommitment $commitment, User $actor, ?string $note = null): SupplierFulfilmentCommitment
    {
        return $this->database->transaction(function () use ($commitment, $actor, $note) {
            $locked = $this->lock($commitment);

            if (! in_array($locked->status, [FulfilmentCommitmentStatus::Ready, FulfilmentCommitmentStatus::HandedOver], true)) {
                throw new InvalidArgumentException('Only an order ready for pickup or handed over can be collected.');
            }

            if ($locked->status === FulfilmentCommitmentStatus::Ready) {
                $this->moveStock($locked);
                $locked->forceFill(['handed_over_at' => now()]);
            }

            $locked->forceFill(['collected_at' => now(), 'collected_by' => $actor->id]);
            $locked->transitionWithHistory(
                FulfilmentCommitmentStatus::UnderVerification,
                new StatusChange(actorId: $actor->id, reason: trim((string) $note) === '' ? 'Collected by Banij; being checked.' : trim((string) $note)),
                ['source' => SupplierStatusChangeSource::Staff],
            );

            $this->record($locked, 'supplier_commitment.collected', $actor);

            return $locked->refresh();
        });
    }

    protected function lock(SupplierFulfilmentCommitment $commitment): SupplierFulfilmentCommitment
    {
        /** @var SupplierFulfilmentCommitment $locked */
        $locked = SupplierFulfilmentCommitment::query()->lockForUpdate()->findOrFail($commitment->id);

        return $locked;
    }

    /** The units held for this line leave the vendor's stock as supplied, once. */
    protected function moveStock(SupplierFulfilmentCommitment $commitment): void
    {
        // A stock order's units were held straight from the vendor's available
        // stock when Banij placed it (D131).
        if ($commitment->isStockOrder()) {
            $held = $this->heldForStockOrder($commitment);

            if ($held !== null) {
                $this->ledger->move(
                    $held,
                    StockBucket::Reserved,
                    StockBucket::Sold,
                    $commitment->quantity,
                    'handed_over',
                    idempotencyKey: 'supplier-handover:'.$commitment->id,
                    reason: 'Handed over to Banij: '.$commitment->reference,
                );
            }

            return;
        }

        $reservation = $this->reservationOf($commitment);
        $stock = $reservation?->supplierStock;

        if ($reservation === null || $stock === null) {
            return;
        }

        if ($reservation->status === StockReservationStatus::Active) {
            $reservation = $this->reservations->commit($reservation);
        }

        if ($reservation->status !== StockReservationStatus::Committed) {
            return;
        }

        $this->ledger->move(
            $stock,
            StockBucket::Processing,
            StockBucket::Sold,
            $reservation->quantity,
            'handed_over',
            reservationId: $reservation->id,
            idempotencyKey: 'supplier-handover:'.$commitment->id,
            reason: 'Handed over to Banij: '.$commitment->reference,
        );
    }

    /**
     * The vendor stock a stock order's units are held in, if any were held.
     */
    public function heldForStockOrder(SupplierFulfilmentCommitment $commitment): ?SupplierOfferStock
    {
        $wasHeld = SupplierStockMovement::query()->where('idempotency_key', 'stock-order-held:'.$commitment->public_id)->exists();

        if (! $wasHeld) {
            return null;
        }

        return SupplierOfferStock::query()->where('supplier_offer_id', $commitment->supplier_offer_id)->first();
    }

    protected function reservationOf(SupplierFulfilmentCommitment $commitment): ?StockReservation
    {
        if ($commitment->allocation !== null) {
            return $commitment->allocation->reservation;
        }

        if ($commitment->orderItem === null) {
            return null;
        }

        $held = OrderLineReservation::current($commitment->orderItem);

        return $held?->supplier_offer_stock_id !== null ? $held : null;
    }

    protected function record(SupplierFulfilmentCommitment $commitment, string $action, ?User $actor): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor?->id,
            actorType: $actor === null ? 'supplier' : 'user',
            actorLabel: $actor === null ? $commitment->offer->supplier->business_name : null,
            auditableType: SupplierFulfilmentCommitment::class,
            auditableId: $commitment->id,
            after: ['status' => $commitment->status->value],
            module: PermissionModule::SupplierStock->value,
        ));
    }
}
