<?php

namespace App\Domain\Kyc\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Batch\KycCompletion;
use App\Domain\Kyc\Batch\KycEvidenceItem;
use App\Domain\Kyc\Batch\KycFeedbackPlacement;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycDocument;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Models\KycReview;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Kyc\Models\KycSubmissionRequirement;
use Illuminate\Support\Collection;

/**
 * An applicant's own KYC history (§7.3, P1-27).
 *
 * The whole point of this class is what it leaves out. A KYC round carries
 * three kinds of writing about the applicant, and only one of them is theirs to
 * read:
 *
 *   - `user_visible_feedback` — written **to** them. Included.
 *   - `reason` and `internal_note` — written **about** them, for colleagues and
 *     auditors. Never included.
 *   - `request_reason` on a requested update — likewise internal; the applicant
 *     gets `request_instructions`.
 *
 * Assembling the payload here rather than in a controller means there is one
 * place to audit that, and one place a test can hold. A reviewer's private note
 * reaching the person it is about is not a display bug — it is a disclosure.
 *
 * Reviewer identity is omitted for the same reason: an applicant needs to know
 * what was decided, not which member of staff to argue with.
 */
class ApplicantKycHistory
{
    public function __construct(
        protected KycCompletion $completion,
        protected KycDocumentStore $store,
        protected KycFeedbackPlacement $placement,
    ) {}

    /**
     * Every round this account has had, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forAccount(BusinessAccount $account): array
    {
        $submissions = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->with(['requirements', 'documents.documentType', 'fields.documentType', 'reviews'])
            ->orderByDesc('round')
            ->get();

        // Approved since: why an earlier round was sent back is over and is not
        // shown. Until then the reason stays (Project Owner, 2026-12-28).
        $approvedRound = (int) $submissions->where('status', KycStatus::Approved)->max('round');

        return $submissions->map(fn (KycSubmission $submission) => $this->round($submission, $submission->round <= $approvedRound))->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function round(KycSubmission $submission, bool $approvedSince): array
    {
        $documents = $submission->documents->keyBy('kyc_document_type_id');
        $fields = $submission->fields->keyBy('kyc_document_type_id');

        // Only what was written to them, newest first.
        $feedback = $submission->reviews
            ->map(fn (KycReview $review) => [
                'outcome' => $review->to_status,
                'feedback' => $review->user_visible_feedback,
                'at' => $review->created_at->toIso8601String(),
            ])
            ->filter(fn (array $entry) => filled($entry['feedback']))
            ->values()
            ->all();

        $verifications = $this->verifications($submission, $documents, $fields);

        $placed = $this->placement->place(
            $submission->kyc_batch_version_id === null ? null : (new PartnerKycRound($submission, $this->store))->definition(),
            array_map(fn (string $status) => $status === 'sent_back', array_column($verifications, 'status', 'key')),
            array_column($feedback, 'feedback'),
        );

        $verifications = array_map(fn (array $one) => [
            ...$one,
            'feedback' => $approvedSince || in_array($one['status'], ['verified', 'accepted'], true) ? [] : $placed[$one['key']],
        ], $verifications);

        return [
            'id' => $submission->public_id,

            'status' => $submission->status->value,
            'status_label' => $submission->status->label(),
            'status_tone' => $submission->status->tone(),
            'is_editable' => $submission->status->isEditable(),

            'opened_at' => $submission->created_at?->toIso8601String(),
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'reviewed_at' => $submission->reviewed_at?->toIso8601String(),

            'deadline_at' => $submission->deadline_at?->toIso8601String(),
            'days_remaining' => $this->daysRemaining($submission),
            'is_overdue' => $submission->isOverdue(),

            /*
             * A round an administrator asked for (§7.2). The applicant is told
             * that it was requested and what to do — never why we asked, which
             * is `request_reason` and stays internal.
             */
            'was_requested' => $submission->wasRequested(),
            'instructions' => $submission->request_instructions,

            // As the mobile app reads it (API v1): unchanged.
            'requirements' => $submission->kyc_batch_version_id !== null
                ? $this->batchSteps($submission)
                : $submission->requirements
                    ->map(fn (KycSubmissionRequirement $requirement) => [
                        'key' => $requirement->key,
                        'name' => $requirement->name,
                        'instructions' => $requirement->instructions,
                        'is_required' => $requirement->is_required,
                        'status' => $this->requirementStatus($requirement, $documents, $fields),
                    ])->values()->all(),

            // One entry per verification — identity, business — with the
            // document given and where it stands (Project Owner, 2026-12-18:
            // "identity verification, business verification, not the single
            // verification").
            // Each carries the reasons written about it, to show on its card.
            'verifications' => $verifications,

            // As written, whole: the mobile app reads this.
            'feedback' => $feedback,
        ];
    }

    /**
     * The verifications a round asked for.
     *
     * A round on a batch has one per group: the identity group as "Identity
     * Verification", each other under its own name ("Business Verification").
     * An older round had no groups: it was the identity verification, with
     * whatever documents it asked for.
     *
     * Status, per verification: `verified` once the round is approved;
     * `sent_back` when something in it was rejected; `accepted` when all of it
     * was accepted and the round is not decided yet; `supplied` when given and
     * not yet judged; `outstanding` or `not_supplied` when not given.
     *
     * @param  Collection<int, KycDocument>  $documents
     * @param  Collection<int, mixed>  $fields
     * @return list<array{key: string, name: string, kind: string, detail: string|null, is_required: bool, status: string}>
     */
    protected function verifications(KycSubmission $submission, Collection $documents, Collection $fields): array
    {
        $approved = $submission->status === KycStatus::Approved;

        if ($submission->kyc_batch_version_id !== null) {
            return $this->batchVerifications($submission, $approved);
        }

        // An older round: one identity verification, naming what it holds.
        $names = [];
        $complete = true;

        if ($submission->requirements->isNotEmpty()) {
            foreach ($submission->requirements as $requirement) {
                $status = $this->requirementStatus($requirement, $documents, $fields);

                if ($status === 'supplied') {
                    $names[] = $requirement->name;
                } elseif ($status === 'outstanding') {
                    $complete = false;
                }
            }
        } else {
            $names = $this->givenDocumentNames($submission);
        }

        return [[
            'key' => 'identity',
            'name' => (string) __('kyc.batch_form.identity_step'),
            'kind' => 'identity',
            // Approved with nothing on file: staff confirmed it themselves.
            'detail' => $names !== [] ? implode(' · ', $names) : ($approved ? (string) __('kyc.history.verified_by_team') : null),
            'is_required' => true,
            'status' => match (true) {
                $approved => 'verified',
                $complete && $names !== [] => 'supplied',
                default => 'outstanding',
            },
        ]];
    }

    /**
     * An older round that kept no list of what it asked: the kinds of document
     * and detail it holds.
     *
     * @return list<string>
     */
    protected function givenDocumentNames(KycSubmission $submission): array
    {
        return array_values($submission->documents->whereNull('superseded_at')->pluck('documentType')
            ->merge($submission->fields->filter(fn ($field) => filled($field->value))->pluck('documentType'))
            ->filter()
            ->unique('id')
            ->sortBy('sort_order')
            ->map(fn (KycDocumentType $type) => $type->name)
            ->all());
    }

    /**
     * Whether one item has been supplied — never where the file is stored.
     *
     * §7.5 keeps the disk, path and checksum out of every representation; the
     * applicant needs to know an upload landed, not how to reach it.
     *
     * @param  Collection<int, KycDocument>  $documents
     * @param  Collection<int, mixed>  $fields
     */
    protected function requirementStatus(
        KycSubmissionRequirement $requirement,
        $documents,
        $fields,
    ): string {
        $document = $documents->get($requirement->kyc_document_type_id);
        $field = $fields->get($requirement->kyc_document_type_id);

        $needsFile = $requirement->requires_file;
        $needsValue = $requirement->requires_value;

        $hasFile = $document !== null;
        $hasValue = $field !== null && filled($field->value);

        if (($needsFile && ! $hasFile) || ($needsValue && ! $hasValue)) {
            return $requirement->is_required ? 'outstanding' : 'not_supplied';
        }

        return 'supplied';
    }

    /**
     * A round on a batch: one verification per group, naming the document
     * given for it — the National ID, say, where the group offered a choice —
     * never the group's long description.
     *
     * @return list<array{key: string, name: string, kind: string, detail: string|null, is_required: bool, status: string}>
     */
    protected function batchVerifications(KycSubmission $submission, bool $approved): array
    {
        $round = new PartnerKycRound($submission, $this->store);
        $definition = $round->definition();

        if ($definition === null) {
            return [];
        }

        $result = $this->completion->evaluate($round);
        $evidence = $round->evidence();
        $identity = $definition->identityGroupKey();
        $verifications = [];

        // The selfie is part of identity verification (Project Owner,
        // 2026-12-18): it counts in the identity group, never on its own.
        $selfie = $result->selfie;
        $selfieItem = $evidence[KycEvidenceItem::keyFor(KycRoundDefinition::SELFIE_REQUIREMENT, KycRoundDefinition::SELFIE_SLOT)] ?? null;

        foreach ($definition->groups() as $index => $group) {
            $options = $result->groups[$index]['options'];
            $chosen = array_values(array_filter($options, fn (array $option) => $option['chosen']));
            $given = array_values(array_filter($chosen, fn (array $option) => $option['complete']));
            $sentBack = array_filter($chosen, fn (array $option) => $option['rejected'] !== []) !== [];
            $satisfied = $result->groups[$index]['satisfied'];

            $givenKeys = array_column($given, 'key');
            $held = array_values(array_filter($evidence, fn (KycEvidenceItem $item) => in_array($item->requirement, $givenKeys, true)));
            $names = array_column($sentBack ? $chosen : $given, 'name');

            if ($group['key'] === $identity && $selfie !== null) {
                $sentBack = $sentBack || $selfie['rejected'];
                $satisfied = $satisfied && $selfie['satisfied'];

                if ($selfie['provided'] || $selfie['rejected']) {
                    $names[] = (string) __('kyc.batch_form.selfie_title');
                }

                if ($selfieItem !== null) {
                    $held[] = $selfieItem;
                }
            }

            $allAccepted = $held !== [] && array_filter($held, fn (KycEvidenceItem $item) => ! $item->isAccepted()) === [];

            $verifications[] = [
                'key' => (string) $group['key'],
                'name' => $definition->applicantGroupName($group),
                'kind' => $definition->kindOf($group),
                'detail' => implode(' · ', $names) ?: null,
                'is_required' => (bool) $group['required'],
                'status' => match (true) {
                    $approved && $given !== [] => 'verified',
                    $sentBack => 'sent_back',
                    $satisfied && $given !== [] && $allAccepted => 'accepted',
                    $satisfied && $given !== [] => 'supplied',
                    (bool) $group['required'] => 'outstanding',
                    default => 'not_supplied',
                },
            ];
        }

        return $verifications;
    }

    /**
     * A round on a batch, as the steps it asked for — identity, business
     * documents — and whether each was given. Such a round keeps no list of
     * documents of its own: its batch version is what it asked, narrowed to
     * what staff asked for again.
     *
     * @return list<array{key: string, name: string, instructions: string|null, is_required: bool, status: string}>
     */
    protected function batchSteps(KycSubmission $submission): array
    {
        $round = new PartnerKycRound($submission, $this->store);
        $definition = $round->definition();

        if ($definition === null) {
            return [];
        }

        $result = $this->completion->evaluate($round);
        $steps = [];

        foreach ($definition->groups() as $index => $group) {
            $steps[] = [
                'key' => (string) $group['key'],
                'name' => KycRoundDefinition::localized($group, 'name'),
                'instructions' => KycRoundDefinition::localized($group, 'description') ?: null,
                'is_required' => (bool) $group['required'],
                'status' => $result->groups[$index]['satisfied']
                    ? 'supplied'
                    : ($group['required'] ? 'outstanding' : 'not_supplied'),
            ];
        }

        return $steps;
    }

    protected function daysRemaining(KycSubmission $submission): ?int
    {
        if ($submission->deadline_at === null) {
            return null;
        }

        // Floor rather than round: "1 day left" must not appear for something
        // due in twenty minutes. Negative once the deadline has passed, which
        // the caller reads alongside `is_overdue`.
        return (int) floor(
            now()->diffInHours($submission->deadline_at, absolute: false) / 24
        );
    }
}
