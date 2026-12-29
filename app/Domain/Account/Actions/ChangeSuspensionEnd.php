<?php

namespace App\Domain\Account\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Models\Supplier;
use App\Notifications\Account\AccountSuspensionChanged;
use App\Notifications\Supplier\SupplierSuspensionChanged;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Gives a suspension in force another end (D149): later, sooner, or none, for a
 * partner and a vendor alike. The account stays suspended throughout, so its
 * status and status history are left alone; the audit log keeps the change.
 */
class ChangeSuspensionEnd
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  CarbonImmutable|null  $until  null for until it is lifted
     * @param  string  $reason  the internal record. Required.
     * @param  string|null  $userVisibleNote  what the account holder is told, if anything
     *
     * @throws InvalidArgumentException when no reason is given, or the account is not suspended
     */
    public function handle(
        BusinessAccount|Supplier $holder,
        ?int $decidedBy,
        ?CarbonImmutable $until,
        string $reason,
        ?string $userVisibleNote = null,
    ): void {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(__('account.closure.errors.reason_required'));
        }

        $changed = $this->database->transaction(function () use ($holder, $decidedBy, $until, $reason, $userVisibleNote) {
            $locked = $holder->newQuery()->lockForUpdate()->findOrFail($holder->id);

            if (! $locked->isSuspended()) {
                throw new InvalidArgumentException(__('account.suspension.errors.not_suspended'));
            }

            $before = $locked->suspended_until;

            if ($before?->getTimestamp() === $until?->getTimestamp()) {
                return false;
            }

            $locked->forceFill(['suspended_until' => $until])->save();

            $isVendor = $locked instanceof Supplier;

            $this->audit->handle(new AuditEntry(
                action: $isVendor ? 'supplier.suspension_changed' : 'account.suspension_changed',
                actorId: $decidedBy,
                actorType: $decidedBy === null ? 'system' : 'user',
                auditableType: $locked::class,
                auditableId: $locked->id,
                before: ['suspended_until' => $before?->toIso8601String()],
                after: ['suspended_until' => $until?->toIso8601String()],
                reason: $reason,
                note: $userVisibleNote,
                accountId: $isVendor ? null : $locked->id,
                module: ($isVendor ? PermissionModule::Supplier : PermissionModule::Account)->value,
                isSensitive: true,
            ));

            $holder->setRawAttributes($locked->getAttributes(), sync: true);

            return true;
        });

        if (! $changed) {
            return;
        }

        if ($holder instanceof Supplier) {
            $holder->notify((new SupplierSuspensionChanged($userVisibleNote, $until))->locale($holder->locale));
        } else {
            $holder->owner?->notify(new AccountSuspensionChanged($userVisibleNote, $until));
        }
    }
}
