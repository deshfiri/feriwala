<?php

namespace App\Domain\Kyc\Batch;

use App\Domain\Kyc\Enums\KycCompletionRule;
use App\Domain\Kyc\Enums\KycValueFormat;
use Carbon\CarbonImmutable;

/**
 * A round as its screen needs it: the batch, its groups, each option and slot
 * with what is already on it, and how far along the applicant is (D30).
 *
 * The same payload serves the Partner form and the Supplier form, because both
 * are the same batch engine over different tables. It carries counts, names,
 * sizes and masked values — never a storage path, a checksum, or a typed value
 * in full — and every word is in the reader's language.
 */
final class KycRoundPresenter
{
    public function __construct(
        private readonly KycCompletion $completion,
        private readonly KycSections $sections,
    ) {}

    /**
     * @param  KycRound|null  $sentBackFrom  the round a reviewer sent back, when
     *                                       this one corrects it: what was sent
     *                                       back there, and why, is shown here
     * @return array<string, mixed>|null null for a round that keeps the earlier flow
     */
    public function present(KycRound $round, ?KycRound $sentBackFrom = null): ?array
    {
        $definition = $round->definition();

        if ($definition === null) {
            return null;
        }

        $evidence = $round->evidence();
        $sentBack = $sentBackFrom === null ? [] : $this->sentBack($sentBackFrom);
        $result = $this->completion->evaluate($round);
        $sections = $this->sections->of($round);
        $groups = [];

        foreach ($definition->groups() as $index => $group) {
            $state = $result->groups[$index];
            $rule = KycCompletionRule::from($group['rule']);
            $options = [];

            foreach ($group['requirements'] as $position => $requirement) {
                $option = $state['options'][$position];

                // What this option holds right now, and whether it can still be
                // walked away from. An option with accepted evidence is locked
                // (whatever the round), and so is one that has been sent and not
                // sent back — switching away would discard evidence behind a
                // decision. Only an unsent draft can be thrown out.
                $held = array_filter($evidence, fn (KycEvidenceItem $item) => $item->requirement === $requirement['key']);
                $accepted = array_filter($held, fn (KycEvidenceItem $item) => $item->isAccepted());
                $standing = array_filter($held, fn (KycEvidenceItem $item) => ! $item->isRejected());

                $options[] = [
                    'key' => $requirement['key'],
                    // The same value, under the name the app sends it as.
                    'document_type' => $requirement['key'],
                    'name' => KycRoundDefinition::localized($requirement, 'name'),
                    'instructions' => KycRoundDefinition::localized($requirement, 'instructions') ?: null,
                    'required' => $requirement['required'],
                    'chosen' => $option['chosen'],
                    'complete' => $option['complete'],
                    'provided' => $option['provided'],
                    'total' => $option['total'],
                    'has_draft' => $round->isEditable() && $held !== [],
                    'locked' => $accepted !== [] || ($round->hasBeenSubmitted() && $standing !== []),
                    // Sent back by the reviewer last time, with their words: the
                    // whole document is asked for again.
                    'sent_back' => array_key_exists($requirement['key'], $sentBack),
                    'sent_back_note' => $sentBack[$requirement['key']] ?? null,
                    'slots' => array_map(
                        fn (array $slot) => $this->slot($slot, $evidence[KycEvidenceItem::keyFor($requirement['key'], $slot['key'])] ?? null),
                        $requirement['slots'],
                    ),
                ];
            }

            $groups[] = [
                'key' => $group['key'],
                'name' => $definition->applicantGroupName($group),
                'kind' => $definition->kindOf($group),
                'description' => KycRoundDefinition::localized($group, 'description') ?: null,
                // The dropdown's label, when staff named it; the form has a default.
                'selector_label' => KycRoundDefinition::localized($group, 'selector_label') ?: null,
                // The options in use: the one chosen (any one), those chosen (at
                // least N), or all of them (all required).
                'selected' => array_values(array_map(
                    fn (array $option) => $option['key'],
                    array_filter($options, fn (array $option) => $option['chosen']),
                )),
                'rule' => $rule->value,
                // The instruction in words: "Provide any one", "Provide any 2 of 3".
                'choose' => $rule->choosesBetweenOptions(),
                'minimum' => $state['needed'],
                'required' => $group['required'],
                'needed' => $state['needed'],
                'done' => $state['done'],
                'offered' => $state['offered'],
                'satisfied' => $state['satisfied'],
                // Not started / in progress / complete, from what the group holds.
                'status' => $this->groupStatus($state['satisfied'], $options),
                // On a correction: something here was sent back, or nothing was
                // and what it holds carried over, so there is nothing to change.
                'sent_back' => array_filter($options, fn (array $option) => $option['sent_back']) !== [],
                'kept' => $sentBackFrom !== null
                    && $state['satisfied']
                    && array_filter($options, fn (array $option) => $option['sent_back']) === [],
                'options' => $options,
                // Sent and reviewed on its own (D110): open while the applicant
                // fills it in, submitted once sent, approved once staff approve.
                'section' => $this->section($round, $sections[$group['key']] ?? null),
            ];
        }

        return [
            'name' => $definition->batchName(),
            'description' => $definition->batchDescription(),
            'version' => $definition->version,
            'editable' => $round->isEditable(),
            'groups' => $groups,
            'selfie' => $this->selfie($definition, $result->selfie, $evidence, $sentBack, $sentBackFrom !== null),
            'complete' => $result->isComplete(),
            'missing' => $result->missing(),
        ];
    }

    /**
     * What the reviewer sent back on a round, by document: the note they wrote
     * (the notes, if each side has its own), or null when they wrote none.
     *
     * @return array<string, string|null>
     */
    private function sentBack(KycRound $round): array
    {
        $notes = [];

        foreach ($round->evidence() as $item) {
            if (! $item->isRejected()) {
                continue;
            }

            $notes[$item->requirement] ??= [];

            if ($item->note !== null && trim($item->note) !== '') {
                $notes[$item->requirement][] = trim($item->note);
            }
        }

        return array_map(
            fn (array $said) => $said === [] ? null : implode(' · ', array_unique($said)),
            $notes,
        );
    }

    /**
     * Where one section stands, and whether the applicant can still change it.
     *
     * @param  array<string, mixed>|null  $section
     * @return array{status: string, editable: bool, submitted_at: string|null, sent_back: bool, note: string|null, missing: list<string>}
     */
    private function section(KycRound $round, ?array $section): array
    {
        $status = $section['status'] ?? KycSections::OPEN;

        return [
            'status' => $status,
            'editable' => $round->isEditable() && $status === KycSections::OPEN,
            'submitted_at' => $section['submitted_at'] ?? null,
            // Staff sent this section back while the rest was still being filled in.
            'sent_back' => ($section['decision'] ?? null) === KycSections::SENT_BACK_DECISION,
            'note' => $section['note'] ?? null,
            // What it still needs before it can be sent.
            'missing' => $section['missing'] ?? [],
        ];
    }

    /**
     * A group with nothing in it is "not started" even when an optional group
     * is technically satisfied; one holding something is "in progress" until the
     * server says it is satisfied.
     *
     * @param  array<int, array<string, mixed>>  $options
     */
    private function groupStatus(bool $satisfied, array $options): string
    {
        $provided = array_sum(array_map(fn (array $option) => $option['provided'], $options));

        if ($provided === 0) {
            return 'not_started';
        }

        return $satisfied ? 'complete' : 'in_progress';
    }

    /**
     * @param  array<string, mixed>  $slot
     * @return array<string, mixed>
     */
    private function slot(array $slot, ?KycEvidenceItem $item): array
    {
        return [
            'key' => $slot['key'],
            'label' => KycRoundDefinition::localized($slot, 'label'),
            'instructions' => KycRoundDefinition::localized($slot, 'instructions') ?: null,
            'required' => $slot['required'],
            'evidence' => $slot['evidence'],
            'mimes' => $slot['mimes'],
            'max_kb' => $slot['max_kb'],
            'value_label' => KycRoundDefinition::localized($slot, 'value_label') ?: null,
            'format' => KycValueFormat::of($slot)->value,
            'sensitive' => $slot['sensitive'],
            'current' => $this->current($slot, $item),
        ];
    }

    /**
     * What the slot holds. A date answer that is not marked sensitive reads as
     * the date ("25 Mar 1990"), not as a masked string (D106).
     *
     * @param  array<string, mixed>  $slot
     * @return array<string, mixed>|null
     */
    private function current(array $slot, ?KycEvidenceItem $item): ?array
    {
        if ($item === null) {
            return null;
        }

        $current = $item->toArray();

        if (KycValueFormat::of($slot) === KycValueFormat::Date && ! $slot['sensitive'] && $item->storedDate !== null) {
            $current['value_preview'] = CarbonImmutable::createFromFormat('!Y-m-d', $item->storedDate)?->translatedFormat('j M Y');
            // The date itself, so the date box opens on it.
            $current['date'] = $item->storedDate;
        }

        return $current;
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @param  array<string, KycEvidenceItem>  $evidence
     * @param  array<string, string|null>  $sentBack
     * @return array<string, mixed>|null
     */
    private function selfie(KycRoundDefinition $definition, ?array $state, array $evidence, array $sentBack, bool $correcting): ?array
    {
        if ($state === null) {
            return null;
        }

        $item = $evidence[KycEvidenceItem::keyFor(KycRoundDefinition::SELFIE_REQUIREMENT, KycRoundDefinition::SELFIE_SLOT)] ?? null;
        $wasSentBack = array_key_exists(KycRoundDefinition::SELFIE_REQUIREMENT, $sentBack);

        return [
            'sent_back' => $wasSentBack,
            'sent_back_note' => $sentBack[KycRoundDefinition::SELFIE_REQUIREMENT] ?? null,
            'kept' => $correcting && ! $wasSentBack && $item !== null,
            'mode' => $state['mode'],
            'required' => $state['required'],
            'satisfied' => $state['satisfied'],
            'allows_upload' => $definition->selfieAllowsUpload(),
            'requirement' => KycRoundDefinition::SELFIE_REQUIREMENT,
            'slot' => $this->slot($definition->selfieSlot(), $item),
        ];
    }
}
