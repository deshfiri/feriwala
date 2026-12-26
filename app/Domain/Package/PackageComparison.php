<?php

namespace App\Domain\Package;

use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Models\Package;

/**
 * The packages side by side, in detail (D136): everything a partner gets, and
 * everything they do not, one row each, in groups (buying, selling, website,
 * content and training, team and support, growth). The price and how long a
 * package lasts head its column on the page, as on its card.
 *
 * Every row is read from the package's own settings, so changing a package
 * changes its column and nothing is written twice. Some rows are what comes
 * with a setting, everything Banij already does for every partner who has it:
 * with Partner Selling, setting their own price, cash on delivery and online
 * payment, taking orders themselves, fake order protection and profit to the
 * wallet; with a website, discount coupons, ad tracking and order updates to
 * customers. The training videos are every partner's, whatever their package. Each cell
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
            'buying' => [
                'wholesale' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::WholesaleEnabled)),
                'wholesale_prices' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::WholesaleEnabled)),
            ],
            'selling' => [
                'partner_selling' => fn (Package $package) => $this->yesNo($sells($package)),
                'no_stock' => fn (Package $package) => $this->yesNo($sells($package)),
                'delivery' => fn (Package $package) => $this->yesNo($sells($package)),
                'products' => fn (Package $package) => $sells($package)
                    ? $this->count($package->feature(PackageFeature::ProductPublishLimit))
                    : $this->yesNo(false),
                'own_price' => fn (Package $package) => $this->yesNo($sells($package)),
                'payments' => fn (Package $package) => $this->yesNo($sells($package)),
                'take_orders' => fn (Package $package) => $this->yesNo($sells($package)),
                'fraud_protection' => fn (Package $package) => $this->yesNo($sells($package)),
                'wallet' => fn (Package $package) => $this->yesNo($sells($package)),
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
                'coupons' => fn (Package $package) => $this->yesNo($this->hasWebsite($package)),
                'ad_tracking' => fn (Package $package) => $this->yesNo($this->hasWebsite($package)),
                'customer_updates' => fn (Package $package) => $this->yesNo($this->hasWebsite($package)),
            ],
            'content' => [
                'content_library' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::ContentLibrary)),
                // The Learning Center is every partner's, whatever their package.
                'training' => fn (Package $package) => $this->yesNo(true),
            ],
            'support' => [
                // Staff logins: the owner's own is not counted (StaffAllowance).
                'logins' => fn (Package $package) => $this->count($package->feature(PackageFeature::StaffLimit)),
                'premium_support' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::PremiumSupport)),
                'one_to_one_support' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::OneToOneSupport)),
                'dedicated_consultant' => fn (Package $package) => $this->yesNo($on($package, PackageFeature::DedicatedConsultant)),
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
