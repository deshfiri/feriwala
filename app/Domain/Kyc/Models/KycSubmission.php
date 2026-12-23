<?php

namespace App\Domain\Kyc\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Enums\KycConsequence;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Enums\KycStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One round of KYC submission (§7.3).
 *
 * Belongs to the business account rather than the person (D23): commercial
 * onboarding is completed once, by the owner, and an invited staff member has
 * no KYC of their own.
 *
 * @property array<string, array<string, mixed>>|null $sections
 * @property CarbonImmutable|null $section_waiting_at
 * @property int $business_account_id
 * @property KycStatus $status
 * @property int|null $kyc_batch_id
 * @property int|null $kyc_batch_version_id
 * @property array<string, array<int, string>>|null $selections
 * @property array{requirements?: list<string>, selfie?: bool}|null $requested_items
 * @property int $round
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable|null $deadline_at
 * @property CarbonImmutable|null $requested_at
 * @property int|null $requested_by
 * @property string|null $request_reason
 * @property string|null $request_instructions
 * @property KycRoundPurpose $purpose
 * @property array<int, string>|null $consequences
 * @property CarbonImmutable|null $consequences_applied_at
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancellation_reason
 */
class KycSubmission extends Model
{
    use HasPublicId, HasStateMachine;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => KycStatus::class,
            'purpose' => KycRoundPurpose::class,
            'consequences' => 'array',
            'selections' => 'array',
            'sections' => 'array',
            'section_waiting_at' => 'immutable_datetime',
            // What a re-verification asked for, when not the whole batch.
            'requested_items' => 'array',
            'round' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'requested_at' => 'immutable_datetime',
            'consequences_applied_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /**
     * Mirrors the column default, so a round built in memory reads as an
     * onboarding one rather than as nothing.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'purpose' => KycRoundPurpose::Onboarding->value,
    ];

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /**
     * @return HasMany<KycDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(KycDocument::class, 'kyc_submission_id');
    }

    /**
     * @return HasMany<KycSubmissionField, $this>
     */
    public function fields(): HasMany
    {
        return $this->hasMany(KycSubmissionField::class, 'kyc_submission_id');
    }

    /**
     * What this round was opened against (§7.2).
     *
     * A snapshot, not a live lookup. Later configuration changes must not
     * rewrite what an in-progress or historical round was asked for.
     *
     * @return HasMany<KycSubmissionRequirement, $this>
     */
    public function requirements(): HasMany
    {
        return $this->hasMany(KycSubmissionRequirement::class, 'kyc_submission_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * @return HasMany<KycReview, $this>
     */
    public function reviews(): HasMany
    {
        // `id` breaks the tie — see the note on User::statusHistory(). Two
        // reviews can share a second, and their order is the story.
        return $this->hasMany(KycReview::class, 'kyc_submission_id')
            ->latest('created_at')
            ->latest('id');
    }

    /**
     * What the deadline has already caused for this round (§7.4).
     *
     * @return HasMany<KycDeadlineEvent, $this>
     */
    public function deadlineEvents(): HasMany
    {
        return $this->hasMany(KycDeadlineEvent::class, 'kyc_submission_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * Who withdrew this round (§7.2).
     *
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Whether an administrator asked for this round (§7.2).
     *
     * Distinct from a round the applicant opened themselves. The two mean
     * different things to everyone who reads them: one is somebody working
     * through onboarding, the other is a request the business has to answer.
     */
    public function wasRequested(): bool
    {
        return $this->requested_at !== null;
    }

    /**
     * Whether the §7.4 deadline has passed without the round being completed.
     */
    public function isOverdue(): bool
    {
        return $this->deadline_at !== null
            && $this->status->awaitsReview() === false
            && $this->status !== KycStatus::Approved
            && $this->deadline_at->isPast();
    }

    public function isReverification(): bool
    {
        return $this->purpose === KycRoundPurpose::Reverification;
    }

    /**
     * The round this one was opened to correct: the one before it, when a
     * reviewer sent that back or refused it. What was sent back, and the
     * reviewer's words, live there, not here.
     */
    public function sentBackRound(): ?self
    {
        if ($this->round <= 1) {
            return null;
        }

        return self::query()
            ->where('business_account_id', $this->business_account_id)
            ->where('round', $this->round - 1)
            ->whereIn('status', [KycStatus::ResubmissionRequired->value, KycStatus::Rejected->value])
            ->first();
    }

    /**
     * Whether this round is still a live requirement on the business.
     *
     * Decided, or withdrawn, and it is history. Matches the partial unique
     * index that allows one of these per account, so the query and the
     * constraint cannot drift apart.
     */
    public function isOpen(): bool
    {
        return $this->cancelled_at === null
            && $this->status !== KycStatus::Approved
            && $this->status !== KycStatus::Rejected;
    }

    /**
     * The consequences this case carries, as enums.
     *
     * @return array<int, KycConsequence>
     */
    public function consequences(): array
    {
        $stored = $this->consequences;

        if (! is_array($stored) || $stored === []) {
            return [];
        }

        // `tryFrom` rather than `from`: a consequence removed from the enum in
        // a later release must not make an old round unreadable.
        return array_values(array_filter(array_map(
            static fn (string $value): ?KycConsequence => KycConsequence::tryFrom($value),
            $stored,
        )));
    }

    /**
     * Whether this round currently imposes `$consequence` on the business.
     *
     * A consequence that only bites after the deadline does nothing while the
     * business still has time to answer — which is the whole difference
     * between asking for a document and punishing someone for a document they
     * have not been given a chance to send.
     */
    public function imposes(KycConsequence $consequence): bool
    {
        if (! $this->isOpen() || ! $this->isReverification()) {
            return false;
        }

        if (! in_array($consequence, $this->consequences(), true)) {
            return false;
        }

        return $consequence->appliesBeforeDeadline() || $this->isOverdue();
    }
}
