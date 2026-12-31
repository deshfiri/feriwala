<?php

namespace App\Domain\Package\Data;

use App\Domain\Package\Actions\ManagePackageOffer;
use Carbon\CarbonImmutable;

/**
 * What the discount form asked for (D156). {@see ManagePackageOffer} decides
 * whether it may be saved.
 */
final readonly class PackageOfferInput
{
    public function __construct(
        /** For a new partner's first package; null when it is not for them. */
        public ?PackageDiscount $registration = null,
        /** For a partner moving up, off the difference; null when it is not for them. */
        public ?PackageDiscount $upgrade = null,
        /** Null starts it now; an offer already running keeps its own start. */
        public ?CarbonImmutable $startsAt = null,
        /** Null runs it until someone ends it. */
        public ?CarbonImmutable $endsAt = null,
    ) {}
}
