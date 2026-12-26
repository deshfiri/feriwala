<?php

namespace App\Domain\Package;

use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Models\Package;

/**
 * The packages side by side, one row per thing a partner compares (D136).
 *
 * Only what Banij actually allows and checks: wholesale buying, Partner
 * Selling, websites, free domain and hosting, products and logins. Each cell
 * is said in words ("2 years", "Unlimited") with a kind the page draws a tick
 * or a dash from, so nothing is read from colour alone.
 */
class PackageComparison
{
    /**
     * @param  array<int, Package>  $packages
     * @return array<int, array{key: string, label: string, cells: array<int, array{kind: string, text: string}>}>
     */
    public function rows(array $packages): array
    {
        if ($packages === []) {
            return [];
        }

        $rows = [
            'wholesale' => fn (Package $package) => $this->yesNo($package->feature(PackageFeature::WholesaleEnabled) === true),
            'partner_selling' => fn (Package $package) => $this->yesNo($package->feature(PackageFeature::PartnerSellingEnabled) === true),
            'websites' => fn (Package $package) => $this->hasWebsite($package)
                ? $this->count($package->feature(PackageFeature::WebsiteLimit))
                : $this->yesNo(false),
            'domain' => fn (Package $package) => $this->hasWebsite($package) && $package->feature(PackageFeature::DomainIncluded) === true
                ? $this->length($package->feature(PackageFeature::DomainValidityMonths))
                : $this->yesNo(false),
            'hosting' => fn (Package $package) => $this->hasWebsite($package) && $package->feature(PackageFeature::HostingIncluded) === true
                ? $this->length($package->feature(PackageFeature::HostingValidityMonths))
                : $this->yesNo(false),
            'products' => fn (Package $package) => $package->feature(PackageFeature::PartnerSellingEnabled) === true
                ? $this->count($package->feature(PackageFeature::ProductPublishLimit))
                : $this->yesNo(false),
            // The owner's own login is not a staff seat (StaffAllowance).
            'logins' => fn (Package $package) => $this->count(
                ($staff = $package->feature(PackageFeature::StaffLimit)) === null ? null : (int) $staff + 1,
            ),
        ];

        $out = [];

        foreach ($rows as $key => $cell) {
            $out[] = [
                'key' => $key,
                'label' => (string) __("package.compare.rows.{$key}"),
                'cells' => array_map($cell, $packages),
            ];
        }

        return $out;
    }

    protected function hasWebsite(Package $package): bool
    {
        return $package->feature(PackageFeature::DedicatedWebsite) === true;
    }

    /**
     * @return array{kind: string, text: string}
     */
    protected function yesNo(bool $included): array
    {
        return $included
            ? ['kind' => 'yes', 'text' => (string) __('package.compare.included')]
            : ['kind' => 'no', 'text' => (string) __('package.compare.not_included')];
    }

    /**
     * @return array{kind: string, text: string}
     */
    protected function count(bool|int|string|null $value): array
    {
        if ($value === null) {
            return ['kind' => 'unlimited', 'text' => (string) __('package.compare.unlimited')];
        }

        if ((int) $value <= 0) {
            return $this->yesNo(false);
        }

        return ['kind' => 'value', 'text' => (string) (int) $value];
    }

    /**
     * @return array{kind: string, text: string}
     */
    protected function length(bool|int|string|null $months): array
    {
        if ($months === null) {
            return ['kind' => 'value', 'text' => (string) __('package.compare.no_end')];
        }

        $months = (int) $months;

        return ['kind' => 'value', 'text' => (string) ($months % 12 === 0
            ? trans_choice('package.card.auto.years', intdiv($months, 12), ['count' => intdiv($months, 12)])
            : trans_choice('package.card.auto.months', $months, ['count' => $months]))];
    }
}
