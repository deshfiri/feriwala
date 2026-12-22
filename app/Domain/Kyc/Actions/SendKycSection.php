<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Batch\KycRound;
use App\Domain\Kyc\Batch\KycSectionRefused;
use App\Domain\Kyc\Batch\KycSections;
use App\Domain\Notification\Actions\NotifyStaffOfSubmission;
use App\Domain\Notification\Enums\StaffQueue;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * The applicant sends one section of their verification, Identity or
 * Business, for review (Project Owner, 2026-12-23; D110).
 *
 * The section must hold everything it asks for; it is then locked to them and
 * staff are told it is waiting. Once every required section has been sent,
 * the round itself is sent exactly as before ($sendRound), so the account,
 * onboarding and the review queue move as they always did.
 *
 * Sent with no section named (an app from before sections), every section
 * that is ready goes, then the round, as the one Submit used to.
 */
final class SendKycSection
{
    public function __construct(
        private readonly KycSections $sections,
        private readonly RecordAuditLog $audit,
        private readonly NotifyStaffOfSubmission $notify,
    ) {}

    /**
     * @param  Closure(): mixed  $sendRound  Sends the whole round, as Submit did; throws when it cannot
     * @return bool whether the whole round has now been sent
     *
     * @throws KycSectionRefused
     */
    public function handle(KycRound $round, ?string $group, StaffQueue $queue, Model $submission, Closure $sendRound, ?int $actorId = null): bool
    {
        if ($round->definition() === null) {
            $sendRound();

            return true;
        }

        if (! $round->isEditable()) {
            throw KycSectionRefused::locked();
        }

        if ($group === null || $group === '') {
            // Everything at once: the round goes, then each section it holds.
            $sendRound();

            foreach ($this->sections->of($round) as $key => $section) {
                if ($section['status'] === KycSections::OPEN && $section['satisfied']) {
                    $this->sections->record($round, $key, $this->sent());
                }
            }

            return true;
        }

        $section = $this->sections->section($round, $group) ?? throw KycSectionRefused::unknown();

        if ($section['status'] !== KycSections::OPEN) {
            throw KycSectionRefused::alreadySent();
        }

        if (! $section['satisfied']) {
            throw KycSectionRefused::incomplete($section['missing']);
        }

        $this->sections->record($round, $group, $this->sent());

        $this->audit->handle(new AuditEntry(
            action: 'kyc.section_sent',
            actorId: $actorId,
            auditableType: $submission::class,
            auditableId: $submission->getKey(),
            after: ['section' => $group],
            module: 'kyc',
        ));

        if ($this->sections->allSubmitted($round)) {
            $sendRound();

            return true;
        }

        // Waiting for staff while the rest is still being filled in. Each
        // section is its own bell entry.
        $this->notify->handle($queue, $submission->getAttribute('public_id').':'.$group, $queue->referenceFor($submission));

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function sent(): array
    {
        return ['submitted_at' => now()->toIso8601String(), 'decision' => null, 'decided_at' => null, 'decided_by' => null, 'note' => null];
    }
}
