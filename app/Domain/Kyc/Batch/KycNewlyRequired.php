<?php

namespace App\Domain\Kyc\Batch;

use App\Domain\Kyc\Enums\KycSelfieMode;

/**
 * What one published version of a batch requires that the version before it
 * did not (Project Owner, 2026-12-23; D114): a section made required, a
 * document in a section made required, a section added as required, or the
 * selfie made required.
 *
 * Only documents and sections count, not the details inside a document. A
 * number or date added to a document is asked for when that document is next
 * sent; it never sends every verified account back.
 */
final class KycNewlyRequired
{
    /**
     * @param  array<string, list<string>|null>  $groups  by group key: null when the
     *                                                    whole section became required,
     *                                                    else the documents in it that did
     */
    private function __construct(
        public readonly array $groups,
        public readonly bool $selfie,
    ) {}

    public static function between(KycRoundDefinition $before, KycRoundDefinition $after): self
    {
        $groups = [];

        foreach ($after->groups() as $group) {
            if (! $group['required']) {
                continue;
            }

            $key = (string) $group['key'];
            $was = $before->group($key);

            if ($was === null || ! $was['required']) {
                $groups[$key] = null;

                continue;
            }

            // A choice of one option: which options are offered does not make
            // any of them owed.
            if ($group['rule'] !== 'all') {
                continue;
            }

            $documents = [];

            foreach ($group['requirements'] as $requirement) {
                if (! $requirement['required']) {
                    continue;
                }

                $previous = null;

                foreach ($was['requirements'] as $one) {
                    if ($one['key'] === $requirement['key']) {
                        $previous = $one;
                    }
                }

                if ($previous === null || ! $previous['required']) {
                    $documents[] = (string) $requirement['key'];
                }
            }

            if ($documents !== []) {
                $groups[$key] = $documents;
            }
        }

        $selfie = $after->selfieMode() === KycSelfieMode::Required
            && $before->selfieMode() !== KycSelfieMode::Required;

        return new self($groups, $selfie);
    }

    public function isEmpty(): bool
    {
        return $this->groups === [] && ! $this->selfie;
    }
}
