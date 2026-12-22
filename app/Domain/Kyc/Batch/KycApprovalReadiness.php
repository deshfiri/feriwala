<?php

namespace App\Domain\Kyc\Batch;

use App\Domain\Kyc\Enums\KycCompletionRule;

/**
 * Whether a round on a batch may be approved, and what a correction request
 * should say (D30).
 *
 * Approval needs two things at once: every required group is satisfied
 * ({@see KycCompletion}, where rejected evidence counts as missing), and every
 * piece of evidence that satisfies one has been looked at and accepted. A round
 * whose files were never opened is not a round that has been verified, however
 * complete it looks.
 *
 * Evidence an applicant gave beyond what was owed — an optional slot, an option
 * of an "any one" group they did not choose — does not block approval.
 */
final class KycApprovalReadiness
{
    public function __construct(
        private readonly KycCompletion $completion,
    ) {}

    /**
     * What stands between this round and approval; empty when it may be approved.
     * A round with no batch has no rules here, so nothing blocks it.
     *
     * @return array<int, string>
     */
    public function problems(KycRound $round, ?string $onlySection = null): array
    {
        $definition = $round->definition();

        if ($definition === null) {
            return [];
        }

        $result = $this->completion->evaluate($round);
        $identity = $definition->identityGroupKey();
        // One section on its own (D110): only what it owes, the selfie with Identity.
        $problems = $onlySection === null
            ? $result->missing()
            : (new KycCompletionResult(
                array_values(array_filter($result->groups, fn (array $group) => $group['key'] === $onlySection)),
                $onlySection === $identity ? $result->selfie : null,
            ))->missing();

        // Unreviewed evidence counts only where it is owed.
        $evidence = $round->evidence();
        $selections = $round->selections();

        foreach ($definition->groups() as $group) {
            if ($onlySection !== null && $group['key'] !== $onlySection) {
                continue;
            }

            $rule = KycCompletionRule::from($group['rule']);
            $chosen = $selections[$group['key']] ?? [];

            foreach ($group['requirements'] as $requirement) {
                $counts = $rule === KycCompletionRule::All
                    ? $requirement['required']
                    : in_array($requirement['key'], $chosen, true);

                if (! $counts) {
                    continue;
                }

                foreach ($requirement['slots'] as $slot) {
                    $item = $evidence[KycEvidenceItem::keyFor($requirement['key'], $slot['key'])] ?? null;

                    if ($slot['required'] && $item !== null && ! $item->isAccepted() && ! $item->isRejected()) {
                        $problems[] = __('kyc.review.not_reviewed', [
                            'item' => $definition->applicantGroupName($group).' — '
                                .KycRoundDefinition::localized($requirement, 'name').': '
                                .KycRoundDefinition::localized($slot, 'label'),
                        ]);
                    }
                }
            }
        }

        $selfie = $evidence[KycEvidenceItem::keyFor(KycRoundDefinition::SELFIE_REQUIREMENT, KycRoundDefinition::SELFIE_SLOT)] ?? null;

        // Like any optional item, an optional selfie never holds approval up
        // (Project Owner, 2026-12-23: only what is required decides).
        if ($selfie !== null && ($onlySection === null || $onlySection === $identity) && $definition->selfieSlot()['required'] && ! $selfie->isAccepted() && ! $selfie->isRejected()) {
            $problems[] = __('kyc.review.not_reviewed', ['item' => $this->selfieLabel($definition)]);
        }

        return array_values(array_unique($problems));
    }

    /**
     * Every document currently sent back, as the instruction the applicant will
     * read: "Identity — National ID: the photo is blurred". One line for the
     * document, not one per side: it is asked for again as a whole (Project
     * Owner, 2026-12-17). A side is named only when the others still stand.
     *
     * @return array<int, string>
     */
    public function corrections(KycRound $round, ?string $onlySection = null): array
    {
        $definition = $round->definition();

        if ($definition === null) {
            return [];
        }

        $byDocument = [];
        $identity = $definition->identityGroupKey();

        foreach ($round->evidence() as $item) {
            // One section on its own (D110): only its documents, the selfie with Identity.
            $section = $item->requirement === KycRoundDefinition::SELFIE_REQUIREMENT
                ? $identity
                : ($definition->groupOf($item->requirement)['key'] ?? null);

            if ($onlySection !== null && $section !== $onlySection) {
                continue;
            }

            $byDocument[$item->requirement][] = $item;
        }

        $lines = [];

        foreach ($byDocument as $items) {
            $rejected = array_values(array_filter($items, fn (KycEvidenceItem $item) => $item->isRejected()));

            if ($rejected === []) {
                continue;
            }

            $notes = array_values(array_unique(array_filter(array_map(
                fn (KycEvidenceItem $item) => $item->note === null ? null : trim($item->note),
                $rejected,
            ))));

            $wholeDocument = count($rejected) === count($items);
            $where = $this->describe($definition, $rejected[0], withSlot: ! $wholeDocument);

            if (! $wholeDocument && count($rejected) > 1) {
                // Some sides, not all: each named, so the applicant knows which.
                foreach ($rejected as $item) {
                    $line = $this->describe($definition, $item);
                    $lines[] = $item->note === null || trim($item->note) === '' ? $line : $line.': '.trim($item->note);
                }

                continue;
            }

            $lines[] = $notes === [] ? $where : $where.': '.implode(' · ', $notes);
        }

        return $lines;
    }

    /**
     * The selfie is part of identity verification (Project Owner, 2026-12-18):
     * named under the identity group, as every document is under its own.
     */
    private function selfieLabel(KycRoundDefinition $definition): string
    {
        $identity = $definition->identityGroupKey();
        $group = $identity === null ? null : $definition->group($identity);

        return implode(' — ', array_filter([
            $group === null ? null : $definition->applicantGroupName($group),
            (string) __('kyc.batch.selfie_label'),
        ]));
    }

    private function describe(KycRoundDefinition $definition, KycEvidenceItem $item, bool $withSlot = true): string
    {
        if ($item->requirement === KycRoundDefinition::SELFIE_REQUIREMENT) {
            return $this->selfieLabel($definition);
        }

        $group = $definition->groupOf($item->requirement);
        $requirement = $definition->requirement($item->requirement);
        $slot = $definition->slot($item->requirement, $item->slot);

        return implode(' — ', array_filter([
            $group === null ? null : $definition->applicantGroupName($group),
            $requirement === null ? null : KycRoundDefinition::localized($requirement, 'name'),
            $slot === null || ! $withSlot ? null : KycRoundDefinition::localized($slot, 'label'),
        ]));
    }
}
