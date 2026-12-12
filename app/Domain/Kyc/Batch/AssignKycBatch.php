<?php

namespace App\Domain\Kyc\Batch;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Actions\CaptureRoundRequirements;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Exceptions\InvalidKycBatch;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchScope;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Models\User;
use InvalidArgumentException;

/**
 * Pins a KYC round to the batch version it will be asked against (D30).
 *
 * Which batch, in order: the one staff chose when opening the round; otherwise
 * the audience's default batch, if it applies to this applicant; otherwise none —
 * and a round with none keeps the flow it always had. Nothing changes for an
 * installation that has not made a batch the default.
 *
 * The newest *published* version is pinned, and from then on that version is the
 * round. A batch carried over from before versions existed is published the first
 * time a round needs it, from its unchanged structure.
 *
 * A round that has begun — any evidence or any choice made — cannot be moved to
 * another batch: that would orphan what the applicant already gave.
 */
class AssignKycBatch
{
    public function __construct(
        protected PublishKycBatchVersion $publisher,
        protected CaptureRoundRequirements $packages,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @return bool whether the round was pinned to a batch
     *
     * @throws InvalidArgumentException
     * @throws InvalidKycBatch when the batch could never be completed as it stands
     */
    public function forPartner(KycSubmission $round, ?KycBatch $explicit = null, ?User $by = null): bool
    {
        $account = $round->businessAccount;

        $batch = $explicit ?? $this->defaultFor(
            KycAudience::Account,
            $account === null ? null : $this->packages->packageIdForAccount($account),
            $account?->owner?->country,
        );

        if ($batch === null) {
            return false;
        }

        $this->guard($round->documents()->exists() || $round->fields()->exists() || $round->selections !== null, $batch, KycAudience::Account);

        $this->pin($round, $batch, $explicit !== null, $by, 'kyc.batch_assigned', $account?->id);

        return true;
    }

    /**
     * @throws InvalidArgumentException
     * @throws InvalidKycBatch when the batch could never be completed as it stands
     */
    public function forSupplier(SupplierKycSubmission $round, ?KycBatch $explicit = null, ?User $by = null): bool
    {
        $supplier = $round->supplier;
        $batch = $explicit
            ?? $this->scopedForSupplier($supplier->business_type, $supplier->country_code)
            ?? $this->defaultFor(KycAudience::Supplier);

        if ($batch === null) {
            return false;
        }

        $this->guard($round->documents()->exists() || $round->fields()->exists() || $round->selections !== null, $batch, KycAudience::Supplier);

        $this->pin($round, $batch, $explicit !== null, $by, 'supplier_kyc.batch_assigned', null);

        return true;
    }

    /**
     * A batch limited to this Supplier's business type and/or country, when one
     * is switched on: the most specific rule wins, then the default, then the
     * batch's own order. Null when no rule names this Supplier, so the default
     * batch applies as before.
     */
    public function scopedForSupplier(?string $businessType, ?string $country): ?KycBatch
    {
        return KycBatch::query()
            ->available()
            ->where('audience', KycAudience::Supplier->value)
            ->with('scopes')
            ->get()
            ->map(fn (KycBatch $batch) => [
                'batch' => $batch,
                'score' => $batch->scopes
                    ->filter(fn (KycBatchScope $scope) => $scope->matchesSupplier($businessType, $country))
                    ->max(fn (KycBatchScope $scope) => $scope->specificity()),
            ])
            ->filter(fn (array $entry) => $entry['score'] !== null)
            ->sortBy([
                fn ($a, $b) => $b['score'] <=> $a['score'],
                fn ($a, $b) => (int) $b['batch']->is_default <=> (int) $a['batch']->is_default,
                fn ($a, $b) => $a['batch']->sort_order <=> $b['batch']->sort_order,
            ])
            ->first()['batch'] ?? null;
    }

    /**
     * The default batch of this applicant's own side — partners' or vendors' —
     * when it applies to them. Partner KYC and vendor KYC are separate batches,
     * so one side's default is never given to the other.
     */
    public function defaultFor(KycAudience $audience, ?string $package = null, ?string $country = null): ?KycBatch
    {
        $batch = KycBatch::query()
            ->available()
            ->where('audience', $audience->value)
            ->where('is_default', true)
            ->with('scopes')
            ->first();

        // Country and package rules are a Partner notion; a Supplier has
        // neither, so for them a default simply applies.
        return $batch !== null && ($audience === KycAudience::Supplier || $batch->appliesTo($package, $country))
            ? $batch
            : null;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function guard(bool $begun, KycBatch $batch, KycAudience $audience): void
    {
        if ($batch->isArchived() || ! $batch->is_active) {
            throw new InvalidArgumentException(__('kyc.batch.refused.batch_unavailable'));
        }

        // A vendors' batch is never put in front of a Partner, or the other way round.
        if ($batch->audience !== $audience) {
            throw new InvalidArgumentException(__('kyc.batch.refused.wrong_audience'));
        }

        if ($begun) {
            throw new InvalidArgumentException(__('kyc.batch.refused.round_begun'));
        }
    }

    private function pin(KycSubmission|SupplierKycSubmission $round, KycBatch $batch, bool $explicit, ?User $by, string $action, ?int $accountId): void
    {
        $version = $this->publisher->latestOrPublish($batch);

        // Only an empty round reaches here, so the older flow's snapshot of what
        // was asked (written when the form was first opened) describes nothing the
        // applicant did. The batch version is the round from now on.
        $round->requirements()->delete();

        $round->forceFill([
            'kyc_batch_id' => $batch->id,
            'kyc_batch_version_id' => $version->id,
        ])->save();

        // Which batch and version, and why — never anything the applicant gave.
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $by?->id,
            actorType: $by === null ? 'system' : 'user',
            auditableType: $round::class,
            auditableId: $round->id,
            after: [
                'batch' => $batch->key,
                'version' => $version->version,
                'source' => $explicit ? 'chosen' : 'default',
            ],
            accountId: $accountId,
            module: 'kyc',
        ));
    }
}
