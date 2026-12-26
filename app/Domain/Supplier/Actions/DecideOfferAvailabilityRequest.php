<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Models\User;
use App\Notifications\Supplier\SupplierOfferAvailabilityDecided;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Staff answering a vendor's request to make a product available again (D131,
 * owner 2026-12-26). Approved: the offer takes orders and stock again.
 * Refused, with a reason: it stays unavailable. Either way the request is
 * closed and the vendor is told.
 */
class DecideOfferAvailabilityRequest
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function handle(SupplierOffer $offer, User $actor, bool $approve, ?string $reason = null): SupplierOffer
    {
        $reason = trim((string) $reason) === '' ? null : trim((string) $reason);

        if (! $approve && $reason === null) {
            throw new InvalidArgumentException(__('supplier.admin.offers.availability.reason_required'));
        }

        return $this->database->transaction(function () use ($offer, $actor, $approve, $reason) {
            /** @var SupplierOffer $locked */
            $locked = SupplierOffer::query()->lockForUpdate()->with('supplier')->findOrFail($offer->id);

            if ($locked->availability_requested_at === null) {
                throw new InvalidArgumentException(__('supplier.admin.offers.availability.no_request'));
            }

            $locked->forceFill([
                'availability_requested_at' => null,
                'availability_request_note' => null,
                ...($approve ? ['is_available' => true, 'availability_changed_at' => now()] : []),
            ])->save();

            $this->audit->handle(new AuditEntry(
                action: $approve ? 'supplier_offer.availability_approved' : 'supplier_offer.availability_refused',
                actorId: $actor->id,
                auditableType: SupplierOffer::class,
                auditableId: $locked->id,
                after: ['is_available' => $locked->is_available],
                reason: $reason,
                accountId: $locked->supplier_id,
                module: PermissionModule::SupplierPricing->value,
            ));

            $supplier = $locked->supplier;

            DB::afterCommit(fn () => $supplier->notify((new SupplierOfferAvailabilityDecided($locked, $approve, $reason))->locale($supplier->locale)));

            return $locked->refresh();
        });
    }
}
