<?php

namespace App\Domain\Kyc\Batch;

use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycEvidenceReview;
use App\Domain\Kyc\Models\KycSubmission;

/**
 * Brings into the next Partner round, on the same batch version, everything the
 * reviewer did not send back, so a correction asks only for what failed (D30).
 *
 * A Partner correction is a new round, never an edit of the one that was
 * reviewed. Without this, the applicant would re-upload a NID front that was
 * never in question. Each kept slot is copied as a fresh row pointing at the
 * same stored file (nothing is re-encrypted or duplicated on disk), and the
 * option choices come with them.
 *
 * - **Accepted** evidence comes with its accepted verdict, locked.
 * - **Not judged** evidence comes too, when the reviewer asked for corrections:
 *   they named what to fix, so the rest is not the applicant's to redo
 *   (Project Owner, 2026-12-17). It comes without a verdict, because nobody
 *   judged it: the next review still has to.
 * - **Sent back** evidence stays behind, and so does the rest of its document:
 *   a document is one thing, so one side of a National ID sent back asks for
 *   both sides again (Project Owner, 2026-12-17).
 *
 * After a rejection only accepted evidence comes: the application was refused,
 * not corrected. The earlier round is not touched; it stays the record of what
 * was judged.
 */
final class CarryForwardKycEvidence
{
    public function __construct(
        private readonly KycDocumentStore $store,
    ) {}

    public function handle(KycSubmission $from, KycSubmission $to): int
    {
        if ($from->kyc_batch_version_id === null || $from->kyc_batch_version_id !== $to->kyc_batch_version_id) {
            return 0;
        }

        // The options the applicant chose stay chosen, whatever comes with them:
        // the group is still the one they picked, and a sent-back document is
        // asked for again in the same place.
        if ($from->selections !== null) {
            $to->forceFill(['selections' => $from->selections])->save();
        }

        $evidence = (new PartnerKycRound($from, $this->store))->evidence();
        $keepUnjudged = $from->status === KycStatus::ResubmissionRequired;

        // Every document with anything sent back: all of it is asked for again.
        $sentBack = array_unique(array_map(
            fn (KycEvidenceItem $item) => $item->requirement,
            array_filter($evidence, fn (KycEvidenceItem $item) => $item->isRejected()),
        ));

        $kept = array_filter(
            $evidence,
            fn (KycEvidenceItem $item) => ! in_array($item->requirement, $sentBack, true)
                && ($item->isAccepted() || ($keepUnjudged && $item->verdict === null)),
        );

        $carried = 0;

        foreach ($kept as $item) {
            $ref = $item->kind === KycEvidenceItem::FILE
                ? $this->copyDocument($from, $to, $item)
                : $this->copyField($from, $to, $item);

            if ($ref === null) {
                continue;
            }

            $carried++;

            if (! $item->isAccepted()) {
                continue;
            }

            $verdict = KycEvidenceReview::query()
                ->where('kyc_submission_id', $from->id)
                ->where('requirement_key', $item->requirement)
                ->where('slot_key', $item->slot)
                ->orderByDesc('id')
                ->first();

            // Written after the copy, so it is at least as new as the evidence it
            // judges and the round reads it as applying.
            KycEvidenceReview::create([
                'kyc_submission_id' => $to->id,
                'requirement_key' => $item->requirement,
                'slot_key' => $item->slot,
                'status' => KycEvidenceReview::ACCEPTED,
                'note' => null,
                'reviewed_by' => $verdict?->reviewed_by,
                'evidence_ref' => $ref,
            ]);
        }

        return $carried;
    }

    /**
     * @return string|null the copy's identity, which its carried verdict names
     */
    private function copyDocument(KycSubmission $from, KycSubmission $to, KycEvidenceItem $item): ?string
    {
        $document = $from->documents()
            ->whereNull('superseded_at')
            ->where('public_id', $item->documentId)
            ->first();

        if ($document === null) {
            return null;
        }

        $copy = $document->replicate();
        $copy->forceFill(['kyc_submission_id' => $to->id, 'public_id' => null])->save();

        return $copy->public_id;
    }

    private function copyField(KycSubmission $from, KycSubmission $to, KycEvidenceItem $item): ?string
    {
        $field = $from->fields()
            ->whereNull('superseded_at')
            ->whereHas('documentType', fn ($query) => $query->where('key', $item->requirement))
            ->where(fn ($query) => $query->where('slot_key', $item->slot)->orWhereNull('slot_key'))
            ->first();

        if ($field === null) {
            return null;
        }

        $copy = $field->replicate();
        $copy->forceFill(['kyc_submission_id' => $to->id, 'slot_key' => $item->slot])->save();

        return KycEvidenceItem::refForField($copy->id);
    }
}
