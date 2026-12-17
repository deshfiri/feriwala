<?php

namespace App\Domain\Kyc\Queries;

use App\Support\Localization\InternationalMobile;

/**
 * Every country, for "which country issued this document?" (D39): on the
 * applicant's KYC page and on staff's Manage KYC alike, so the two offer the
 * same list and accept the same codes.
 */
final class IssuingCountries
{
    public function __construct(private readonly InternationalMobile $countries) {}

    /**
     * @return list<array{value: string, label: string}>
     */
    public function options(): array
    {
        return array_values(array_map(
            fn (array $option) => ['value' => $option['value'], 'label' => preg_replace('/ \(\+\d+\)$/', '', $option['label']) ?? $option['label']],
            $this->countries->options(),
        ));
    }

    /**
     * The codes a choice may take.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        return array_keys($this->countries->codes());
    }
}
