<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Batch\KycApprovalReadiness;
use App\Domain\Kyc\Batch\KycRound;
use App\Domain\Kyc\Batch\KycSectionRefused;
use App\Domain\Kyc\Batch\KycSections;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Staff decide one section of a verification, Identity or Business, on its own
 * (Project Owner, 2026-12-23; D110).
 *
 * Approve: once everything the section owes is in and accepted. Only what is
 * required decides; an optional item never holds it up. When every required
 * section is approved, the caller approves the round as before, and the
 * account or Vendor moves on.
 *
 * Send back: once something in it is rejected. While the rest is still being
 * filled in, only this section opens again, with the reviewer's notes; once
 * everything has been sent, the caller sends the round back as before and
 * this section is the one that opens.
 */
final class DecideKycSection
{
    public function __construct(
        private readonly KycSections $sections,
        private readonly KycApprovalReadiness $readiness,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @return bool whether every required section is now approved
     *
     * @throws KycSectionRefused
     */
    public function approve(KycRound $round, Model $submission, string $section, User $by): bool
    {
        $this->waiting($round, $section);

        $problems = $this->readiness->problems($round, $section);

        if ($problems !== []) {
            throw KycSectionRefused::notReady(array_values($problems));
        }

        $this->sections->record($round, $section, [
            'decision' => KycSections::APPROVED_DECISION,
            'decided_at' => now()->toIso8601String(),
            'decided_by' => $by->id,
            'note' => null,
        ]);

        $this->log('kyc.section_approved', $submission, $section, $by);

        return $this->sections->allApproved($round);
    }

    /**
     * Open the section again with what to change, and return the lines that
     * say so ("Identity — National ID: the photo is blurred"), for the message
     * the applicant is sent.
     *
     * @return list<string>
     *
     * @throws KycSectionRefused
     */
    public function sendBack(KycRound $round, Model $submission, string $section, User $by, ?string $note = null): array
    {
        $this->waiting($round, $section);

        $corrections = array_values($this->readiness->corrections($round, $section));

        if ($corrections === []) {
            throw KycSectionRefused::nothingRejected();
        }

        $said = trim(implode("\n", array_filter([trim((string) $note), ...$corrections])));

        $this->sections->record($round, $section, [
            'submitted_at' => null,
            'decision' => KycSections::SENT_BACK_DECISION,
            'decided_at' => now()->toIso8601String(),
            'decided_by' => $by->id,
            'note' => $said,
        ]);

        $this->log('kyc.section_sent_back', $submission, $section, $by);

        return $corrections;
    }

    /** The section must have been sent and not yet approved. */
    private function waiting(KycRound $round, string $section): void
    {
        $state = $this->sections->section($round, $section) ?? throw KycSectionRefused::unknown();

        if ($state['status'] !== KycSections::SUBMITTED && ! ($round->awaitsReview() && $state['status'] === KycSections::OPEN)) {
            throw KycSectionRefused::notWaiting();
        }
    }

    private function log(string $action, Model $submission, string $section, User $by): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $by->id,
            auditableType: $submission::class,
            auditableId: $submission->getKey(),
            after: ['section' => $section],
            module: 'kyc',
        ));
    }
}
