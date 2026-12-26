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

        return $this->build(array_map(
            fn (Package $package) => fn (PackageFeature $feature) => $package->feature($feature),
            $packages,
        ));
    }

    /**
     * What one set of settings includes (D136), in the comparison's groups:
     * only the rows it has, each with its figure where it has one, in short
     * words (owner, 2026-12-26: "simple, short"), without the rows that only
     * say a core service again. For Your package, read from the partner's
     * own term.
     *
     * @param  callable(PackageFeature): (bool|int|string|null)  $setting
     * @return array<int, array{key: string, group: string, group_label: string, label: string, kind: string, text: string}>
     */
    public function included(callable $setting): array
    {
        $rows = [];

        foreach ($this->build([$setting]) as $row) {
            $cell = $row['cells'][0];

            if ($cell['kind'] === 'no' || in_array($row['key'], self::REPEATS, true)) {
                continue;
            }

            unset($row['cells']);
            $row['label'] = (string) __("package.compare.short.{$row['key']}");
            $rows[] = [...$row, ...$cell];
        }

        return $rows;
    }

    /**
     * @param  array<int, callable(PackageFeature): (bool|int|string|null)>  $settings  one per column
     * @return array<int, array{key: string, group: string, group_label: string, label: string, cells: array<int, array{kind: string, text: string}>}>
     */
    protected function build(array $settings): array
    {

        $on = fn (callable $setting, PackageFeature $feature) => $setting($feature) === true;
        $sells = fn (callable $setting) => $on($setting, PackageFeature::PartnerSellingEnabled);
        $website = fn (callable $setting) => $on($setting, PackageFeature::DedicatedWebsite);

        $groups = [
            'buying' => [
                'wholesale' => fn (callable $setting) => $this->yesNo($on($setting, PackageFeature::WholesaleEnabled)),
                'wholesale_prices' => fn (callable $setting) => $this->yesNo($on($setting, PackageFeature::WholesaleEnabled)),
            ],
            'selling' => [
                'partner_selling' => fn (callable $setting) => $this->yesNo($sells($setting)),
                'no_stock' => fn (callable $setting) => $this->yesNo($sells($setting)),
                'delivery' => fn (callable $setting) => $this->yesNo($sells($setting)),
                'products' => fn (callable $setting) => $sells($setting)
                    ? $this->count($setting(PackageFeature::ProductPublishLimit))
                    : $this->yesNo(false),
                'own_price' => fn (callable $setting) => $this->yesNo($sells($setting)),
                'payments' => fn (callable $setting) => $this->yesNo($sells($setting)),
                'take_orders' => fn (callable $setting) => $this->yesNo($sells($setting)),
                'fraud_protection' => fn (callable $setting) => $this->yesNo($sells($setting)),
                'wallet' => fn (callable $setting) => $this->yesNo($sells($setting)),
            ],
            'website' => [
                'website_setup' => fn (callable $setting) => $this->yesNo($website($setting)),
                'websites' => fn (callable $setting) => $website($setting)
                    ? $this->count($setting(PackageFeature::WebsiteLimit))
                    : $this->yesNo(false),
                'domain' => fn (callable $setting) => $website($setting) && $on($setting, PackageFeature::DomainIncluded)
                    ? $this->length($setting(PackageFeature::DomainValidityMonths))
                    : $this->yesNo(false),
                'hosting' => fn (callable $setting) => $website($setting) && $on($setting, PackageFeature::HostingIncluded)
                    ? $this->length($setting(PackageFeature::HostingValidityMonths))
                    : $this->yesNo(false),
                'coupons' => fn (callable $setting) => $this->yesNo($website($setting)),
                'ad_tracking' => fn (callable $setting) => $this->yesNo($website($setting)),
                'customer_updates' => fn (callable $setting) => $this->yesNo($website($setting)),
            ],
            'content' => [
                'content_library' => fn (callable $setting) => $this->yesNo($on($setting, PackageFeature::ContentLibrary)),
                // The Learning Center is every partner's, whatever their package.
                'training' => fn (callable $setting) => $this->yesNo(true),
            ],
            'support' => [
                // Staff logins: the owner's own is not counted (StaffAllowance).
                'logins' => fn (callable $setting) => $this->count($setting(PackageFeature::StaffLimit)),
                'premium_support' => fn (callable $setting) => $this->yesNo($on($setting, PackageFeature::PremiumSupport)),
                'one_to_one_support' => fn (callable $setting) => $this->yesNo($on($setting, PackageFeature::OneToOneSupport)),
                'dedicated_consultant' => fn (callable $setting) => $this->yesNo($on($setting, PackageFeature::DedicatedConsultant)),
            ],
            'growth' => [
                'ad_budget' => fn (callable $setting) => (int) $setting(PackageFeature::AdBudgetUsd) > 0
                    ? ['kind' => 'value', 'text' => self::dollars((int) $setting(PackageFeature::AdBudgetUsd))]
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
                    'cells' => array_map($cell, $settings),
                ];
            }
        }

        return $out;
    }

    /**
     * Rows that only say again what the row before them says, left out of a
     * short list: wholesale prices are Wholesale Buying, selling without stock
     * is Partner Selling, and a website set up by Banij is said with the count.
     *
     * @var array<int, string>
     */
    protected const REPEATS = ['wholesale_prices', 'no_stock', 'website_setup'];

    /**
     * Whole US dollars with their thousands marked: "$200", "$1,500".
     */
    public static function dollars(int $whole): string
    {
        return '$'.strrev(implode(',', str_split(strrev((string) $whole), 3)));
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
