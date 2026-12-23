<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Actions\RequestKycUpdate;
use App\Domain\Kyc\Batch\AssignKycBatch;
use App\Domain\Kyc\Batch\KycVerificationItems;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Kyc\Enums\KycConsequence;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Exceptions\InvalidKycRequestItems;
use App\Domain\Kyc\KycDeadlines;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\SupplierKycDocumentStore;
use App\Models\User;
use App\Notifications\Supplier\SupplierKycUpdateRequested;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * Asks an active Vendor to verify part of their KYC again, exactly as a
 * Partner is asked ({@see RequestKycUpdate}; Project Owner, 2026-12-23: "for
 * vendor and for the partner ... there will be no different"; D114): by staff
 * from the Vendor's page, or by Banij once a document expires or becomes
 * required.
 *
 * The request opens a new round asking only for the sections named, with the
 * usual time to answer. The Vendor keeps trading; what it costs them while it
 * is open, and once the deadline passes, is what staff chose, as for a Partner.
 */
class RequestSupplierKycUpdate
{
    /** What can be asked of a Vendor while the round is open (§7.4). */
    public const CONSEQUENCES = [
        KycConsequence::WarningOnly,
        KycConsequence::BlockPublishing,
        KycConsequence::BlockWithdrawals,
        KycConsequence::SuspendAfterDeadline,
    ];

    public function __construct(
        protected AssignKycBatch $batches,
        protected KycVerificationItems $verifications,
        protected SupplierKycDocumentStore $store,
        protected KycDeadlines $deadlines,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  string  $reason  internal: why we asked
     * @param  string  $instructions  what the Vendor is told to do
     * @param  list<string>|null  $items  which verifications to ask for again, as
     *                                    {@see KycVerificationItems} names them;
     *                                    null asks for the whole set
     * @param  string  $askedBy  the check that asked, when no person did
     * @param  array<int, KycConsequence>|null  $consequences
     *
     * @throws InvalidArgumentException
     */
    public function handle(
        Supplier $supplier,
        string $reason,
        string $instructions,
        ?array $items = null,
        ?KycBatch $batch = null,
        string $askedBy = 'Expired document check',
        ?User $requestedBy = null,
        ?CarbonImmutable $deadline = null,
        ?array $consequences = null,
    ): SupplierKycSubmission {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A KYC update request needs an internal reason.');
        }

        if (trim($instructions) === '') {
            throw new InvalidArgumentException('A KYC update request needs instructions for the Vendor.');
        }

        if ($items !== null && $items === []) {
            throw new InvalidKycRequestItems(__('account.kyc_update.items_empty'));
        }

        if ($deadline !== null && $deadline->isPast()) {
            throw new InvalidArgumentException('A KYC update deadline cannot be in the past.');
        }

        $consequences = $this->normaliseConsequences($consequences);
        $deadline ??= $this->deadlines->deadlineFrom();

        if ($consequences !== null && $deadline === null) {
            throw new InvalidArgumentException('Choose a deadline for a request that restricts the Vendor.');
        }

        $round = $this->database->transaction(function () use ($supplier, $reason, $instructions, $items, $batch, $askedBy, $requestedBy, $deadline, $consequences) {
            // The Vendor is locked, not its newest round: two requests at once
            // would otherwise both read the same "newest" and open the same round.
            $locked = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            if ($locked->status !== SupplierStatus::Approved) {
                throw new InvalidArgumentException('Only an active Vendor is asked to verify again.');
            }

            $latest = $locked->kycSubmissions()->first();

            // Never verified, or a round already open or waiting on staff: the
            // Vendor would not know which one the request meant.
            if ($latest === null || ! in_array($latest->status, [SupplierKycStatus::Approved, SupplierKycStatus::Rejected], true)) {
                throw new InvalidArgumentException('This Vendor already has a KYC round in progress.');
            }

            try {
                $round = $locked->kycSubmissions()->create([
                    'round' => $latest->round + 1,
                    'status' => SupplierKycStatus::Draft,
                    'purpose' => KycRoundPurpose::Reverification,
                    'request_reason' => trim($reason),
                    'request_instructions' => trim($instructions),
                    'requested_at' => now(),
                    'requested_by' => $requestedBy?->id,
                    'deadline_at' => $deadline,
                    'consequences' => $consequences,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new InvalidArgumentException('This Vendor already has a KYC round in progress.');
            }

            $round->setRelation('supplier', $locked);

            if (! $this->batches->forSupplier($round, $batch, $requestedBy)) {
                throw new InvalidKycRequestItems(__('account.kyc_update.verifications_none'));
            }

            if ($items !== null) {
                // Read off the whole version the round was just given, then kept to.
                $definition = (new SupplierKycRound($round->refresh(), $this->store))->definition();

                if ($definition === null) {
                    throw new InvalidKycRequestItems(__('account.kyc_update.verifications_none'));
                }

                $round->forceFill(['requested_items' => $this->verifications->resolve($definition, $items)])->save();
            }

            $this->audit->handle(new AuditEntry(
                action: 'supplier_kyc.update_requested',
                actorId: $requestedBy?->id,
                actorType: $requestedBy === null ? 'system' : 'user',
                actorLabel: $requestedBy === null ? $askedBy : null,
                auditableType: SupplierKycSubmission::class,
                auditableId: $round->id,
                after: [
                    'round' => $round->round,
                    'purpose' => KycRoundPurpose::Reverification->value,
                    'deadline_at' => $round->deadline_at?->toIso8601String(),
                    'consequences' => $consequences ?? [],
                ],
                reason: trim($reason),
                note: trim($instructions),
                module: PermissionModule::SupplierKyc->value,
            ));

            return $round;
        });

        // After the commit: never a message about a round that rolled back.
        $supplier->notify((new SupplierKycUpdateRequested($round->request_instructions))->locale($supplier->locale));

        return $round;
    }

    /**
     * The chosen consequences as stored, or null for none. "Notify only" is
     * nothing, as for a Partner; one a Vendor cannot be given is refused.
     *
     * @param  array<int, KycConsequence>|null  $consequences
     * @return list<string>|null
     */
    protected function normaliseConsequences(?array $consequences): ?array
    {
        $real = [];

        foreach ($consequences ?? [] as $consequence) {
            if (! in_array($consequence, self::CONSEQUENCES, true)) {
                throw new InvalidArgumentException('That restriction does not apply to a Vendor.');
            }

            if ($consequence !== KycConsequence::WarningOnly) {
                $real[$consequence->value] = $consequence->value;
            }
        }

        return $real === [] ? null : array_values($real);
    }
}
