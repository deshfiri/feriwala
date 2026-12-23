<?php

namespace App\Domain\Kyc\Batch;

use App\Domain\Kyc\Enums\KycCompletionRule;

/**
 * Each verification section of a round, Identity and Business, sent and
 * reviewed on its own (Project Owner, 2026-12-23; D110).
 *
 * A section is open while the applicant fills it in, submitted once they send
 * it (and then locked to them), approved once staff approve it, and open again
 * when staff send it back. The round itself stays a draft until every
 * required section has been sent, and is approved once every required section
 * is: so everything that reads a round's status reads it as before.
 *
 * The selfie belongs to the Identity section (Project Owner, 2026-12-18).
 */
final class KycSections
{
    public const OPEN = 'open';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const APPROVED_DECISION = 'approved';

    public const SENT_BACK_DECISION = 'sent_back';

    public function __construct(
        private readonly KycCompletion $completion,
    ) {}

    /**
     * Every section of the round, in order, keyed by its group.
     *
     * @return array<string, array{key: string, name: string, required: bool, status: string, satisfied: bool, missing: list<string>, submitted_at: string|null, decision: string|null, note: string|null}>
     */
    public function of(KycRound $round): array
    {
        $definition = $round->definition();

        if ($definition === null) {
            return [];
        }

        $result = $this->completion->evaluate($round);
        $identity = $definition->identityGroupKey();
        $stored = $round->sections();
        $sections = [];

        foreach ($definition->groups() as $index => $group) {
            $state = $result->groups[$index];
            $selfie = $group['key'] === $identity ? $result->selfie : null;
            $record = $stored[$group['key']] ?? [];
            $decision = $record['decision'] ?? null;

            $sections[$group['key']] = [
                'key' => (string) $group['key'],
                'name' => $definition->applicantGroupName($group),
                'required' => (bool) $group['required'],
                'status' => match (true) {
                    $decision === self::APPROVED_DECISION => self::APPROVED,
                    ($record['submitted_at'] ?? null) !== null => self::SUBMITTED,
                    default => self::OPEN,
                },
                'satisfied' => $state['satisfied'] && ($selfie === null || $selfie['satisfied']),
                // Said within the section, so without its name in front.
                'missing' => array_values(array_map(
                    fn (string $line) => str_starts_with($line, $state['name'].' — ') ? mb_substr($line, mb_strlen($state['name'].' — ')) : $line,
                    (new KycCompletionResult([$state], $selfie))->missing(),
                )),
                'submitted_at' => $record['submitted_at'] ?? null,
                'decision' => $decision,
                'note' => $record['note'] ?? null,
            ];
        }

        return $sections;
    }

    /**
     * One section, or null when the round has no such group.
     *
     * @return array{key: string, name: string, required: bool, status: string, satisfied: bool, missing: list<string>, submitted_at: string|null, decision: string|null, note: string|null}|null
     */
    public function section(KycRound $round, string $group): ?array
    {
        return $this->of($round)[$group] ?? null;
    }

    /** The section a requirement (or the selfie) belongs to. */
    public function groupOf(KycRound $round, string $requirement): ?string
    {
        $definition = $round->definition();

        if ($definition === null) {
            return null;
        }

        if ($requirement === KycRoundDefinition::SELFIE_REQUIREMENT) {
            return $definition->identityGroupKey();
        }

        $group = $definition->groupOf($requirement);

        return $group === null ? null : (string) $group['key'];
    }

    /** Whether the applicant may still change this requirement's evidence: its section is not sent. */
    public function isOpenFor(KycRound $round, string $requirement): bool
    {
        $group = $this->groupOf($round, $requirement);

        return $group === null || ($this->of($round)[$group]['status'] ?? self::OPEN) === self::OPEN;
    }

    /** Every required section has been sent (or approved). */
    public function allSubmitted(KycRound $round): bool
    {
        $sections = $this->of($round);

        return $sections !== [] && array_filter(
            $sections,
            fn (array $section) => $section['required'] && $section['status'] === self::OPEN,
        ) === [];
    }

    /** Every required section has been approved. */
    public function allApproved(KycRound $round): bool
    {
        $sections = $this->of($round);

        return $sections !== [] && array_filter(
            $sections,
            fn (array $section) => $section['required'] && $section['status'] !== self::APPROVED,
        ) === [];
    }

    /**
     * Record a change to one section, and whether any section now waits for
     * staff.
     *
     * @param  array<string, mixed>  $change
     */
    public function record(KycRound $round, string $group, array $change): void
    {
        $sections = $round->sections();
        $sections[$group] = array_merge($sections[$group] ?? [], $change);

        $waiting = array_filter(
            $sections,
            fn (array $section) => ($section['submitted_at'] ?? null) !== null && ($section['decision'] ?? null) !== self::APPROVED_DECISION,
        ) !== [];

        $round->saveSections($sections, $waiting);
    }

    /**
     * The verification as a whole was sent back on the same round (a Vendor's
     * correction): each section holding something rejected opens again, so
     * the applicant can replace it; the others stay as they were.
     */
    public function reopenRejected(KycRound $round): void
    {
        $rejected = [];

        foreach ($round->evidence() as $item) {
            if ($item->isRejected() && ($group = $this->groupOf($round, $item->requirement)) !== null) {
                $rejected[$group] = true;
            }
        }

        foreach (array_keys($rejected) as $group) {
            $this->record($round, $group, [
                'submitted_at' => null,
                'decision' => self::SENT_BACK_DECISION,
                'decided_at' => now()->toIso8601String(),
            ]);
        }
    }

    /**
     * On a round that carried evidence over (a correction): a section whose
     * owed evidence was all accepted before needs neither sending nor
     * approving again.
     */
    public function adoptAccepted(KycRound $round): void
    {
        $definition = $round->definition();

        if ($definition === null) {
            return;
        }

        $evidence = $round->evidence();
        $selections = $round->selections();
        $result = $this->completion->evaluate($round);
        $identity = $definition->identityGroupKey();

        foreach ($definition->groups() as $index => $group) {
            if (! $result->groups[$index]['satisfied']) {
                continue;
            }

            $rule = KycCompletionRule::from($group['rule']);
            $chosen = $selections[$group['key']] ?? [];
            $owed = [];

            foreach ($group['requirements'] as $requirement) {
                $counts = $rule === KycCompletionRule::All ? $requirement['required'] : in_array($requirement['key'], $chosen, true);

                foreach ($counts ? $requirement['slots'] : [] as $slot) {
                    if ($slot['required']) {
                        $owed[] = $evidence[KycEvidenceItem::keyFor($requirement['key'], $slot['key'])] ?? null;
                    }
                }
            }

            if ($group['key'] === $identity && $definition->selfieSlot()['required'] && $definition->selfieMode()->isAsked()) {
                $owed[] = $evidence[KycEvidenceItem::keyFor(KycRoundDefinition::SELFIE_REQUIREMENT, KycRoundDefinition::SELFIE_SLOT)] ?? null;
            }

            $allAccepted = $owed !== [] && array_filter($owed, fn (?KycEvidenceItem $item) => $item === null || ! $item->isAccepted()) === [];

            if ($allAccepted) {
                $this->record($round, (string) $group['key'], [
                    'submitted_at' => now()->toIso8601String(),
                    'decision' => self::APPROVED_DECISION,
                    'decided_at' => now()->toIso8601String(),
                    'decided_by' => null,
                    'note' => null,
                ]);
            }
        }
    }
}
