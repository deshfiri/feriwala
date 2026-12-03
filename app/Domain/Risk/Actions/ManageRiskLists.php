<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Risk\Enums\RiskListEffect;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Models\RiskListEntry;
use App\Domain\Risk\RiskFingerprint;
use App\Models\User;
use App\Support\Localization\MobileNumber;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Put a customer, an internet address or a device on the blacklist or the
 * whitelist, and take it off again (D47). Banij's list counts in every shop;
 * a Partner's holds numbers only and counts in theirs.
 */
class ManageRiskLists
{
    public function __construct(
        protected RiskFingerprint $fingerprint,
        protected MobileNumber $mobiles,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @throws InvalidArgumentException when the value is not a number or an address
     */
    public function add(
        RiskListKind $kind,
        RiskListEffect $effect,
        string $value,
        User $actor,
        ?BusinessAccount $account = null,
        ?string $reason = null,
        ?CarbonImmutable $expiresAt = null,
    ): RiskListEntry {
        if ($kind === RiskListKind::Mobile) {
            $value = $this->mobiles->normalise($value) ?? throw new InvalidArgumentException(__('fraud.lists.bad_mobile'));
        }

        if ($kind === RiskListKind::Device || ($account !== null && $kind !== RiskListKind::Mobile)) {
            throw new InvalidArgumentException(__('fraud.lists.bad_kind'));
        }

        $hash = $this->fingerprint->of($kind, $value) ?? throw new InvalidArgumentException(__('fraud.lists.bad_ip'));
        $label = $kind === RiskListKind::Ip ? (string) RiskFingerprint::maskIp($value) : $value;

        return $this->put($kind, $effect, $hash, $label, $actor, $account, $reason, $expiresAt);
    }

    /**
     * The address or device an order came from, known only by its hash.
     */
    public function addHash(RiskListKind $kind, RiskListEffect $effect, string $hash, string $label, User $actor, ?string $reason = null): RiskListEntry
    {
        return $this->put($kind, $effect, $hash, $label, $actor, null, $reason, null);
    }

    public function remove(RiskListEntry $entry, User $actor): void
    {
        $entry->delete();
        $this->record('fraud_protection.list_removed', $entry, $actor);
    }

    protected function put(RiskListKind $kind, RiskListEffect $effect, string $hash, string $label, User $actor, ?BusinessAccount $account, ?string $reason, ?CarbonImmutable $expiresAt): RiskListEntry
    {
        /** @var RiskListEntry $entry */
        $entry = RiskListEntry::query()->updateOrCreate(
            ['business_account_id' => $account?->id, 'kind' => $kind, 'value_hash' => $hash],
            [
                'effect' => $effect,
                'label' => $label,
                'reason' => $reason === null || trim($reason) === '' ? null : mb_substr(trim($reason), 0, 255),
                'expires_at' => $expiresAt,
                'created_by' => $actor->id,
            ],
        );
        $this->record('fraud_protection.list_added', $entry, $actor);

        return $entry;
    }

    /** The trail says which entry, never whose number. */
    protected function record(string $action, RiskListEntry $entry, User $actor): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: RiskListEntry::class,
            auditableId: $entry->id,
            after: [
                'kind' => $entry->kind->value,
                'effect' => $entry->effect->value,
                'ends_with' => $entry->kind === RiskListKind::Mobile ? mb_substr($entry->label, -3) : null,
                'expires_at' => $entry->expires_at?->toIso8601String(),
            ],
            reason: $entry->reason,
            accountId: $entry->business_account_id,
            module: 'fraud_protection',
            isSensitive: true,
        ));
    }
}
