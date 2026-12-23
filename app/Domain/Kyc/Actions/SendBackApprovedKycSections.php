<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Batch\CarryForwardKycEvidence;
use App\Domain\Kyc\Batch\KycApprovalReadiness;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Batch\KycSections;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Data\KycDecision;
use App\Domain\Kyc\Enums\KycCompletionRule;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycEvidenceReview;
use App\Domain\Kyc\Models\KycReview;
use App\Domain\Kyc\Models\KycSubmission;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Send back documents of a partner's approved verification from the activation
 * gate (D117), one at a time (D120): the reviewer saw something wrong after the
 * documents were approved. Each chosen document (the selfie with Identity) is
 * marked rejected with the reviewer's note, its section is recorded as sent
 * back, exactly as a section sent back during the KYC review (D110), and the
 * round moves to resubmission through {@see ReviewKyc}, which also moves the
 * account and tells the partner. When the partner opens their verification,
 * the next round carries every other document forward as approved
 * ({@see CarryForwardKycEvidence}) and asks only for these.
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
     * The sections of the account's approved verification, each with the
     * documents it owes, as the partner gave them, in order. Empty when the
     * latest round is not approved, or predates sections.
     *
     * @return list<array{key: string, name: string, documents: list<array{key: string, name: string}>}>
     */
    public function available(BusinessAccount $account): array
    {
        $submission = $this->approvedRound($account);

        if ($submission === null) {
            return [];
        }

        $round = new PartnerKycRound($submission, $this->store);
        $definition = $round->definition();

        if ($definition === null) {
            return [];
        }

        $given = $this->documentsBySection($round);
        $sections = [];

        foreach ($definition->groups() as $group) {
            $key = (string) $group['key'];
            $documents = [];

            foreach ($given[$key] ?? [] as $requirement) {
                $documents[] = ['key' => $requirement, 'name' => $this->documentName($definition, $requirement)];
            }

            if ($documents !== []) {
                $sections[] = ['key' => $key, 'name' => $definition->applicantGroupName($group), 'documents' => $documents];
            }
        }

        return $sections;
    }

    /**
     * @param  array<string, string|null>  $chosen  document (requirement key) => what is wrong with it
     * @param  string  $feedback  the reviewer's message to the partner
     * @param  string  $reason  kept internally, on the record of the decision
     *
     * @throws InvalidArgumentException
     */
    public function handle(BusinessAccount $account, array $chosen, User $by, string $feedback, string $reason, ?string $internalNote = null): KycReview
    {
        if ($chosen === []) {
            throw new InvalidArgumentException('Name at least one document of the verification to send back.');
        }

        return $this->database->transaction(function () use ($account, $chosen, $by, $feedback, $reason, $internalNote): KycReview {
            $submission = $this->approvedRound($account, lock: true)
                ?? throw new InvalidArgumentException((string) __('activation.send_back.errors.kyc_not_approved'));

            $round = new PartnerKycRound($submission, $this->store);
            $definition = $round->definition() ?? throw new InvalidArgumentException((string) __('activation.send_back.errors.kyc_no_sections'));

            $sectionOf = [];

            foreach ($this->documentsBySection($round) as $section => $requirements) {
                foreach ($requirements as $requirement) {
                    $sectionOf[$requirement] = $section;
                }
            }

            $notes = [];

            foreach ($chosen as $requirement => $note) {
                $requirement = (string) $requirement;
                $section = $sectionOf[$requirement] ?? throw new InvalidArgumentException((string) __(
                    $definition->requirement($requirement) === null && $requirement !== KycRoundDefinition::SELFIE_REQUIREMENT
                        ? 'activation.send_back.errors.kyc_section_unknown'
                        : 'activation.send_back.errors.kyc_document_not_owed',
                ));
                $note = $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 500);

                // Every side of the document: rejected, so the next round asks
                // for this one again and carries the rest forward.
                foreach ($round->evidence() as $item) {
                    if ($item->requirement !== $requirement) {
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

                $notes[$section] ??= [];

                if ($note !== null) {
                    $notes[$section][] = $note;
                }
            }

            foreach ($notes as $section => $sectionNotes) {
                $this->sections->record($round, (string) $section, [
                    'submitted_at' => null,
                    'decision' => KycSections::SENT_BACK_DECISION,
                    'decided_at' => now()->toIso8601String(),
                    'decided_by' => $by->id,
                    'note' => $sectionNotes === [] ? null : mb_substr(implode(' · ', $sectionNotes), 0, 500),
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

    /**
     * The documents each section owes, as the partner gave them: a required
     * document of a section that asks for all, the one the partner chose in a
     * section that asks for any (Identity), and the selfie with Identity when
     * it is required (Project Owner, 2026-12-18). Only these can be asked for
     * again: an optional one sent back would leave its section complete and
     * approved, and the partner would never be asked for it
     * ({@see KycSections::adoptAccepted()}).
     *
     * @return array<string, list<string>>
     */
    private function documentsBySection(PartnerKycRound $round): array
    {
        $definition = $round->definition();

        if ($definition === null) {
            return [];
        }

        $given = array_unique(array_map(fn ($item) => $item->requirement, $round->evidence()));
        $selections = $round->selections();
        $identity = $definition->identityGroupKey();
        $bySection = [];

        foreach ($definition->groups() as $group) {
            $key = (string) $group['key'];
            $rule = KycCompletionRule::from($group['rule']);
            $chosen = $selections[$key] ?? [];

            foreach ($group['requirements'] as $requirement) {
                $owed = $rule === KycCompletionRule::All ? (bool) $requirement['required'] : in_array($requirement['key'], $chosen, true);

                if ($owed && in_array($requirement['key'], $given, true)) {
                    $bySection[$key][] = (string) $requirement['key'];
                }
            }

            if ($key === $identity && $definition->selfieMode()->isAsked() && $definition->selfieSlot()['required']
                && in_array(KycRoundDefinition::SELFIE_REQUIREMENT, $given, true)) {
                $bySection[$key][] = KycRoundDefinition::SELFIE_REQUIREMENT;
            }
        }

        return $bySection;
    }

    private function documentName(KycRoundDefinition $definition, string $requirement): string
    {
        if ($requirement === KycRoundDefinition::SELFIE_REQUIREMENT) {
            return (string) __('kyc.batch.selfie_label');
        }

        $found = $definition->requirement($requirement);

        return $found === null ? $requirement : KycRoundDefinition::localized($found, 'name');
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
