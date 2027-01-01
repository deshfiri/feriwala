<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Models\StaffEnteredDetail;
use App\Domain\Kyc\Queries\SubmittedKyc;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the identity and business numbers staff type in by hand (D134): ones
 * the KYC never asked for, or typed in after its round closed, and a trade
 * licence number that corrects the one their KYC holds (D164). One value per
 * field, replaced when typed again; each change recorded with the reason, the
 * value itself only ever masked in the record.
 */
class SaveStaffEnteredDetails
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected SubmittedKyc $submitted,
    ) {}

    /**
     * @param  array<string, string>  $values  field => value, as typed
     * @param  string|null  $document  the identity document a number or date of birth belongs to
     */
    public function handle(User $actor, BusinessAccount|Supplier $subject, array $values, ?string $document, string $reason): void
    {
        if ($values === []) {
            return;
        }

        $owner = $subject instanceof BusinessAccount
            ? ['business_account_id' => $subject->id]
            : ['supplier_id' => $subject->id];

        DB::transaction(function () use ($actor, $subject, $values, $document, $reason, $owner): void {
            $before = [];
            $after = [];

            foreach ($values as $field => $value) {
                $detail = StaffEnteredDetail::query()->where($owner)->where('field', $field)->lockForUpdate()->first();
                $identity = in_array($field, ['id_number', 'date_of_birth'], true);

                // What their KYC holds, which this corrects (D164).
                $corrects = $subject instanceof BusinessAccount && in_array($field, SubmittedKyc::CORRECTABLE, true)
                    ? $this->submitted->heldByPartner($subject, $field)
                    : null;

                if ($detail !== null && $detail->value === $value && $detail->corrects === $corrects && (! $identity || $detail->document === $document)) {
                    continue;
                }

                // Recorded against the number the card showed until now.
                $before[$field] = match (true) {
                    $corrects !== null && $detail?->corrects !== $corrects => StaffEnteredDetail::mask($corrects),
                    $detail === null => null,
                    $field === 'date_of_birth' => $detail->value,
                    default => $detail->masked(),
                };

                $detail ??= new StaffEnteredDetail([...$owner, 'field' => $field]);
                $detail->fill([
                    'value' => $value,
                    'corrects' => $corrects,
                    'document' => $identity ? $document : null,
                    'entered_by' => $actor->id,
                ])->save();

                $after[$field] = $field === 'date_of_birth' ? $value : $detail->masked();
            }

            if ($after === []) {
                return;
            }

            if (array_intersect(['id_number', 'date_of_birth'], array_keys($after)) !== []) {
                $after['id_document'] = $document;
            }

            $this->audit->handle(new AuditEntry(
                action: $subject instanceof BusinessAccount ? 'account.details_entered_by_staff' : 'supplier.details_entered_by_staff',
                actorId: $actor->id,
                auditableType: $subject::class,
                auditableId: $subject->id,
                before: $before,
                after: $after,
                reason: $reason,
                accountId: $subject instanceof BusinessAccount ? $subject->id : null,
                module: $subject instanceof BusinessAccount ? 'account' : 'supplier',
            ));
        });
    }
}
