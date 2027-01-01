<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Models\User;
use Illuminate\Database\DatabaseManager;

/**
 * The mobile and email an active business is reached on (D165), changed by
 * staff with a reason or by the partner. They are never what anyone signs in
 * with, so they are taken as typed and not proved (D153).
 *
 * Left out, or the same as the owner signs in with, the business has none of
 * its own: it uses the sign-in one, and follows it when that changes.
 */
class SaveBusinessContacts
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  string|null  $mobile  E.164, or null to use the sign-in one
     * @param  string|null  $email  or null to use the sign-in one
     * @param  string|null  $reason  staff's; null when the partner changes their own
     * @return bool whether anything changed
     */
    public function handle(User $actor, BusinessAccount $account, ?string $mobile, ?string $email, ?string $reason = null): bool
    {
        return $this->database->transaction(function () use ($actor, $account, $mobile, $email, $reason): bool {
            /** @var BusinessAccount $locked */
            $locked = BusinessAccount::query()->lockForUpdate()->findOrFail($account->id);
            $owner = $locked->owner;
            $email = $email === null ? null : mb_strtolower(trim($email));

            $wanted = [
                'business_mobile' => $mobile === $owner?->mobile ? null : $mobile,
                'business_email' => $email === mb_strtolower((string) $owner?->email) ? null : $email,
            ];
            $changed = array_filter($wanted, fn (?string $value, string $field): bool => $locked->getAttribute($field) !== $value, ARRAY_FILTER_USE_BOTH);

            if ($changed === []) {
                return false;
            }

            $before = array_intersect_key($locked->getAttributes(), $changed);

            // Proof was of the old one only.
            foreach ($changed as $field => $value) {
                $locked->forceFill([$field => $value, $field.'_verified_at' => null]);
            }

            $locked->save();

            $this->audit->handle(new AuditEntry(
                action: $reason === null ? 'account.business_contacts_updated' : 'account.business_contacts_updated_by_staff',
                actorId: $actor->id,
                auditableType: BusinessAccount::class,
                auditableId: $locked->id,
                before: $before,
                after: $changed,
                reason: $reason,
                accountId: $locked->id,
                module: 'account',
            ));

            return true;
        });
    }
}
