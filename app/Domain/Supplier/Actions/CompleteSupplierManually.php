<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Account\Actions\CompleteAccountManually;
use App\Domain\Account\Actions\VerifyContactManually;
use App\Domain\Account\MobileVerificationRequirement;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Batch\KycApprovalReadiness;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\SupplierKycDocumentStore;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Activates a Supplier in one step, the way {@see CompleteAccountManually}
 * does for a Partner: for a Supplier checked somewhere the platform cannot see
 * (in person, on a call, vouched for) who should not have to walk the funnel.
 *
 * Nothing is skipped; each condition is met through a recorded decision, so the
 * Supplier's history and the audit trail still explain how it became active:
 *
 * - **Email and mobile** are confirmed through {@see VerifyContactManually}
 *   (marked as staff verification, never as a code). Mobile only while the
 *   mobile-verification switch asks for it.
 * - **KYC** is approved through {@see ApproveSupplierKyc} on the Supplier's one
 *   round. A round pinned to a batch is approved on its evidence, so one that
 *   has evidence not yet verified is refused: review it first. A pinned round
 *   with nothing given at all is approved as a staff decision without documents,
 *   exactly as the Partner path opens a round with none.
 * - **Activation** is that approval: the Supplier becomes
 *   {@see SupplierStatus::Approved}, and is told so as usual.
 *
 * Safe to run again: a step already done is not done twice.
 */
class CompleteSupplierManually
{
    /** Statuses still on the onboarding path. */
    public const ELIGIBLE = [
        SupplierStatus::VerificationPending,
        SupplierStatus::KycPending,
        SupplierStatus::UnderReview,
        SupplierStatus::CorrectionRequired,
        SupplierStatus::AwaitingApproval,
    ];

    public function __construct(
        protected VerifyContactManually $verifyContact,
        protected MobileVerificationRequirement $mobileVerification,
        protected AdvanceSupplierPastVerification $advance,
        protected OpenSupplierKycRound $rounds,
        protected ApproveSupplierKyc $approve,
        protected KycApprovalReadiness $readiness,
        protected SupplierKycDocumentStore $store,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * Whether the one-click action applies to this Supplier at all.
     */
    public static function eligible(Supplier $supplier): bool
    {
        return in_array($supplier->status, self::ELIGIBLE, true);
    }

    /**
     * The contact channels this would confirm on staff's word.
     *
     * @return array<int, string>
     */
    public function channelsToConfirm(Supplier $supplier): array
    {
        $channels = [];

        if ($supplier->email_verified_at === null) {
            $channels[] = VerifyContactManually::EMAIL;
        }

        if ($this->mobileVerification->isRequired() && $supplier->mobile_verified_at === null) {
            $channels[] = VerifyContactManually::MOBILE;
        }

        return $channels;
    }

    /**
     * @throws InvalidArgumentException when the Supplier cannot be activated this way, or no reason is given
     */
    public function handle(Supplier $supplier, User $actor, string $reason): Supplier
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('supplier.complete.refused.reason'));
        }

        if (! self::eligible($supplier)) {
            throw new InvalidArgumentException(__('supplier.complete.refused.status', ['status' => $supplier->status->label()]));
        }

        $from = $supplier->status;

        // Refused before anything is written: evidence nobody has verified is
        // never approved over the top.
        $round = $this->rounds->handle($supplier);
        $withoutDocuments = $this->guardEvidence($round);

        foreach ($this->channelsToConfirm($supplier) as $channel) {
            $this->verifyContact->handle($actor, $supplier, $channel, $reason);
            $supplier->refresh();
        }

        $this->advance->handle($supplier);
        $supplier->refresh();

        $this->bringToReview($supplier, $round->refresh(), $actor, $reason, $withoutDocuments);

        $this->approve->handle($round->refresh(), $actor->id, 'Completed manually: '.$reason);

        $supplier->refresh();

        $this->audit->handle(new AuditEntry(
            action: 'supplier.completed_manually',
            actorId: $actor->id,
            auditableType: Supplier::class,
            auditableId: $supplier->id,
            before: ['status' => $from->value],
            after: [
                'status' => $supplier->status->value,
                'kyc_without_documents' => $withoutDocuments,
            ],
            reason: $reason,
            module: 'supplier',
            isSensitive: true,
        ));

        return $supplier;
    }

    /**
     * A round pinned to a batch: either everything given has been verified,
     * or nothing was given at all (then approved as a staff decision).
     *
     * @return bool whether KYC is approved without documents
     *
     * @throws InvalidArgumentException
     */
    protected function guardEvidence(SupplierKycSubmission $round): bool
    {
        if ($round->kyc_batch_version_id === null) {
            return ! $round->documents()->exists();
        }

        $given = $round->documents()->exists() || $round->fields()->exists() || $round->selections !== null;

        if (! $given) {
            return true;
        }

        $problems = $this->readiness->problems(new SupplierKycRound($round, $this->store));

        if ($problems !== []) {
            throw new InvalidArgumentException(__('supplier.complete.refused.evidence', ['problems' => implode(' ', $problems)]));
        }

        return false;
    }

    /**
     * Brings the round and the Supplier to "under review", where the approval
     * lands, through recorded transitions.
     */
    protected function bringToReview(Supplier $supplier, SupplierKycSubmission $round, User $actor, string $reason, bool $withoutDocuments): void
    {
        $this->database->transaction(function () use ($supplier, $round, $actor, $reason, $withoutDocuments) {
            /** @var SupplierKycSubmission $lockedRound */
            $lockedRound = SupplierKycSubmission::query()->lockForUpdate()->findOrFail($round->id);

            // A batch round given nothing is approved as a decision, not on its
            // (empty) evidence: it no longer stands for the batch.
            if ($withoutDocuments && $lockedRound->kyc_batch_version_id !== null) {
                $lockedRound->forceFill(['kyc_batch_id' => null, 'kyc_batch_version_id' => null])->save();
            }

            if (in_array($lockedRound->status, [SupplierKycStatus::Draft, SupplierKycStatus::CorrectionRequired], true)) {
                $lockedRound->transitionTo(SupplierKycStatus::Submitted);
                $lockedRound->forceFill(['submitted_at' => now()])->save();
            }

            if ($lockedRound->status === SupplierKycStatus::Submitted) {
                $lockedRound->transitionTo(SupplierKycStatus::UnderReview)->save();
            }

            /** @var Supplier $locked */
            $locked = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            if (in_array($locked->status, [SupplierStatus::KycPending, SupplierStatus::CorrectionRequired], true)) {
                $locked->transitionWithHistory(
                    SupplierStatus::UnderReview,
                    new StatusChange(actorId: $actor->id, reason: 'KYC completed by staff: '.$reason),
                    ['source' => SupplierStatusChangeSource::Staff],
                );
            }
        });
    }
}
