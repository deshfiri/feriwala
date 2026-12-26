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
 * no new order line is allocated to it, and it takes no new stock, until it is
 * available again. Switching it off is the vendor's own call, at once;
 * switching it back on is Banij's: the vendor asks, and staff approve or refuse
 * the request ({@see DecideOfferAvailabilityRequest}). Allocations already made
 * are not touched.
 */
class SetOwnOfferAvailability
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  bool  $available  false switches it off at once; true asks Banij to switch it back on
     */
    public function handle(Supplier $supplier, SupplierOffer $offer, bool $available, ?string $note = null): SupplierOffer
    {
        if ($offer->supplier_id !== $supplier->id) {
            throw new InvalidArgumentException('This product is not yours.');
        }

        $note = trim((string) $note) === '' ? null : trim((string) $note);

        return $this->database->transaction(function () use ($supplier, $offer, $available, $note) {
            /** @var SupplierOffer $locked */
            $locked = SupplierOffer::query()->lockForUpdate()->findOrFail($offer->id);

            // Switching it back on is Banij's call: the vendor asks (owner, 2026-12-26).
            if ($available) {
                if ($locked->is_available || $locked->availability_requested_at !== null) {
                    return $locked;
                }

                $locked->forceFill(['availability_requested_at' => now(), 'availability_request_note' => $note])->save();

                $this->record($supplier, $locked, 'supplier_offer.availability_requested', $note);

                return $locked->refresh();
            }

            if (! $locked->is_available) {
                return $locked;
            }

            $locked->forceFill([
                'is_available' => false,
                'availability_changed_at' => now(),
                'availability_requested_at' => null,
                'availability_request_note' => null,
            ])->save();

            $this->record($supplier, $locked, 'supplier_offer.made_unavailable', $note);

            return $locked->refresh();
        });
    }

    protected function record(Supplier $supplier, SupplierOffer $offer, string $action, ?string $note): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorType: 'supplier',
            actorLabel: $supplier->business_name,
            auditableType: SupplierOffer::class,
            auditableId: $offer->id,
            after: ['is_available' => $offer->is_available, 'requested' => $offer->availability_requested_at !== null],
            note: $note,
            module: PermissionModule::SupplierPricing->value,
        ));
    }
}
