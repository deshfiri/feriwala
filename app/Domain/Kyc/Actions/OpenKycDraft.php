<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Batch\AssignKycBatch;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\KycDeadlines;
use App\Domain\Kyc\KycSelfiePolicy;
use App\Domain\Kyc\Models\KycSubmission;
use Illuminate\Database\DatabaseManager;

/**
 * Gets the draft an applicant should be filling in, creating one if needed.
 *
 * Returns the open draft when there is one, so revisiting the form does not
 * strand documents on an abandoned round. Locks while it looks, because two
 * tabs open at once would otherwise create two drafts and the applicant would
 * see their uploads disappear when they submitted the wrong one.
 */
class OpenKycDraft
{
    public function __construct(
        protected StartKycResubmission $startResubmission,
        protected CaptureRoundRequirements $captureRequirements,
        protected AssignKycBatch $batches,
        protected KycDeadlines $deadlines,
        protected DatabaseManager $database,
        protected KycSelfiePolicy $selfies,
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
                $first = KycSubmission::create([
                    'business_account_id' => $account->id,
                    'status' => KycStatus::Draft,
                    'round' => 1,

                    // The §7.4 clock starts when the applicant is first able to
                    // act, not at registration — they cannot be late for
                    // something that was not yet open to them. Null when no
                    // deadline is configured.
                    'deadline_at' => $this->deadlines->deadlineFrom(),
                ]);

                return $this->withRequirements($first);
            }

            if ($latest->status->isEditable()) {
                /*
                 * Captured here as well as at creation, and idempotently.
                 * Rounds opened before requirement snapshots existed have none,
                 * and a form rendering nothing at all would be worse than one
                 * built from the configuration as it stands today.
                 */
                return $this->withRequirements($latest);
            }

            // Awaiting or holding a decision — the applicant should be looking
            // at it, not editing it.
            if ($latest->status->awaitsReview() || $latest->status === KycStatus::Approved) {
                return $latest;
            }

            return $this->withRequirements($this->startResubmission->handle($account));
        });
    }

    /**
     * The round, with what it asks for recorded against it (§7.2).
     */
    protected function withRequirements(KycSubmission $submission): KycSubmission
    {
        $this->resolveSelfie($submission);

        // A round the applicant has given nothing to is given the default batch, if
        // there is one that applies (D30). One that has begun under the older flow
        // keeps it.
        //
        // "Given nothing" means no file, no typed value and no choice made. The
        // older flow's snapshot of what was asked is not something the applicant
        // did: it is written the first time the form is opened, so counting it
        // would mean a form merely looked at before a batch was switched on could
        // never move onto it.
        //
        // Only a round of the first pass, though — the first round, or a later one
        // still onboarding the applicant. A correction or a re-verification was
        // opened to fix or renew something specific (by the reviewer's feedback,
        // or by staff choosing what to ask for), and a different form would answer
        // a different question.
        $untouched = ($submission->round === 1 || $this->stillOnboarding($submission))
            && $submission->submitted_at === null
            && ! $submission->documents()->exists()
            && ! $submission->fields()->exists()
            && $submission->selections === null;

        // Already on a batch version: that version is the round, unless nobody has
        // begun it. Then it follows the batch as set now, so a change staff
        // published, or another default, reaches the Partner (2026-12-17).
        if ($submission->kyc_batch_version_id !== null) {
            if ($untouched) {
                $this->batches->followForPartner($submission);
            }

            return $submission;
        }

        if ($untouched && $this->batches->forPartner($submission)) {
            return $submission;
        }

        $this->captureRequirements->handle($submission);

        return $submission;
    }

    /**
     * A round still taking the applicant through onboarding: the first pass, or
     * a correction of it. A correction keeps what was not sent back, so one that
     * carried nothing over has nothing to keep and may follow the batch as set
     * now. A re-verification, or a correction of one that asked for only some
     * things, answers what staff asked, so it keeps its form.
     */
    protected function stillOnboarding(KycSubmission $submission): bool
    {
        return $submission->purpose === KycRoundPurpose::Onboarding
            || ($submission->purpose === KycRoundPurpose::Correction && $submission->requested_items === null);
    }

    /**
     * Whether this draft asks for a selfie, as the admin has set it for this
     * partner or for everyone (D39). Kept up to date while the partner is still
     * filling the round in, and frozen once it is submitted, so a reviewer
     * judges it against what it asked for.
     */
    protected function resolveSelfie(KycSubmission $submission): void
    {
        $account = $submission->businessAccount;

        if ($account === null || $submission->submitted_at !== null) {
            return;
        }

        $mode = $this->selfies->forAccount($account)?->value;

        if ($submission->selfie_mode !== $mode) {
            $submission->forceFill(['selfie_mode' => $mode])->save();
        }
    }
}
