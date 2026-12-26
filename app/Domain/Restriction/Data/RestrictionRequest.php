<?php

namespace App\Domain\Restriction\Data;

use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Enums\RestrictionLength;
use App\Domain\Restriction\Exceptions\RestrictionRefused;
use Carbon\CarbonImmutable;

/**
 * One feature staff chose to restrict, and for how long (D137).
 */
final readonly class RestrictionRequest
{
    public function __construct(
        public RestrictedFeature $feature,
        public RestrictionLength $length,
        public ?CarbonImmutable $customEnd = null,
    ) {}

    /**
     * When it ends, counted from `$from`; null until removed.
     *
     * @throws RestrictionRefused when a custom end is missing or not in the future
     */
    public function endsAt(CarbonImmutable $from, string $field): ?CarbonImmutable
    {
        if ($this->length === RestrictionLength::Custom && $this->customEnd === null) {
            throw RestrictionRefused::endMissing($field);
        }

        $endsAt = $this->length->endsAt($from, $this->customEnd);

        if ($endsAt !== null && $endsAt->lessThanOrEqualTo($from)) {
            throw RestrictionRefused::endInPast($field);
        }

        return $endsAt;
    }
}
