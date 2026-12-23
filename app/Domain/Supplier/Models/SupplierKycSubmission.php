<?php

namespace App\Domain\Supplier\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Kyc\Enums\KycConsequence;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One round of Supplier KYC (D25, P13-7). Belongs to the Supplier, never a
 * `BusinessAccount` — see `App\Domain\Supplier\Models\Supplier`'s docblock for
 * why this is not the generic Client/Partner KYC engine.
 *
 * @property array<string, array<string, mixed>>|null $sections
 * @property CarbonImmutable|null $section_waiting_at
 * @property int $id
 * @property string $public_id
 * @property int $supplier_id
 * @property int $round
 * @property int|null $kyc_batch_id
 * @property int|null $kyc_batch_version_id
 * @property array<string, array<int, string>>|null $selections
 * @property SupplierKycStatus $status
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $reviewed_at
 * @property int|null $reviewed_by
 * @property string|null $decision_note
 * @property KycRoundPurpose $purpose
 * @property array{requirements?: list<string>, selfie?: bool}|null $requested_items
 * @property string|null $request_reason
 * @property string|null $request_instructions
 * @property CarbonImmutable|null $requested_at
 * @property int|null $requested_by
 * @property CarbonImmutable|null $deadline_at
 * @property array<int, string>|null $consequences
 * @property CarbonImmutable|null $deadline_warned_at
 * @property CarbonImmutable|null $deadline_enforced_at
 * @property bool $suspended_for_deadline
 * @property-read Supplier $supplier
 * @property-read User|null $reviewedBy
 * @property-read Collection<int, SupplierKycDocument> $documents
 */
class SupplierKycSubmission extends Model
{
    use HasPublicId, HasStateMachine;

    protected $guarded = [];

    protected $attributes = [
        'status' => SupplierKycStatus::Draft->value,
        'purpose' => 'onboarding',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SupplierKycStatus::class,
            'selections' => 'array',
            'sections' => 'array',
            'section_waiting_at' => 'immutable_datetime',
            'round' => 'integer',
            'purpose' => KycRoundPurpose::class,
            'requested_items' => 'array',
            'requested_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'consequences' => 'array',
            'deadline_warned_at' => 'immutable_datetime',
            'deadline_enforced_at' => 'immutable_datetime',
            'suspended_for_deadline' => 'boolean',
            'submitted_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Opened because Banij asked an active Vendor to verify part of their KYC
     * again (D114), rather than the Vendor's first verification.
     */
    public function isReverification(): bool
    {
        return $this->purpose === KycRoundPurpose::Reverification;
    }

    /**
     * Still waiting on the Vendor or on staff: not approved, not rejected.
     */
    public function isOpen(): bool
    {
        return ! in_array($this->status, [SupplierKycStatus::Approved, SupplierKycStatus::Rejected], true);
    }

    /** The Vendor still owes it and its deadline has passed. */
    public function isOverdue(): bool
    {
        return $this->deadline_at !== null
            && $this->deadline_at->isPast()
            && in_array($this->status, [SupplierKycStatus::Draft, SupplierKycStatus::CorrectionRequired, SupplierKycStatus::Rejected], true);
    }

    /**
     * What this round costs the Vendor while it is open, as a Partner's does
     * (§7.4, D114).
     *
     * @return array<int, KycConsequence>
     */
    public function consequences(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $value): ?KycConsequence => KycConsequence::tryFrom($value),
            is_array($this->consequences) ? $this->consequences : [],
        )));
    }

    /** Whether this round now imposes `$consequence` on the Vendor. */
    public function imposes(KycConsequence $consequence): bool
    {
        if (! $this->isOpen() || ! $this->isReverification() || ! in_array($consequence, $this->consequences(), true)) {
            return false;
        }

        return $consequence->appliesBeforeDeadline() || $this->isOverdue();
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @return HasMany<SupplierKycDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(SupplierKycDocument::class, 'supplier_kyc_submission_id');
    }

    /**
     * @return HasMany<SupplierKycRequirement, $this>
     */
    public function requirements(): HasMany
    {
        return $this->hasMany(SupplierKycRequirement::class, 'supplier_kyc_submission_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * @return HasMany<SupplierKycField, $this>
     */
    public function fields(): HasMany
    {
        return $this->hasMany(SupplierKycField::class, 'supplier_kyc_submission_id');
    }
}
