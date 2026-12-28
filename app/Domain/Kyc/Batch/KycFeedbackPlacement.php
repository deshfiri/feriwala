<?php

namespace App\Domain\Kyc\Batch;

/**
 * Puts what a reviewer wrote to the applicant on the verification it is about
 * (Project Owner, 2026-12-28: "within the verification", never in the open).
 *
 * A message holds a line per document sent back, opening with the
 * verification's name ("Identity Verification — Live selfie: …", see
 * KycApprovalReadiness::corrections), in the language of whoever reviewed. A
 * line that names none belongs to the verification above it, or, where only
 * one could be meant, to that one. The rest is about the whole round: it goes
 * to every verification sent back, or to the first when none was.
 */
class KycFeedbackPlacement
{
    /**
     * @param  array<int|string, bool>  $verifications  each verification's key, and whether it was sent back
     * @param  list<string>  $messages
     * @return array<int|string, list<string>>
     */
    public function place(?KycRoundDefinition $definition, array $verifications, array $messages): array
    {
        $prefixes = $this->prefixes($definition);
        $keys = array_keys($verifications);
        $sentBack = array_keys(array_filter($verifications));

        $only = match (true) {
            count($keys) === 1 => $keys[0],
            count($sentBack) === 1 => $sentBack[0],
            default => null,
        };

        $placed = array_fill_keys($keys, []);
        $general = [];

        foreach ($messages as $message) {
            $at = $only;

            foreach (preg_split('/\R/u', $message) ?: [] as $line) {
                $line = trim($line);

                foreach ($prefixes as [$prefix, $key]) {
                    if (array_key_exists($key, $placed) && str_starts_with($line, $prefix)) {
                        $at = $key;
                        $line = trim(substr($line, strlen($prefix)));

                        break;
                    }
                }

                if ($line === '') {
                    continue;
                }

                if ($at === null) {
                    $general[] = $line;
                } else {
                    $placed[$at][] = $line;
                }
            }
        }

        foreach ($sentBack !== [] ? $sentBack : array_slice($keys, 0, 1) as $key) {
            $placed[$key] = [...$general, ...$placed[$key]];
        }

        return array_map(fn (array $lines) => array_values(array_unique($lines)), $placed);
    }

    /**
     * What each group of the form still has to say: a line the group already
     * shows beside its document is not said twice.
     *
     * @param  array<string, mixed>|null  $batch  the form, as KycRoundPresenter gives it
     * @return array<int|string, list<string>>
     */
    public function forForm(?KycRoundDefinition $definition, ?array $batch, ?string $message): array
    {
        if ($definition === null || $batch === null || blank($message)) {
            return [];
        }

        $sentBack = [];
        $said = [];

        foreach ($batch['groups'] as $group) {
            $selfie = $group['key'] === $definition->identityGroupKey() ? $batch['selfie'] : null;
            $slots = array_merge(...array_column($group['options'], 'slots'), ...($selfie === null ? [] : [[$selfie['slot']]]));
            $verdicts = array_filter(array_column($slots, 'current'));

            $sentBack[$group['key']] = $group['sent_back']
                || $group['section']['sent_back']
                || ($selfie['sent_back'] ?? false)
                || in_array('rejected', array_column($verdicts, 'verdict'), true);

            $notes = [
                // Sent back without a word: its name alone says nothing more.
                ...array_map(
                    fn (array $option) => $option['sent_back_note'] ?? ($option['sent_back'] ? $option['name'] : null),
                    $group['options'],
                ),
                ...array_column($verdicts, 'note'),
                $selfie['sent_back_note'] ?? null,
            ];

            // A note may run over several lines, as the message is read.
            $said[$group['key']] = array_filter(array_map(trim(...), preg_split('/\R/u', implode("\n", array_filter($notes))) ?: []));
        }

        $placed = $this->place($definition, $sentBack, [$message]);

        foreach ($batch['groups'] as $group) {
            $key = $group['key'];

            $placed[$key] = array_values(array_filter($placed[$key], function (string $line) use ($said, $key, $group) {
                foreach ($said[$key] as $note) {
                    if (str_ends_with($line, $note)) {
                        return false;
                    }
                }

                return ! str_contains((string) $group['section']['note'], $line);
            }));
        }

        return array_filter($placed);
    }

    /**
     * How a line about each verification opens, in either language.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function prefixes(?KycRoundDefinition $definition): array
    {
        if ($definition === null) {
            return [];
        }

        $prefixes = [];

        foreach ($definition->groups() as $group) {
            foreach (['en', 'bn'] as $locale) {
                $name = $group['key'] === $definition->identityGroupKey()
                    ? (string) __('kyc.batch_form.identity_step', [], $locale)
                    : KycRoundDefinition::localized($group, 'name', $locale);

                if ($name !== '') {
                    $prefixes[] = [$name.' — ', (string) $group['key']];
                }
            }
        }

        return $prefixes;
    }
}
