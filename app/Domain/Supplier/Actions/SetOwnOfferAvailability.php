<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierOffer;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * A vendor marking one of its offers available or unavailable for supply
 * (D131).
 *
 * Separate from staff suspension ({@see SuspendSupplierOffer}): the vendor
 * says it cannot supply for now, the offer and its price stay as they are, and
 * no new order line is allocated to it until the vendor marks it available
 * again. Allocations already made are not touched.
 */
class SetOwnOfferAvailability
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function handle(Supplier $supplier, SupplierOffer $offer, bool $available, ?string $note = null): SupplierOffer
    {
        if ($offer->supplier_id !== $supplier->id) {
            throw new InvalidArgumentException('This product is not yours.');
        }

        return $this->database->transaction(function () use ($supplier, $offer, $available, $note) {
            /** @var SupplierOffer $locked */
            $locked = SupplierOffer::query()->lockForUpdate()->findOrFail($offer->id);

            if ($locked->is_available === $available) {
                return $locked;
            }

            $locked->forceFill(['is_available' => $available, 'availability_changed_at' => now()])->save();

            $this->audit->handle(new AuditEntry(
                action: $available ? 'supplier_offer.made_available' : 'supplier_offer.made_unavailable',
                actorType: 'supplier',
                actorLabel: $supplier->business_name,
                auditableType: SupplierOffer::class,
                auditableId: $locked->id,
                before: ['is_available' => ! $available],
                after: ['is_available' => $available],
                note: trim((string) $note) === '' ? null : trim((string) $note),
                module: PermissionModule::SupplierPricing->value,
            ));

            return $locked->refresh();
        });
    }
}
