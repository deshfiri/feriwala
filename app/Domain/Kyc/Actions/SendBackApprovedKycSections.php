<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Batch\KycApprovalReadiness;
use App\Domain\Kyc\Batch\KycSections;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Data\KycDecision;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycEvidenceReview;
use App\Domain\Kyc\Models\KycReview;
use App\Domain\Kyc\Models\KycSubmission;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Send back sections of a partner's approved verification from the activation
 * gate (D117): the reviewer saw something wrong after the documents were
 * approved. Each chosen section (Identity, Business verification) is reopened
 * on its own, with the reviewer's note, exactly as a section sent back during
 * the KYC review (D110): its documents are marked rejected, the section is
 * recorded as sent back, and the round moves to resubmission through
 * {@see ReviewKyc}, which also moves the account and tells the partner. When
 * the partner opens their verification, the next round carries every other
 * section as approved and opens only these.
 */
final class SendBackApprovedKycSections
{
    public function __construct(
        private readonly KycDocumentStore $store,
        private readonly KycSections $sections,
        private readonly KycApprovalReadiness $readiness,
        private readonly ReviewKyc $review,
        private readonly DatabaseManager $database,
    ) {}

    /**
     * The sections of the account's approved verification that can be sent
     * back, in order. Empty when the latest round is not approved, or predates
     * sections.
     *
     * @return list<array{key: string, name: string}>
     */
    public function available(BusinessAccount $account): array
    {
        $submission = $this->approvedRound($account);

        if ($submission === null) {
            return [];
        }

        $definition = (new PartnerKycRound($submission, $this->store))->definition();

        return $definition === null ? [] : array_values(array_map(
            fn (array $group) => ['key' => (string) $group['key'], 'name' => $definition->applicantGroupName($group)],
            $definition->groups(),
        ));
    }

    /**
     * @param  array<string, string|null>  $chosen  section key => what is wrong with it
     * @param  string  $feedback  the reviewer's message to the partner
     * @param  string  $reason  kept internally, on the record of the decision
     *
     * @throws InvalidArgumentException
     */
    public function handle(BusinessAccount $account, array $chosen, User $by, string $feedback, string $reason, ?string $internalNote = null): KycReview
    {
        if ($chosen === []) {
            throw new InvalidArgumentException('Name at least one part of the verification to send back.');
        }

        return $this->database->transaction(function () use ($account, $chosen, $by, $feedback, $reason, $internalNote): KycReview {
            $submission = $this->approvedRound($account, lock: true)
                ?? throw new InvalidArgumentException((string) __('activation.send_back.errors.kyc_not_approved'));

            $round = new PartnerKycRound($submission, $this->store);
            $definition = $round->definition()
                ?? throw new InvalidArgumentException((string) __('activation.send_back.errors.kyc_no_sections'));

            foreach ($chosen as $key => $note) {
                if ($definition->group((string) $key) === null) {
                    throw new InvalidArgumentException((string) __('activation.send_back.errors.kyc_section_unknown'));
                }

                $note = $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 500);

                // Every item of the section, the selfie with Identity: rejected,
                // so the next round drops these and carries the rest forward.
                foreach ($round->evidence() as $item) {
                    if ($this->sections->groupOf($round, $item->requirement) !== $key) {
                        continue;
                    }

                    KycEvidenceReview::create([
                        'kyc_submission_id' => $submission->id,
                        'requirement_key' => $item->requirement,
                        'slot_key' => $item->slot,
                        'status' => KycEvidenceReview::REJECTED,
                        'note' => $note,
                        'reviewed_by' => $by->id,
                        'evidence_ref' => $item->ref,
                    ]);
                }

                $this->sections->record($round, (string) $key, [
                    'submitted_at' => null,
                    'decision' => KycSections::SENT_BACK_DECISION,
                    'decided_at' => now()->toIso8601String(),
                    'decided_by' => $by->id,
                    'note' => $note,
                ]);
            }

            // The message, then each document to replace, as the KYC review writes it.
            $message = trim(implode("\n", array_filter([trim($feedback), ...$this->readiness->corrections($round)])));

            return $this->review->handle(
                $submission->refresh(),
                KycDecision::requestResubmission($by->id, $message, $reason, $internalNote),
            );
        });
    }

    private function approvedRound(BusinessAccount $account, bool $lock = false): ?KycSubmission
    {
        /** @var KycSubmission|null $latest */
        $latest = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->orderByDesc('round')
            ->first();

        // A round from before batches has no sections to reopen.
        return $latest !== null && $latest->status === KycStatus::Approved && $latest->kyc_batch_version_id !== null ? $latest : null;
    }
}
