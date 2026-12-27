<?php

namespace App\Domain\Restriction;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\Models\RestrictedCustomer;
use App\Domain\Supplier\Models\Supplier;
use App\Notifications\Restriction\FeatureRestrictionsChanged;
use Illuminate\Support\Facades\DB;

/**
 * What every change to a restriction leaves behind (D137): an audit entry,
 * which nobody may alter or delete, and one notice to the account for the
 * whole change, however many features it covered.
 */
class RestrictionEvents
{
    public const APPLIED = 'restriction.applied';

    public const CHANGED = 'restriction.changed';

    public const EXTENDED = 'restriction.extended';

    public const REMOVED = 'restriction.removed';

    public const EXPIRED = 'restriction.expired';

    public function __construct(
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>|null  $before
     */
    public function audit(
        string $action,
        FeatureRestriction $row,
        ?int $actorId,
        ?array $before,
        ?string $reason,
    ): void {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actorId,
            actorType: $actorId === null ? 'system' : 'user',
            auditableType: FeatureRestriction::class,
            auditableId: $row->id,
            before: $before,
            after: self::state($row),
            reason: $reason,
            accountId: $row->business_account_id,
            module: match ($row->subjectKind()) {
                'vendor' => 'supplier',
                'customer' => 'fraud_protection',
                default => 'account',
            },
        ));
    }

    /**
     * A restriction as the audit log keeps it, before and after a change.
     *
     * @return array<string, mixed>
     */
    public static function state(FeatureRestriction $row): array
    {
        return [
            'feature' => $row->feature->value,
            'subject' => $row->subjectKind(),
            'starts_at' => $row->starts_at->toIso8601String(),
            'ends_at' => $row->ends_at?->toIso8601String(),
            'state' => $row->ended_at === null ? 'in_force' : (string) $row->end_kind,
            'ended_at' => $row->ended_at?->toIso8601String(),
        ];
    }

    /**
     * Tell the account, once the change is saved: the owner of a partner
     * account, or the vendor. Never the reason staff gave. A customer has no
     * account to tell: the shop's checkout says what they may not do.
     *
     * @param  iterable<FeatureRestriction>  $rows
     */
    public function notify(BusinessAccount|Supplier|RestrictedCustomer $subject, string $event, iterable $rows): void
    {
        if ($subject instanceof RestrictedCustomer) {
            return;
        }

        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'id' => $row->public_id,
                'feature' => $row->feature->value,
                'ends_at' => $row->ends_at?->toIso8601String(),
            ];
        }

        if ($items === []) {
            return;
        }

        DB::afterCommit(function () use ($subject, $event, $items) {
            $recipient = $subject instanceof Supplier ? $subject : $subject->owner;

            if ($recipient === null) {
                return;
            }

            $notification = new FeatureRestrictionsChanged($event, $items, $subject instanceof Supplier);
            $notification->id = $notification->dedupeId($recipient);

            $recipient->notify($notification->locale($recipient->locale ?? (string) config('app.locale')));
        });
    }
}
