<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Kyc\Batch\KycEvidenceItem;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Batch\RecordKycVerdict;
use App\Domain\Kyc\Models\KycBatchVersion;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycEvidenceReview;
use App\Domain\Supplier\Queries\SupplierDocumentStatuses;
use App\Notifications\Supplier\SupplierDocumentExpiring;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tells Suppliers, once each, that a verified document expires within
 * {@see SupplierDocumentStatuses::EXPIRING_DAYS} days, and again once it has
 * expired. Only the newest verdict on the Supplier's current round counts: a
 * document already replaced and re-verified is not chased.
 */
class NotifyExpiringSupplierDocuments
{
    public const EXPIRING = 'expiring';

    public const EXPIRED = 'expired';

    /**
     * @return int how many reminders went out
     */
    public function handle(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $sent = 0;

        SupplierKycEvidenceReview::query()
            ->with('submission.supplier')
            ->where('status', RecordKycVerdict::ACCEPTED)
            ->whereNotNull('expires_on')
            ->where('expires_on', '<=', $today->addDays(SupplierDocumentStatuses::EXPIRING_DAYS)->toDateString())
            ->orderBy('id')
            ->chunkById(200, function ($reviews) use ($today, &$sent) {
                foreach ($reviews as $review) {
                    $sent += $this->remind($review, $today) ? 1 : 0;
                }
            });

        return $sent;
    }

    protected function remind(SupplierKycEvidenceReview $review, CarbonImmutable $today): bool
    {
        $submission = $review->submission;
        $supplier = $submission?->supplier;

        if ($submission === null || ! $supplier instanceof Supplier || $supplier->status->isTerminal()) {
            return false;
        }

        // The Supplier's current round only, and the newest verdict on this slot.
        if ($supplier->kycSubmissions()->value('id') !== $submission->id) {
            return false;
        }

        $newer = SupplierKycEvidenceReview::query()
            ->where('supplier_kyc_submission_id', $submission->id)
            ->where('requirement_key', $review->requirement_key)
            ->where('slot_key', $review->slot_key)
            ->where('id', '>', $review->id)
            ->exists();

        if ($newer || $review->expires_on === null) {
            return false;
        }

        $kind = $review->expires_on->lessThan($today) ? self::EXPIRED : self::EXPIRING;

        // Each reminder goes out once, however often this runs.
        $first = DB::table('supplier_document_expiry_notices')->insertOrIgnore([
            'supplier_kyc_evidence_review_id' => $review->id,
            'kind' => $kind,
            'sent_at' => now(),
        ]);

        if ($first === 0) {
            return false;
        }

        $name = $submission->requirements()->where('key', $review->requirement_key)->value('name')
            ?? $this->batchName($submission->kyc_batch_version_id, $review->requirement_key)
            ?? KycEvidenceItem::keyFor($review->requirement_key, (string) $review->slot_key);

        $supplier->notify((new SupplierDocumentExpiring(
            (string) $name,
            $review->expires_on->toDateString(),
            $kind === self::EXPIRED,
        ))->locale($supplier->locale));

        return true;
    }

    protected function batchName(?int $versionId, string $requirement): ?string
    {
        $version = $versionId === null ? null : KycBatchVersion::query()->find($versionId);
        $item = $version === null ? null : KycRoundDefinition::fromVersion($version)->requirement($requirement);

        return $item === null ? null : KycRoundDefinition::localized($item, 'name');
    }
}
