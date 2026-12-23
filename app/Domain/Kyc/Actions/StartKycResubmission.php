<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Batch\CarryForwardKycEvidence;
use App\Domain\Kyc\Batch\KycSections;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\KycDeadlines;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * Opens a fresh KYC round after corrections were requested (§7.3).
 *
 * A new round, never an edit of the reviewed one. The previous round is what the
 * reviewer actually saw and decided on; letting the applicant change it
 * afterwards would make the review record describe documents that no longer
 * exist, and would hide what changed between attempts.
 */
class StartKycResubmission
{
    public function __construct(
        protected KycDeadlines $deadlines,
        protected CaptureRoundRequirements $captureRequirements,
        protected DatabaseManager $database,
        protected CarryForwardKycEvidence $carryForward,
    ) {}

    public function handle(BusinessAccount $account): KycSubmission
    {
        return $this->database->transaction(function () use ($account) {
            $latest = KycSubmission::query()
                ->where('business_account_id', $account->id)
                ->orderByDesc('round')
                ->lockForUpdate()
                ->first();

            if ($latest === null) {
                throw new RuntimeException('This account has no KYC submission to resubmit.');
            }

            if ($latest->status->isEditable()) {
                // Already has an open draft — hand that back rather than
                // creating a second one they would have to choose between.
                return $latest;
            }

            if (! in_array($latest->status, [
                KycStatus::ResubmissionRequired,
                KycStatus::Rejected,
            ], true)) {
                throw new RuntimeException(
                    "A round in [{$latest->status->value}] cannot be resubmitted."
                );
            }

            $submission = KycSubmission::create([
                'business_account_id' => $account->id,
                'status' => KycStatus::Draft,
                'round' => $latest->round + 1,
                'deadline_at' => $this->deadlineFor($latest),

                // A correction, whatever the round before it was: it fixes what
                // the reviewer named. Never a second re-verification, which only
                // staff open, and only one at a time.
                'purpose' => KycRoundPurpose::Correction,

                // A round opened against a batch version stays on it: the
                // applicant is being asked to fix what was asked, not a new
                // question, and what staff accepted is judged against the same
                // structure it was accepted under.
                'kyc_batch_id' => $latest->kyc_batch_id,
                'kyc_batch_version_id' => $latest->kyc_batch_version_id,

                // A correction of a partial re-verification asks about the same
                // things, not the whole batch.
                'requested_items' => $latest->requested_items,
            ]);

            if ($submission->kyc_batch_version_id !== null) {
                // What was not sent back comes with it: only that is asked again.
                $this->carryForward->handle($latest, $submission);

                // A section whose documents all stood is neither sent nor
                // approved again: only the one sent back is (D110).
                app(KycSections::class)->adoptAccepted(new PartnerKycRound($submission->refresh(), app(KycDocumentStore::class)));

                return $submission;
            }

            /*
             * The new round is snapshotted afresh rather than inheriting the
             * previous one's requirements. A resubmission is judged against
             * the configuration as it stands when it opens — which is the one
             * the applicant is now being shown — and copying stale rules
             * forward would ask them for a document that has since been
             * withdrawn.
             */
            $this->captureRequirements->handle($submission);

            return $submission;
        });
    }

    /**
     * The deadline a resubmission inherits (§7.4).
     *
     * Normally the original: the window covers completing KYC, not each attempt
     * at it, so a reviewer answering on day 25 of 30 leaves five days rather
     * than resetting the clock.
     *
     * Unless it has already passed. Carrying a spent deadline forward would
     * make the new round overdue the moment it opened — the applicant fixes
     * what was asked, resubmits, and is restricted again before they can act.
     * A round they have just been invited to start gets a full window.
     */
    protected function deadlineFor(KycSubmission $previous): ?CarbonImmutable
    {
        $deadline = $previous->deadline_at;

        if ($deadline !== null && $deadline->isFuture()) {
            return $deadline;
        }

        return $this->deadlines->deadlineFrom();
    }
}
