<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Kyc\Batch\AssignKycBatch;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;

/**
 * The Supplier's KYC round — the one their own screens work against (D25,
 * P13-7).
 *
 * A Supplier has exactly one round in this beta. The first is opened on
 * demand as a {@see SupplierKycStatus::Draft}; from then on the same round is
 * returned whatever state it is in, so a submitted, decided or under-review
 * round is shown read-only rather than quietly replaced by a fresh draft the
 * Supplier could keep adding documents to. A correction reopens the *same*
 * round ({@see SupplierKycStatus::CorrectionRequired} → submitted), and a
 * rejection is final until staff decides otherwise — there is no Supplier-side
 * "start again".
 *
 * An editable round is given what it asks for ({@see CaptureSupplierKycRequirements})
 * the first time it is opened, including a draft that pre-dates requirements.
 * A round already under review is left as it is.
 */
class OpenSupplierKycRound
{
    public function __construct(
        protected CaptureSupplierKycRequirements $capture,
        protected AssignKycBatch $batches,
        protected StartSupplierKycFollowUp $followUp,
    ) {}

    public function handle(Supplier $supplier): SupplierKycSubmission
    {
        $round = $supplier->kycSubmissions()->first()
            ?? $supplier->kycSubmissions()->create([
                'round' => 1,
                'status' => SupplierKycStatus::Draft,
            ]);

        // A "verify again" staff rejected is still owed: the active Vendor is
        // given it again to answer, as a Partner is (D114).
        if ($round->status === SupplierKycStatus::Rejected && $round->isReverification()) {
            return $this->followUp->handle($round);
        }

        if (! $round->status->isEditable()) {
            return $round;
        }

        // A round the Supplier has given nothing to is given the default batch,
        // if there is one; one that has begun under the older flow keeps it. The
        // older flow's snapshot of what was asked is written when the form is
        // first opened and is not something the Supplier did, so it does not
        // count as having begun.
        //
        // Never a round that has been sent: one reopened for a correction is
        // being fixed against what was asked.
        $untouched = $round->submitted_at === null
            && ! $round->documents()->exists()
            && ! $round->fields()->exists()
            && $round->selections === null;

        // Already on a batch version (D30): that version is the round, unless nobody
        // has begun it. Then it follows the batch as set now (2026-12-17).
        if ($round->kyc_batch_version_id !== null) {
            if ($untouched) {
                $this->batches->followForSupplier($round);
            }

            return $round;
        }

        if (! ($untouched && $this->batches->forSupplier($round))) {
            $this->capture->handle($round);
        }

        return $round;
    }
}
