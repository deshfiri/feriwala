<?php

namespace App\Domain\Kyc\Batch;

use App\Domain\Kyc\Enums\KycSelfieMode;
use App\Domain\Kyc\Exceptions\InvalidKycRequestItems;

/**
 * What staff can ask a partner to verify again, read off a batch (Project
 * Owner, 2026-12-17).
 *
 * Not documents, verifications. A group the partner chooses one option from —
 * National ID, passport or driving licence — is one thing: *identity*, which
 * they prove with whichever document they like, and with the selfie when the
 * batch asks for one. Every other document stands on its own: the trade
 * licence, the proof of address, the TIN, the BIN.
 *
 * Asking for some of them narrows the round to just those (see
 * {@see KycRoundDefinition::narrowedTo()}); asking for all of them is asking for
 * the whole batch.
 */
final class KycVerificationItems
{
    private const GROUP = 'group:';

    private const REQUIREMENT = 'requirement:';

    private const SELFIE = 'selfie';

    /**
     * @return list<array{key: string, name: string, detail: string|null}>
     */
    public function forDefinition(KycRoundDefinition $definition): array
    {
        return array_map(
            fn (array $item) => ['key' => $item['key'], 'name' => $item['name'], 'detail' => $item['detail']],
            $this->items($definition),
        );
    }

    /**
     * The requirements and the selfie a choice of items stands for.
     *
     * @param  list<string>  $keys
     * @return array{requirements: list<string>, selfie: bool}
     *
     * @throws InvalidKycRequestItems for an empty choice or one this batch does not offer
     */
    public function resolve(KycRoundDefinition $definition, array $keys): array
    {
        $keys = array_values(array_unique($keys));

        if ($keys === []) {
            throw new InvalidKycRequestItems($this->text('account.kyc_update.items_empty'));
        }

        $offered = [];

        foreach ($this->items($definition) as $item) {
            $offered[$item['key']] = $item;
        }

        $requirements = [];
        $selfie = false;

        foreach ($keys as $key) {
            $item = $offered[$key] ?? throw new InvalidKycRequestItems($this->text('account.kyc_update.items_unknown'));

            $requirements = [...$requirements, ...$item['requirements']];
            $selfie = $selfie || $item['selfie'];
        }

        return ['requirements' => array_values(array_unique($requirements)), 'selfie' => $selfie];
    }

    /**
     * @return list<array{key: string, name: string, detail: string|null, requirements: list<string>, selfie: bool}>
     */
    private function items(KycRoundDefinition $definition): array
    {
        $groups = $definition->groups();
        $asksSelfie = $definition->selfieMode() !== KycSelfieMode::Disabled;

        // The identity group: the first one the partner chooses a single option
        // from, as the form treats it. The selfie belongs with it.
        $identity = null;

        foreach ($groups as $group) {
            if ($group['rule'] === 'any') {
                $identity = $group['key'];

                break;
            }
        }

        $items = [];

        foreach ($groups as $group) {
            if ($group['rule'] === 'any') {
                $options = array_values(array_map(
                    fn (array $requirement) => KycRoundDefinition::localized($requirement, 'name'),
                    $group['requirements'],
                ));
                $withSelfie = $asksSelfie && $group['key'] === $identity;

                $items[] = [
                    'key' => self::GROUP.$group['key'],
                    'name' => KycRoundDefinition::localized($group, 'name'),
                    'detail' => $this->text(
                        $withSelfie ? 'account.kyc_update.item_choice_selfie' : 'account.kyc_update.item_choice',
                        ['options' => $this->either($options)],
                    ),
                    'requirements' => array_values(array_map(fn (array $requirement) => $requirement['key'], $group['requirements'])),
                    'selfie' => $withSelfie,
                ];

                continue;
            }

            foreach ($group['requirements'] as $requirement) {
                $items[] = [
                    'key' => self::REQUIREMENT.$requirement['key'],
                    'name' => KycRoundDefinition::localized($requirement, 'name'),
                    'detail' => KycRoundDefinition::localized($group, 'name') ?: null,
                    'requirements' => [$requirement['key']],
                    'selfie' => false,
                ];
            }
        }

        // A selfie with no identity group to travel with is asked for on its own.
        if ($asksSelfie && $identity === null) {
            $items[] = [
                'key' => self::SELFIE,
                'name' => $this->text('kyc.batch.selfie_label'),
                'detail' => null,
                'requirements' => [],
                'selfie' => true,
            ];
        }

        return $items;
    }

    /**
     * "National ID, Passport or Driving Licence".
     *
     * @param  list<string>  $names
     */
    private function either(array $names): string
    {
        if (count($names) <= 1) {
            return $names[0] ?? '';
        }

        $last = array_pop($names);

        return $this->text('account.kyc_update.item_or', ['list' => implode(', ', $names), 'last' => $last]);
    }

    /**
     * A line of text in the reader's language. A key that resolves to a group
     * of lines rather than one is a mistake in the language file: the key is
     * shown, as Laravel shows a missing one.
     *
     * @param  array<string, string>  $replace
     */
    private function text(string $key, array $replace = []): string
    {
        $line = __($key, $replace);

        return is_string($line) ? $line : $key;
    }
}
