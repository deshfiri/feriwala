<?php

namespace App\Domain\Kyc\Batch;

use App\Domain\Kyc\Enums\KycSelfieMode;
use App\Domain\Kyc\Models\KycBatchVersion;

/**
 * What a round asks for: the structure of the batch version it was opened
 * against, and nothing else (D30).
 *
 * Read-only by construction. A round never consults the live batch, the live
 * catalogue or today's settings — only this — which is what makes "editing a
 * batch does not change a round already open" a property of the code rather than
 * a promise.
 *
 * The selfie is not a requirement an administrator creates; it is a setting of
 * the batch. It appears here under a fixed requirement and slot key so evidence,
 * review and completion treat it like everything else.
 */
final class KycRoundDefinition
{
    public const SELFIE_REQUIREMENT = '__selfie';

    public const SELFIE_SLOT = 'capture';

    /** What a captured selfie may be: a still image from the camera, no PDF. */
    public const SELFIE_MIMES = ['image/jpeg', 'image/png'];

    public const SELFIE_MAX_KB = 3072;

    /**
     * @param  array<string, mixed>  $data  the published definition
     */
    public function __construct(
        public readonly array $data,
        public readonly int $batchId,
        public readonly int $version,
        // The selfie as resolved for this round's partner when it was a draft
        // (D39): their override or the platform setting. Null follows the batch.
        public readonly ?KycSelfieMode $selfieOverride = null,
    ) {}

    public static function fromVersion(KycBatchVersion $version, ?KycSelfieMode $selfieOverride = null): self
    {
        return new self($version->definition, $version->kyc_batch_id, $version->version, $selfieOverride);
    }

    /**
     * Only part of the batch: what staff asked a partner to verify again
     * (Project Owner, 2026-12-17). A group the partner chooses one option from
     * stays whole, so they may prove it with whichever they like; any other
     * group keeps only the documents asked for, and a group with none of them
     * is left out. The selfie is asked for only with identity.
     *
     * @param  list<string>  $requirements  the requirement keys asked for
     */
    public function narrowedTo(array $requirements, bool $selfie): self
    {
        $data = $this->data;
        $groups = [];

        foreach ($data['groups'] as $group) {
            $asked = array_values(array_filter(
                $group['requirements'],
                fn (array $requirement) => in_array($requirement['key'], $requirements, true),
            ));

            if ($asked === []) {
                continue;
            }

            if ($group['rule'] !== 'any') {
                $group['requirements'] = $asked;
            }

            // Asked for, so owed, even where the batch made the group optional.
            $group['required'] = true;
            $groups[] = $group;
        }

        $data['groups'] = $groups;

        return new self(
            $data,
            $this->batchId,
            $this->version,
            $selfie ? $this->selfieOverride : KycSelfieMode::Disabled,
        );
    }

    public function batchKey(): string
    {
        return $this->data['batch']['key'];
    }

    public function batchName(?string $locale = null): string
    {
        return self::localized($this->data['batch'], 'name', $locale);
    }

    public function batchDescription(?string $locale = null): ?string
    {
        $text = self::localized($this->data['batch'], 'description', $locale);

        return $text === '' ? null : $text;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function groups(): array
    {
        return $this->data['groups'];
    }

    /**
     * The identity group: the first one the applicant chooses a single
     * document from (National ID, passport or driving licence), as the form
     * and {@see KycVerificationItems} treat it. Null when no group offers a
     * choice.
     */
    public function identityGroupKey(): ?string
    {
        foreach ($this->groups() as $group) {
            if ($group['rule'] === 'any') {
                return (string) $group['key'];
            }
        }

        return null;
    }

    /**
     * A group's name as the applicant reads it. The identity group is always
     * "Identity Verification", whatever it was named when the batch was built
     * (Project Owner, 2026-12-18: "there will be no personal information
     * verification, that is identity verification"); every other group keeps
     * its own name.
     *
     * @param  array<string, mixed>  $group
     */
    public function applicantGroupName(array $group): string
    {
        return $group['key'] === $this->identityGroupKey()
            ? (string) __('kyc.batch_form.identity_step')
            : self::localized($group, 'name');
    }

    /**
     * What a group verifies, for the icon beside it. Told as its name is, never
     * from the key alone: the key keeps the name the group was first given, so
     * identity could carry the icon of some other document.
     *
     * @param  array<string, mixed>  $group
     * @return 'identity'|'business'|'other'
     */
    public function kindOf(array $group): string
    {
        if ($group['key'] === $this->identityGroupKey()) {
            return 'identity';
        }

        // In English always, so the icon is the same in either language.
        $words = str_replace('_', ' ', (string) $group['key']).' '.self::localized($group, 'name', 'en');

        return match (true) {
            preg_match('/\b(identity|nid|passport)\b/i', $words) === 1 => 'identity',
            preg_match('/\b(business|trade|company|tin|bin)\b/i', $words) === 1 => 'business',
            default => 'other',
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    public function group(string $key): ?array
    {
        foreach ($this->groups() as $group) {
            if ($group['key'] === $key) {
                return $group;
            }
        }

        return null;
    }

    /**
     * The group an option sits in.
     *
     * @return array<string, mixed>|null
     */
    public function groupOf(string $requirementKey): ?array
    {
        foreach ($this->groups() as $group) {
            foreach ($group['requirements'] as $requirement) {
                if ($requirement['key'] === $requirementKey) {
                    return $group;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function requirement(string $key): ?array
    {
        foreach ($this->groups() as $group) {
            foreach ($group['requirements'] as $requirement) {
                if ($requirement['key'] === $key) {
                    return $requirement;
                }
            }
        }

        return null;
    }

    /**
     * One slot of a requirement. The selfie answers to its own fixed keys.
     *
     * @return array<string, mixed>|null
     */
    public function slot(string $requirementKey, string $slotKey): ?array
    {
        if ($requirementKey === self::SELFIE_REQUIREMENT) {
            return $slotKey === self::SELFIE_SLOT && $this->selfieMode()->isAsked() ? $this->selfieSlot() : null;
        }

        foreach ($this->requirement($requirementKey)['slots'] ?? [] as $slot) {
            if ($slot['key'] === $slotKey) {
                return $slot;
            }
        }

        return null;
    }

    public function selfieMode(): KycSelfieMode
    {
        return $this->selfieOverride ?? KycSelfieMode::from($this->data['batch']['selfie']['mode']);
    }

    /**
     * Whether a file may stand in for a live capture. Taken from the batch; a
     * selfie the batch never asked for, turned on by an override, is a live
     * capture only.
     */
    public function selfieAllowsUpload(): bool
    {
        if (KycSelfieMode::from($this->data['batch']['selfie']['mode']) === KycSelfieMode::Disabled) {
            return false;
        }

        return (bool) $this->data['batch']['selfie']['allows_upload'];
    }

    /**
     * The selfie, shaped as a slot.
     *
     * @return array<string, mixed>
     */
    public function selfieSlot(): array
    {
        return [
            'key' => self::SELFIE_SLOT,
            'label' => __('kyc.batch.selfie_label'),
            'label_bn' => null,
            'instructions' => __('kyc.batch.selfie_instructions'),
            'instructions_bn' => null,
            'required' => $this->selfieMode() === KycSelfieMode::Required,
            'evidence' => 'image',
            'mimes' => self::SELFIE_MIMES,
            'max_kb' => self::SELFIE_MAX_KB,
            'value_label' => null,
            'value_label_bn' => null,
            'format' => 'text',
            'sensitive' => false,
            'sort' => 0,
        ];
    }

    /**
     * An item's text in the reader's language, falling back to English when the
     * Bangla is empty rather than showing a blank.
     *
     * @param  array<string, mixed>  $item
     */
    public static function localized(array $item, string $field, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        if (str_starts_with($locale, 'bn')) {
            $translated = $item[$field.'_bn'] ?? null;

            if (is_string($translated) && $translated !== '') {
                return $translated;
            }
        }

        return (string) ($item[$field] ?? '');
    }
}
