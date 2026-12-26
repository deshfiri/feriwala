<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Enums\StockUpdateStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierOfferStock;
use App\Domain\Supplier\Models\SupplierStockMovement;
use App\Domain\Supplier\Models\SupplierStockUpdate;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * A vendor giving its own stock count for one offer, taking effect at once
 * (D131).
 *
 * The vendor gives what it physically holds. Units already held for Banij's
 * orders (reserved, and committed to an order) stay where they are; what is
 * left is what it can still supply, so a count can never undo a reservation:
 * one below the held units is refused. The count is an immutable
 * {@see SupplierStockMovement} (`supplier_update`), and a request of the old
 * kind still waiting for staff is closed as superseded, so a later approval
 * cannot overwrite it. Vendor stock never touches Banij's warehouse.
 */
class SetOwnSupplierStock
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function handle(Supplier $supplier, SupplierOffer $offer, int $physical, ?string $note = null): SupplierOfferStock
    {
        if ($offer->supplier_id !== $supplier->id) {
            throw new InvalidArgumentException('This product is not yours.');
        }

        if ($physical < 0) {
            throw new InvalidArgumentException('Stock cannot be negative.');
        }

        // An unavailable product takes no new stock until Banij makes it available again (owner, 2026-12-26).
        if (! $offer->is_available) {
            throw new InvalidArgumentException(__('supplier.offers.unavailable_no_stock'));
        }

        $note = trim((string) $note) === '' ? null : trim((string) $note);

        return $this->database->transaction(function () use ($supplier, $offer, $physical, $note) {
            /** @var SupplierOfferStock $stock */
            $stock = SupplierOfferStock::query()->lockForUpdate()->firstOrCreate(
                ['supplier_offer_id' => $offer->id],
                ['quantity' => 0],
            );

            $held = $stock->reserved_quantity + $stock->processing_quantity;

            if ($physical < $held) {
                throw new InvalidArgumentException("{$held} units are already held for Banij's orders, so your stock cannot be less than that.");
            }

            $before = $stock->quantity;
            $available = $physical - $held;

            $stock->forceFill(['quantity' => $available])->save();

            SupplierStockMovement::create([
                'supplier_offer_id' => $offer->id,
                'quantity_before' => $before,
                'quantity_after' => $available,
                'source' => 'supplier_update',
                'actor_type' => 'supplier',
                'actor_id' => $supplier->id,
                'reason' => $note,
                'created_at' => now(),
            ]);

            SupplierStockUpdate::query()
                ->where('supplier_offer_id', $offer->id)
                ->where('status', StockUpdateStatus::Pending->value)
                ->update([
                    'status' => StockUpdateStatus::Superseded->value,
                    'decided_at' => now(),
                    'decision_note' => 'Replaced by the vendor\'s own stock count.',
                    'updated_at' => now(),
                ]);

            $this->audit->handle(new AuditEntry(
                action: 'supplier_stock.set_by_vendor',
                actorType: 'supplier',
                actorLabel: $supplier->business_name,
                auditableType: SupplierOfferStock::class,
                auditableId: $stock->id,
                before: ['available' => $before],
                after: ['physical' => $physical, 'held' => $held, 'available' => $available],
                note: $note,
                module: PermissionModule::SupplierStock->value,
            ));

            return $stock->refresh();
        });
    }
}
