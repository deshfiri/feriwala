<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Models\KycBatch;
use App\Models\User;
use Illuminate\Database\DatabaseManager;

/**
 * Partner KYC and vendor KYC are separate batches: a batch is for one or the
 * other, never both. A batch made earlier for "Partners and Vendors" is split
 * in two, so each side can be changed without touching the other:
 *
 *   - the batch itself becomes the partners' — its versions, and every round
 *     already pinned to them, stay exactly as they are;
 *   - an exact copy is made for vendors, published and switched on when the
 *     original was on, and made the vendors' default when the original was the
 *     default and vendors had none of their own.
 *
 * Nobody's KYC changes because of it: whoever got the shared batch before gets
 * the same requirements afterwards, from their own side's batch.
 */
class SplitSharedKycBatches
{
    public function __construct(
        protected CloneKycBatch $clone,
        protected PublishKycBatchVersion $publisher,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @return int how many batches were split
     */
    public function handle(?User $by = null): int
    {
        $shared = KycBatch::query()->where('audience', KycAudience::Both->value)->orderBy('id')->get();

        foreach ($shared as $batch) {
            $this->split($batch, $by);
        }

        return $shared->count();
    }

    protected function split(KycBatch $batch, ?User $by): void
    {
        $this->database->transaction(function () use ($batch, $by) {
            $wasDefault = $batch->is_default;
            $wasActive = $batch->is_active && ! $batch->isArchived();

            // The vendors' copy, made while the original still holds its structure.
            $copy = $this->clone->handle($batch, $by);
            $copy->forceFill([
                'audience' => KycAudience::Supplier->value,
                'name' => __('kyc.batch_builder.for_vendors', ['name' => $batch->name]),
                'name_bn' => $batch->name_bn === null ? null : __('kyc.batch_builder.for_vendors', ['name' => $batch->name_bn]),
            ])->save();
            $copy->types()->update(['audience' => KycAudience::Supplier->value]);

            // The original becomes the partners'. The default is one per
            // audience, so it keeps the place only if partners have no other.
            $partnersHaveDefault = $this->hasDefault(KycAudience::Account, $batch);
            $batch->forceFill([
                'audience' => KycAudience::Account->value,
                'is_default' => $wasDefault && ! $partnersHaveDefault,
            ])->save();
            $batch->types()->update(['audience' => KycAudience::Account->value]);

            if ($wasActive) {
                $this->publisher->handle($copy, $by);
                $copy->refresh()->forceFill([
                    'is_active' => true,
                    'is_default' => $wasDefault && ! $this->hasDefault(KycAudience::Supplier, $copy),
                ])->save();
            }

            $this->audit->handle(new AuditEntry(
                action: 'kyc.batch_split',
                actorId: $by?->id,
                actorType: $by === null ? 'system' : 'user',
                auditableType: KycBatch::class,
                auditableId: $batch->id,
                after: ['partners' => $batch->key, 'vendors' => $copy->key],
                reason: 'Partner and vendor KYC are kept in separate batches.',
                module: 'kyc',
            ));
        });
    }

    protected function hasDefault(KycAudience $audience, KycBatch $except): bool
    {
        return KycBatch::query()
            ->where('audience', $audience->value)
            ->where('is_default', true)
            ->whereNull('archived_at')
            ->whereKeyNot($except->id)
            ->exists();
    }
}
