<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\Supplier;
use App\Notifications\Supplier\SupplierDeactivated;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Closes a Supplier's account for good ("Deactivated"): it can no longer sign
 * in, on the web or in the app, and its app sessions end. Unlike a suspension
 * this is not undone; the history and everything the Supplier did stay.
 */
class DeactivateSupplier
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function handle(Supplier $supplier, int $decidedBy, string $reason, ?string $userVisibleNote = null): Supplier
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(__('contact_verification.errors.reason_required'));
        }

        $locked = $this->database->transaction(function () use ($supplier, $decidedBy, $reason, $userVisibleNote) {
            /** @var Supplier $locked */
            $locked = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            if ($locked->status === SupplierStatus::Closed) {
                throw new InvalidArgumentException(__('supplier.onboarding.errors.already_deactivated'));
            }

            $before = $locked->status;

            $locked->transitionWithHistory(
                SupplierStatus::Closed,
                new StatusChange(actorId: $decidedBy, reason: $reason, publicNote: $userVisibleNote),
                ['source' => SupplierStatusChangeSource::Staff],
            );

            $locked->forceFill(['closed_at' => now()])->save();
            $locked->tokens()->delete();

            $this->audit->handle(new AuditEntry(
                action: 'supplier.deactivated',
                actorId: $decidedBy,
                auditableType: Supplier::class,
                auditableId: $locked->id,
                before: ['status' => $before->value],
                after: ['status' => SupplierStatus::Closed->value],
                reason: $reason,
                note: $userVisibleNote,
                module: PermissionModule::Supplier->value,
                isSensitive: true,
            ));

            return $locked;
        });

        $locked->notify((new SupplierDeactivated($userVisibleNote))->locale($locked->locale));

        return $locked;
    }
}
