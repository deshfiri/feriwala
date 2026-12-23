<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Batch\KycApprovalReadiness;
use App\Domain\Kyc\Batch\KycReviewRefused;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\SupplierKycDocumentStore;
use App\Notifications\Supplier\SupplierApproved;
use App\Notifications\Supplier\SupplierReverified;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Approves a Supplier's KYC round (D25, P13-7).
 *
 * This is the one action that activates operational Supplier access:
 * approving the round moves the Supplier itself to
 * {@see SupplierStatus::Approved}, and {@see Supplier::isOperational()} —
 * which every server-side Supplier guard asks — answers true from this
 * moment on.
 */
class ApproveSupplierKyc
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected KycApprovalReadiness $readiness,
        protected SupplierKycDocumentStore $store,
    ) {}

    /**
     * @throws KycReviewRefused when a round on a batch still has an unmet group or unreviewed evidence
     */
    public function handle(SupplierKycSubmission $submission, int $reviewerId, ?string $decisionNote = null): SupplierKycSubmission
    {
        if ($submission->kyc_batch_version_id !== null) {
            $problems = $this->readiness->problems(new SupplierKycRound($submission, $this->store));

            if ($problems !== []) {
                throw KycReviewRefused::notReadyToApprove($problems);
            }
        }

        if ($submission->isReverification()) {
            return $this->approveAgain($submission, $reviewerId, $decisionNote);
        }

        $supplier = $this->database->transaction(function () use ($submission, $reviewerId, $decisionNote) {
            /** @var Supplier $locked */
            $locked = Supplier::query()->lockForUpdate()->findOrFail($submission->supplier_id);

            if (! $locked->status->awaitsDecision()) {
                throw new InvalidArgumentException('This Vendor is not awaiting a KYC decision.');
            }

            $before = $locked->status;

            $submission->transitionTo(SupplierKycStatus::Approved)->save();
            $submission->forceFill([
                'reviewed_at' => now(),
                'reviewed_by' => $reviewerId,
                'decision_note' => $decisionNote,
            ])->save();

            $locked->transitionWithHistory(
                SupplierStatus::Approved,
                new StatusChange(actorId: $reviewerId, reason: $decisionNote ?? 'KYC approved.'),
                ['source' => SupplierStatusChangeSource::Staff],
            );

            $this->audit->handle(new AuditEntry(
                action: 'supplier.approved',
                actorId: $reviewerId,
                auditableType: Supplier::class,
                auditableId: $locked->id,
                before: ['status' => $before->value],
                after: ['status' => SupplierStatus::Approved->value],
                reason: $decisionNote,
                module: PermissionModule::Supplier->value,
            ));

            return $locked;
        });

        $supplier->notify((new SupplierApproved)->locale($supplier->locale));

        return $submission->refresh();
    }

    /**
     * A round an active Vendor was asked to send again (D114): approving it
     * approves the round. The Vendor was active throughout and stays so.
     */
    protected function approveAgain(SupplierKycSubmission $submission, int $reviewerId, ?string $decisionNote): SupplierKycSubmission
    {
        $supplier = $this->database->transaction(function () use ($submission, $reviewerId, $decisionNote) {
            $locked = Supplier::query()->lockForUpdate()->findOrFail($submission->supplier_id);
            $round = SupplierKycSubmission::query()->lockForUpdate()->findOrFail($submission->id);

            if ($round->status !== SupplierKycStatus::UnderReview) {
                throw new InvalidArgumentException('This verification is not waiting for a decision.');
            }

            $round->transitionTo(SupplierKycStatus::Approved)->save();
            $round->forceFill([
                'reviewed_at' => now(),
                'reviewed_by' => $reviewerId,
                'decision_note' => $decisionNote,
            ])->save();

            // Suspended by Banij only because the deadline passed: lifted now
            // the reason is gone, as a Partner's restriction is (§7.4).
            if ($round->suspended_for_deadline && $locked->status === SupplierStatus::Suspended) {
                $locked->transitionWithHistory(
                    SupplierStatus::Approved,
                    new StatusChange(actorId: $reviewerId, reason: 'KYC verified again: deadline suspension lifted.'),
                    ['source' => SupplierStatusChangeSource::System],
                );
                $round->forceFill(['suspended_for_deadline' => false])->save();
            }

            $this->audit->handle(new AuditEntry(
                action: 'supplier_kyc.reverified',
                actorId: $reviewerId,
                auditableType: SupplierKycSubmission::class,
                auditableId: $round->id,
                before: ['status' => SupplierKycStatus::UnderReview->value],
                after: ['status' => SupplierKycStatus::Approved->value, 'round' => $round->round],
                reason: $decisionNote,
                module: PermissionModule::SupplierKyc->value,
            ));

            return $locked;
        });

        $supplier->notify((new SupplierReverified)->locale($supplier->locale));

        return $submission->refresh();
    }
}
