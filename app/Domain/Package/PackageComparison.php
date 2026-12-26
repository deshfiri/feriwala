<?php

namespace App\Domain\Package;

use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Models\Package;

/**
 * The packages side by side, in detail (D136): everything a partner gets, and
 * everything they do not, one row each, in groups (price, buying, selling,
 * website, content and training, team and support, growth).
 *
 * Every row is read from the package's own settings, so changing a package
 * changes its column and nothing is written twice. The one exception is the
 * training videos, which every partner has whatever their package. Each cell
 * is said in words ("2 years", "Unlimited", "Not included") with a kind the
 * page draws a tick or a dash from, so nothing is read from colour alone.
 */
class PackageComparison
{
    /**
     * @param  array<int, Package>  $packages
     * @return array<int, array{key: string, group: string, group_label: string, label: string, cells: array<int, array{kind: string, text: string}>}>
     */
    public function rows(array $packages): array
    {
        if ($packages === []) {
            return [];
        }

        $on = fn (Package $package, PackageFeature $feature) => $package->feature($feature) === true;
        $sells = fn (Package $package) => $on($package, PackageFeature::PartnerSellingEnabled);

        $groups = [
            'price' => [
                'price' => fn (Package $package) => ['kind' => 'value', 'text' => $this->price($package)],
                'lasts' => fn (Package $package) => ['kind' => 'value', 'text' => $package->validity_days === null
                    ? (string) __('package.compare.lifetime')
                    : trans_choice('package.compare.days', $package->validity_days, ['count' => $package->validity_days])],
            ],
            'buying' => [
                'wholesale' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::WholesaleEnabled)),
            ],
            'selling' => [
                'partner_selling' => fn (Package $package) => $this->yesNo($sells($package)),
                'delivery' => fn (Package $package) => $this->yesNo($sells($package)),
                'products' => fn (Package $package) => $sells($package)
                    ? $this->count($package->feature(PackageFeature::ProductPublishLimit))
                    : $this->yesNo(false),
            ],
            'website' => [
                'website_setup' => fn (Package $package) => $this->yesNo($this->hasWebsite($package)),
                'websites' => fn (Package $package) => $this->hasWebsite($package)
                    ? $this->count($package->feature(PackageFeature::WebsiteLimit))
                    : $this->yesNo(false),
                'domain' => fn (Package $package) => $this->hasWebsite($package) && $on($package, PackageFeature::DomainIncluded)
                    ? $this->length($package->feature(PackageFeature::DomainValidityMonths))
                    : $this->yesNo(false),
                'hosting' => fn (Package $package) => $this->hasWebsite($package) && $on($package, PackageFeature::HostingIncluded)
                    ? $this->length($package->feature(PackageFeature::HostingValidityMonths))
                    : $this->yesNo(false),
            ],
            'content' => [
                'content_library' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::ContentLibrary)),
                // The Learning Center is every partner's, whatever their package.
                'training' => fn (Package $package) => $this->yesNo(true),
            ],
            'support' => [
                // The owner's own login is not a staff seat (StaffAllowance).
                'logins' => fn (Package $package) => $this->count(
                    ($staff = $package->feature(PackageFeature::StaffLimit)) === null ? null : (int) $staff + 1,
                ),
                'premium_support' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::PremiumSupport)),
                'one_to_one_support' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::OneToOneSupport)),
                'dedicated_manager' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::DedicatedManager)),
            ],
            'growth' => [
                'ad_budget' => fn (Package $package) => (int) $package->feature(PackageFeature::AdBudgetUsd) > 0
                    ? ['kind' => 'value', 'text' => self::dollars((int) $package->feature(PackageFeature::AdBudgetUsd))]
                    : $this->yesNo(false),
            ],
        ];

        $out = [];

        foreach ($groups as $group => $rows) {
            foreach ($rows as $key => $cell) {
                $out[] = [
                    'key' => $key,
                    'group' => $group,
                    'group_label' => (string) __("package.compare.groups.{$group}"),
                    'label' => (string) __("package.compare.rows.{$key}"),
                    'cells' => array_map($cell, $packages),
                ];
            }
        }

        return $out;
    }

    /**
     * Whole US dollars with their thousands marked: "$200", "$1,500".
     */
    public static function dollars(int $whole): string
    {
        return '$'.strrev(implode(',', str_split(strrev((string) $whole), 3)));
    }

    /**
     * The one-time price as a card shows it: "৳49,500", paisa only when there are any.
     */
    protected function price(Package $package): string
    {
        $text = $package->fee->format();

        return str_ends_with($text, '.00') ? substr($text, 0, -3) : $text;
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
