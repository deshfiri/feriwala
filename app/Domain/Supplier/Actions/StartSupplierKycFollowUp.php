<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Kyc\Actions\StartKycResubmission;
use App\Domain\Kyc\Batch\KycEvidenceItem;
use App\Domain\Kyc\Batch\KycSections;
use App\Domain\Kyc\Batch\RecordKycVerdict;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\KycDeadlines;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Models\SupplierKycEvidenceReview;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\SupplierKycDocumentStore;

/**
 * After staff reject a verification an active Vendor was asked for again,
 * the Vendor opens their KYC page and is given the same request to answer
 * again, as a Partner is ({@see StartKycResubmission};
 * D114): the same sections, the same deadline while it lasts, and staff's
 * note. What staff accepted comes with it; only what they turned down is asked
 * again. The restrictions staff chose do not: they were for the first answer,
 * and the deadline rules apply from here, as for a Partner.
 */
class StartSupplierKycFollowUp
{
    public function __construct(
        protected KycDeadlines $deadlines,
        protected SupplierKycDocumentStore $store,
    ) {}

    public function handle(SupplierKycSubmission $rejected): SupplierKycSubmission
    {
        $deadline = $rejected->deadline_at !== null && $rejected->deadline_at->isFuture()
            ? $rejected->deadline_at
            : $this->deadlines->deadlineFrom();

        $round = SupplierKycSubmission::query()->create([
            'supplier_id' => $rejected->supplier_id,
            'round' => $rejected->round + 1,
            'status' => SupplierKycStatus::Draft,
            'purpose' => KycRoundPurpose::Reverification,
            'kyc_batch_id' => $rejected->kyc_batch_id,
            'kyc_batch_version_id' => $rejected->kyc_batch_version_id,
            'selections' => $rejected->selections,
            'requested_items' => $rejected->requested_items,
            'request_reason' => $rejected->request_reason,
            'request_instructions' => $rejected->request_instructions,
            'requested_at' => $rejected->requested_at,
            'requested_by' => $rejected->requested_by,
            'deadline_at' => $deadline,
            // What staff told them, shown above the form as a Partner's is.
            'decision_note' => $rejected->decision_note,
        ]);

        // The rejected round is answered by this one: its deadline is this one's now.
        $rejected->forceFill([
            'deadline_warned_at' => $rejected->deadline_warned_at ?? now(),
            'deadline_enforced_at' => $rejected->deadline_enforced_at ?? now(),
        ])->save();

        if ($round->kyc_batch_version_id !== null) {
            $this->carryAccepted($rejected, $round);
            app(KycSections::class)->adoptAccepted(new SupplierKycRound($round->refresh(), $this->store));
        }

        return $round;
    }

    /**
     * Every document with nothing turned down, copied with its verdict.
     */
    private function carryAccepted(SupplierKycSubmission $from, SupplierKycSubmission $to): void
    {
        $evidence = (new SupplierKycRound($from, $this->store))->evidence();

        $turnedDown = array_unique(array_map(
            fn (KycEvidenceItem $item) => $item->requirement,
            array_filter($evidence, fn (KycEvidenceItem $item) => $item->isRejected()),
        ));

        foreach ($evidence as $item) {
            if (! $item->isAccepted() || in_array($item->requirement, $turnedDown, true)) {
                continue;
            }

            $ref = $item->kind === KycEvidenceItem::FILE
                ? $this->copyDocument($from, $to, (string) $item->documentId)
                : $this->copyField($from, $to, $item);

            if ($ref === null) {
                continue;
            }

            SupplierKycEvidenceReview::query()->create([
                'supplier_kyc_submission_id' => $to->id,
                'requirement_key' => $item->requirement,
                'slot_key' => $item->slot,
                'status' => RecordKycVerdict::ACCEPTED,
                'evidence_ref' => $ref,
                'reviewed_by' => SupplierKycEvidenceReview::query()
                    ->where('supplier_kyc_submission_id', $from->id)
                    ->where('requirement_key', $item->requirement)
                    ->where('slot_key', $item->slot)
                    ->orderByDesc('id')
                    ->value('reviewed_by'),
            ]);
        }
    }

    private function copyDocument(SupplierKycSubmission $from, SupplierKycSubmission $to, string $publicId): ?string
    {
        $document = $from->documents()->whereNull('superseded_at')->where('public_id', $publicId)->first();

        if ($document === null) {
            return null;
        }

        $copy = $document->replicate();
        $copy->forceFill(['supplier_kyc_submission_id' => $to->id, 'public_id' => null])->save();

        return $copy->public_id;
    }

    private function copyField(SupplierKycSubmission $from, SupplierKycSubmission $to, KycEvidenceItem $item): ?string
    {
        $field = $from->fields()
            ->whereNull('superseded_at')
            ->where('key', $item->requirement)
            ->where(fn ($query) => $query->where('slot_key', $item->slot)->orWhereNull('slot_key'))
            ->first();

        if ($field === null) {
            return null;
        }

        $copy = $field->replicate();
        $copy->forceFill(['supplier_kyc_submission_id' => $to->id, 'slot_key' => $item->slot])->save();

        return KycEvidenceItem::refForField($copy->id);
    }
}
