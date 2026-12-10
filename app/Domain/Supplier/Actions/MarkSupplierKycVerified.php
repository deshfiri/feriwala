<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Batch\KycApprovalReadiness;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\SupplierKycDocumentStore;
use App\Notifications\Supplier\SupplierKycVerified;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;

/**
 * Moves a Supplier from "Under review" to "Awaiting approval" once every
 * document of its KYC round has been verified.
 *
 * Verifying the documents is not activating the account: that stays a
 * separate decision ({@see ApproveSupplierKyc}) by someone who may approve
 * Suppliers. Called after each review; does nothing until the round is
 * complete, and nothing for a round with no per-document review.
 */
class MarkSupplierKycVerified
{
    public function __construct(
        protected DatabaseManager $database,
        protected KycApprovalReadiness $readiness,
        protected SupplierKycDocumentStore $store,
        protected RecordAuditLog $audit,
    ) {}

    public function handle(Supplier $supplier, int $reviewerId): bool
    {
        $round = $supplier->kycSubmissions()->first();

        if ($supplier->status !== SupplierStatus::UnderReview
            || $round === null
            || $round->kyc_batch_version_id === null
            || $round->status !== SupplierKycStatus::UnderReview) {
            return false;
        }

        if ($this->readiness->problems(new SupplierKycRound($round, $this->store)) !== []) {
            return false;
        }

        $moved = $this->database->transaction(function () use ($supplier, $reviewerId) {
            /** @var Supplier $locked */
            $locked = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            if ($locked->status !== SupplierStatus::UnderReview) {
                return false;
            }

            $locked->forceFill(['kyc_verified_at' => now()])->save();

            $locked->transitionWithHistory(
                SupplierStatus::AwaitingApproval,
                new StatusChange(actorId: $reviewerId, reason: 'Every KYC document is verified.'),
                ['source' => SupplierStatusChangeSource::Staff],
            );

            $this->audit->handle(new AuditEntry(
                action: 'supplier_kyc.verified',
                actorId: $reviewerId,
                auditableType: Supplier::class,
                auditableId: $locked->id,
                before: ['status' => SupplierStatus::UnderReview->value],
                after: ['status' => SupplierStatus::AwaitingApproval->value],
                module: PermissionModule::SupplierKyc->value,
            ));

            return true;
        });

        if ($moved) {
            $supplier->refresh()->notify((new SupplierKycVerified)->locale($supplier->locale));
        }

        return $moved;
    }
}
