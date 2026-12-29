<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Account\Actions\ReopenAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierStatusChange;
use App\Notifications\Supplier\SupplierReopened;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Opens a closed Vendor account again (D148), at the status it was closed from,
 * exactly as {@see ReopenAccount} does for a partner.
 */
class ReopenSupplier
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function handle(Supplier $supplier, int $decidedBy, string $reason, ?string $userVisibleNote = null): Supplier
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(__('account.closure.errors.reason_required'));
        }

        $locked = $this->database->transaction(function () use ($supplier, $decidedBy, $reason, $userVisibleNote) {
            /** @var Supplier $locked */
            $locked = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            if ($locked->status !== SupplierStatus::Closed) {
                throw new InvalidArgumentException(__('account.closure.errors.not_closed'));
            }

            $to = $this->statusBeforeClosing($locked);

            $locked->reopenTo($to)->forceFill(['closed_at' => null])->save();

            $locked->recordStatusChange(
                SupplierStatus::Closed,
                $to,
                new StatusChange(actorId: $decidedBy, reason: $reason, publicNote: $userVisibleNote),
                ['source' => SupplierStatusChangeSource::Staff],
            );

            $this->audit->handle(new AuditEntry(
                action: 'supplier.reopened',
                actorId: $decidedBy,
                auditableType: Supplier::class,
                auditableId: $locked->id,
                before: ['status' => SupplierStatus::Closed->value],
                after: ['status' => $to->value],
                reason: $reason,
                note: $userVisibleNote,
                module: PermissionModule::Supplier->value,
                isSensitive: true,
            ));

            return $locked;
        });

        $locked->notify((new SupplierReopened($userVisibleNote))->locale($locked->locale));

        return $locked;
    }

    /** As for a partner: with no history to say, one that had traded waits for staff. */
    protected function statusBeforeClosing(Supplier $supplier): SupplierStatus
    {
        $before = SupplierStatusChange::query()
            ->where('supplier_id', $supplier->id)
            ->where('new_status', SupplierStatus::Closed->value)
            ->latest('id')
            ->first()
            ?->previous_status;

        return $before ?? ($supplier->approved_at === null ? SupplierStatus::Draft : SupplierStatus::Suspended);
    }
}
