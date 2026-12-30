<?php

namespace App\Domain\Account\Data;

/**
 * Onboarding step 6 (D39): only what is needed to establish the online store.
 *
 * A null business mobile or email means "use my own". A null address leaves the
 * one on record as it stands, unless it is to be removed. The domain is not
 * asked of the partner any more (D150): null leaves it as it stands, and one an
 * older app or Banij gives is a preference, never bought automatically (D9).
 */
final readonly class BusinessSetup
{
    /**
     * @param  array{division_id: int, district_id: int, upazila_id: int|null, union_id: int|null, area_id?: int|null, detailed_address: string, postcode: string|null}|null  $address
     */
    public function __construct(
        public string $businessName,
        public ?string $businessMobile,
        public ?string $businessEmail,
        public ?array $address,
        public ?string $domainName = null,
        public ?string $domainExtension = null,
        public bool $removeAddress = false,
    ) {}
}
