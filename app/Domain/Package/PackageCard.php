<?php

namespace App\Domain\Package;

use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;

/**
 * What a package's card says to a partner (D136), in their language.
 *
 * The lines are the ones Banij wrote for the card. A package with none written
 * shows lines worked out from what it actually allows, so a card is never
 * empty and never claims a facility the package does not grant.
 *
 * Words only: nothing here decides what an account may do. That is still
 * {@see Entitlements}, reading each account's own captured terms.
 */
class PackageCard
{
    /**
     * @return array{badge: string|null, short_description: string|null, builds_on: string|null, lines: array<int, string>, is_lifetime: bool, validity_days: int|null}
     */
    public function present(Package $package, ?string $locale = null): array
    {
        $bangla = ($locale ?? app()->getLocale()) === 'bn';

        return [
            'badge' => $this->pick($package->badge, $package->badge_bn, $bangla),
            'short_description' => $this->pick($package->short_description, $package->short_description_bn, $bangla),
            'builds_on' => $package->buildsOn?->name,
            'lines' => $this->lines($package, $bangla),
            'is_lifetime' => $package->validity_days === null,
            'validity_days' => $package->validity_days,
        ];
    }

    /**
     * The card's lines: the written ones, or else those its settings give.
     *
     * @return array<int, string>
     */
    public function lines(Package $package, bool $bangla = false): array
    {
        $written = array_values(array_filter(array_map(
            fn (array $line) => $this->pick($line['en'], $line['bn'], $bangla),
            $package->card_lines ?? [],
        )));

        return $written !== [] ? $written : $this->automatic($package);
    }

    /**
     * What a partner's own term includes, as its card says it (D136).
     *
     * The package's own lines and, when it builds on another, that package's
     * name, so the page reads as its card does: "Everything in Banij Pro,
     * plus:" and what this one adds (a base package's "first year" never
     * sits beside this one's "2 years"). When the term holds
     * something other than the package says today (§8.3: a package edited
     * after it was bought), the lines are worked out from the term itself, so
     * the page never promises what the account does not hold.
     *
     * @return array{name: string, badge: string|null, builds_on: string|null, lines: array<int, string>, is_lifetime: bool}
     */
    public function forSubscription(UserPackage $subscription, ?string $locale = null): array
    {
        $terms = $subscription->terms();
        $package = $subscription->package;
        $bangla = ($locale ?? app()->getLocale()) === 'bn';

        $drifted = $package === null || $terms === null || collect(PackageFeature::editable())
            ->contains(fn (PackageFeature $one) => $terms->feature($one) !== $package->feature($one));

        $lines = $drifted
            ? ($terms === null ? [] : $this->automaticFrom(fn (PackageFeature $one) => $terms->feature($one)))
            : $this->lines($package, $bangla);

        return [
            'name' => (string) ($terms->name ?? $package?->name),
            'badge' => $package === null ? null : $this->pick($package->badge, $package->badge_bn, $bangla),
            // Lines worked out from the term are complete on their own.
            'builds_on' => $drifted ? null : $package->buildsOn?->name,
            'lines' => $lines,
            'is_lifetime' => $subscription->expires_at === null,
        ];
    }

    /**
     * Lines worked out from what the package allows, in plain words.
     *
     * @return array<int, string>
     */
    public function automatic(Package $package): array
    {
        return $this->automaticFrom(fn (PackageFeature $one) => $package->feature($one));
    }

    /**
     * Lines worked out from any source of settings: a package, or a term.
     *
     * @param  callable(PackageFeature): (bool|int|string|null)  $feature
     * @return array<int, string>
     */
    protected function automaticFrom(callable $feature): array
    {
        $lines = [];

        if ($feature(PackageFeature::WholesaleEnabled) === true) {
            $lines[] = __('package.card.auto.wholesale');
        }

        if ($feature(PackageFeature::DedicatedWebsite) === true) {
            $websites = $feature(PackageFeature::WebsiteLimit);

            $lines[] = $websites === null
                ? __('package.card.auto.websites_unlimited')
                : trans_choice('package.card.auto.websites', (int) $websites, ['count' => $websites]);

            $domain = $feature(PackageFeature::DomainIncluded) === true;
            $hosting = $feature(PackageFeature::HostingIncluded) === true;
            $domainMonths = $feature(PackageFeature::DomainValidityMonths);
            $hostingMonths = $feature(PackageFeature::HostingValidityMonths);

            if ($domain && $hosting && $domainMonths === $hostingMonths) {
                $lines[] = $this->freeFor('package.card.auto.domain_hosting', $domainMonths);
            } else {
                if ($domain) {
                    $lines[] = $this->freeFor('package.card.auto.domain', $domainMonths);
                }

                if ($hosting) {
                    $lines[] = $this->freeFor('package.card.auto.hosting', $hostingMonths);
                }
            }
        }

        if ($feature(PackageFeature::PartnerSellingEnabled) === true) {
            $lines[] = __('package.card.auto.partner_selling');

            $products = $feature(PackageFeature::ProductPublishLimit);

            if ($products === null) {
                $lines[] = __('package.card.auto.products_unlimited');
            } elseif ((int) $products > 0) {
                $lines[] = trans_choice('package.card.auto.products', (int) $products, ['count' => $products]);
            }
        }

        // Staff logins, the owner's own not counted (StaffAllowance): the
        // owner always has one, so a package with no staff says nothing.
        $staff = $feature(PackageFeature::StaffLimit);

        if ($staff === null) {
            $lines[] = __('package.card.auto.logins_unlimited');
        } elseif ((int) $staff > 0) {
            $lines[] = trans_choice('package.card.auto.logins', (int) $staff, ['count' => (int) $staff]);
        }

        if ($feature(PackageFeature::ContentLibrary) === true) {
            $lines[] = __('package.card.auto.content_library');
        }

        foreach ([
            'premium_support' => PackageFeature::PremiumSupport,
            'one_to_one_support' => PackageFeature::OneToOneSupport,
            'dedicated_consultant' => PackageFeature::DedicatedConsultant,
        ] as $key => $service) {
            if ($feature($service) === true) {
                $lines[] = __("package.card.auto.{$key}");
            }
        }

        $budget = (int) $feature(PackageFeature::AdBudgetUsd);

        if ($budget > 0) {
            $lines[] = __('package.card.auto.ad_budget', ['amount' => PackageComparison::dollars($budget)]);
        }

        return array_map(fn (mixed $line) => (string) $line, $lines);
    }

    /**
     * "Free for 2 years", "free for 6 months", or free with no end date.
     */
    protected function freeFor(string $key, bool|int|string|null $months): string
    {
        if ($months === null) {
            return (string) __("{$key}_forever");
        }

        $months = (int) $months;

        $length = $months % 12 === 0
            ? trans_choice('package.card.auto.years', intdiv($months, 12), ['count' => intdiv($months, 12)])
            : trans_choice('package.card.auto.months', $months, ['count' => $months]);

        return (string) __($key, ['length' => $length]);
    }

    protected function pick(?string $english, ?string $bangla, bool $inBangla): ?string
    {
        $english = filled($english) ? trim((string) $english) : null;
        $bangla = filled($bangla) ? trim((string) $bangla) : null;

        return $inBangla ? ($bangla ?? $english) : ($english ?? $bangla);
    }
}
