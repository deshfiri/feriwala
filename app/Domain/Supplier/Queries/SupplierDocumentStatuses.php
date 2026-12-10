<?php

namespace App\Domain\Supplier\Queries;

use App\Domain\Kyc\Batch\KycEvidenceItem;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Batch\RecordKycVerdict;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Models\SupplierKycEvidenceReview;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\SupplierKycDocumentStore;
use Carbon\CarbonImmutable;

/**
 * Where each document of a Supplier's current KYC round stands, one row per
 * document: not submitted, pending verification, verified, rejected,
 * resubmission required, or expired (verified, but past the expiry date the
 * reviewer set).
 *
 * Derived from the evidence and the verdicts, never stored, so it cannot
 * disagree with the review itself.
 */
class SupplierDocumentStatuses
{
    public const NOT_SUBMITTED = 'not_submitted';

    public const PENDING = 'pending';

    public const VERIFIED = 'verified';

    public const REJECTED = 'rejected';

    public const RESUBMISSION = 'resubmission_required';

    public const EXPIRED = 'expired';

    /** How soon before expiry a document counts as "expiring". */
    public const EXPIRING_DAYS = 30;

    public function __construct(protected SupplierKycDocumentStore $store) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function for(SupplierKycSubmission $submission): array
    {
        $round = new SupplierKycRound($submission, $this->store);
        $definition = $round->definition();
        $evidence = $round->evidence();
        $verdicts = $round->latestVerdictRecords();
        $correcting = $submission->status === SupplierKycStatus::CorrectionRequired;

        $rows = [];

        foreach ($this->slots($submission, $definition) as $slot) {
            $key = KycEvidenceItem::keyFor($slot['requirement'], $slot['slot']);
            $item = $evidence[$key] ?? null;
            $verdict = $verdicts[$key] ?? null;

            // A verdict that judged older evidence does not describe this one.
            if ($item !== null && $verdict !== null && $verdict->evidence_ref !== null && $verdict->evidence_ref !== $item->ref) {
                $verdict = null;
            }

            $rows[] = [
                'requirement' => $slot['requirement'],
                'slot' => $slot['slot'],
                'name' => $slot['name'],
                'required' => $slot['required'],
                'status' => $status = $this->status($item, $verdict, $correcting),
                'status_label' => __('supplier.documents.statuses.'.$status),
                'tone' => $this->tone($status),
                'expires_on' => $item === null ? null : $verdict?->expires_on?->toDateString(),
                'expiring_soon' => $status === self::VERIFIED
                    && $verdict?->expires_on !== null
                    && $verdict->expires_on->lessThanOrEqualTo(CarbonImmutable::today()->addDays(self::EXPIRING_DAYS)),
                'note' => $item === null ? null : $verdict?->note,
                'internal_note' => $verdict?->internal_note,
                'reviewed_at' => $verdict?->created_at->toIso8601String(),
            ];
        }

        return $rows;
    }

    protected function status(?KycEvidenceItem $item, ?SupplierKycEvidenceReview $verdict, bool $correcting): string
    {
        if ($item === null) {
            return $correcting && $verdict?->status === RecordKycVerdict::REJECTED ? self::RESUBMISSION : self::NOT_SUBMITTED;
        }

        if ($verdict === null) {
            return self::PENDING;
        }

        if ($verdict->status === RecordKycVerdict::REJECTED) {
            return $correcting ? self::RESUBMISSION : self::REJECTED;
        }

        return $verdict->expires_on !== null && $verdict->expires_on->isPast() && ! $verdict->expires_on->isToday()
            ? self::EXPIRED
            : self::VERIFIED;
    }

    protected function tone(string $status): string
    {
        return match ($status) {
            self::VERIFIED => 'success',
            self::REJECTED, self::EXPIRED => 'danger',
            self::RESUBMISSION => 'warning',
            self::PENDING => 'info',
            default => 'neutral',
        };
    }

    /**
     * Every document slot the round asks for.
     *
     * @return array<int, array{requirement: string, slot: string, name: string, required: bool}>
     */
    protected function slots(SupplierKycSubmission $submission, ?KycRoundDefinition $definition): array
    {
        $slots = [];

        if ($definition !== null) {
            foreach ($definition->groups() as $group) {
                foreach ($group['requirements'] as $requirement) {
                    $name = KycRoundDefinition::localized($requirement, 'name');

                    foreach ($requirement['slots'] ?? [] as $slot) {
                        $label = KycRoundDefinition::localized($slot, 'name');

                        $slots[] = [
                            'requirement' => (string) $requirement['key'],
                            'slot' => (string) $slot['key'],
                            'name' => $label !== '' && $label !== $name ? $name.' — '.$label : $name,
                            'required' => (bool) ($slot['required'] ?? $requirement['required'] ?? true),
                        ];
                    }
                }
            }

            return $slots;
        }

        foreach ($submission->requirements as $requirement) {
            if ($requirement->requires_file) {
                $slots[] = ['requirement' => $requirement->key, 'slot' => 'file', 'name' => $requirement->name, 'required' => $requirement->is_required];
            }

            if ($requirement->requires_value) {
                $slots[] = ['requirement' => $requirement->key, 'slot' => 'value', 'name' => $requirement->value_label ?? $requirement->name, 'required' => $requirement->is_required];
            }
        }

        return $slots;
    }
}
