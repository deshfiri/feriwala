<?php

namespace App\Console\Commands;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Package\Actions\ManagePackages;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sets up Banij's three lifetime packages (owner, 2026-12-26, D136): Banij
 * Wholesale, Banij Pro and Banij Enterprise, with the prices, settings and
 * card lines the owner approved.
 *
 * Banij Pro is the package every current customer is on, changed **in place**
 * (named by `--pro`), so nobody is moved off it; Wholesale and Enterprise are
 * made new, or brought up to date if they are already there. Charges and the
 * lowest coupon price are left as they are, for the owner to set. Customers
 * get the new Pro only through `packages:apply-terms`, afterwards.
 *
 * - no option: a dry run listing every package and what would change.
 * - `--apply`: does it, through the same actions as the editor, so each change
 *   is in the audit log; run again, it changes nothing new.
 * - `--remove-others`: also retires every other package (owner, 2026-12-26:
 *   "if there are any old packages that are not valid now, remove those").
 *   Retiring is the editor's own Archive: the package leaves every list for
 *   good while the records that name it still read. One that someone still
 *   holds, or a KYC rule still names, cannot be retired; it is taken off sale
 *   and off the list instead, and says why.
 */
class PackageLineupCommand extends Command
{
    protected $signature = 'packages:lineup
        {--pro= : The slug of the package current customers are on, to become Banij Pro}
        {--apply : Make the changes (run without it first)}
        {--remove-others : Retire every other package (or hide it, when someone is still on it)}';

    protected $description = 'Set up Banij Wholesale, Banij Pro and Banij Enterprise (dry run unless --apply)';

    public function handle(ManagePackages $manage): int
    {
        $this->listPackages();

        $proSlug = $this->option('pro');
        $pro = is_string($proSlug) && $proSlug !== '' ? Package::query()->where('slug', $proSlug)->first() : null;

        if ($pro === null) {
            $this->components->error('Name the package current customers are on with --pro=<slug>. Nothing was changed.');

            return self::FAILURE;
        }

        $wholesale = Package::query()->where('slug', 'banij-wholesale')->first();
        $enterprise = Package::query()->where('slug', 'banij-enterprise')->first();
        $others = Package::query()
            ->whereNotIn('id', array_filter([$pro->id, $wholesale?->id, $enterprise?->id]))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $this->line('');
        $this->components->twoColumnDetail("{$pro->slug}", 'becomes Banij Pro, in place');
        $this->components->twoColumnDetail('banij-wholesale', $wholesale ? 'brought up to date' : 'made new');
        $this->components->twoColumnDetail('banij-enterprise', $enterprise ? 'brought up to date' : 'made new');

        if ($this->option('remove-others')) {
            foreach ($others as $other) {
                $blockers = $manage->blockers($other);

                $this->components->twoColumnDetail($other->slug, $blockers === []
                    ? 'removed'
                    : 'kept but hidden and off sale: '.$this->why($blockers));
            }

            if ($others->isEmpty()) {
                $this->components->twoColumnDetail('Other packages', 'none');
            }
        }

        if (! $this->option('apply')) {
            $this->components->info('Dry run: nothing was changed.');

            return self::SUCCESS;
        }

        $by = User::role(PlatformRole::SuperAdmin->value)->orderBy('id')->first();

        if ($by === null) {
            $this->components->error('No Super Admin to record the change under. Nothing was changed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($manage, $by, $pro, $wholesale, $enterprise, $others) {
            $wholesale = $this->save($manage, $by, $wholesale, 'banij-wholesale', $this->wholesale(), 1);
            $pro = $this->save($manage, $by, $pro, $pro->slug, $this->pro($wholesale), 2);
            $this->save($manage, $by, $enterprise, 'banij-enterprise', $this->enterprise($pro), 3);

            if ($this->option('remove-others')) {
                foreach ($others as $other) {
                    if ($manage->blockers($other) === []) {
                        $manage->archive($other, $by);
                    } else {
                        $manage->update($other, ['is_active' => false, 'is_public' => false], null, null, $by);
                    }
                }
            }
        });

        $this->listPackages();
        $this->components->info('Done. Next: packages:apply-terms '.$pro->slug.' (a dry run first) to give current customers the new Pro.');

        return self::SUCCESS;
    }

    /**
     * @param  array{attributes: array<string, mixed>, features: array<string, string>}  $definition
     */
    protected function save(ManagePackages $manage, User $by, ?Package $package, string $slug, array $definition, int $order): Package
    {
        $attributes = [
            ...$definition['attributes'],
            'slug' => $slug,
            'currency_code' => 'BDT',
            'validity_days' => null,
            'renewal_fee' => null,
            'renewal_frequency' => null,
            'grace_period_days' => 0,
            'is_active' => true,
            'is_public' => true,
            'sort_order' => $order,
        ];

        if ($package === null) {
            return $manage->create($attributes, $definition['features'], [], $by);
        }

        // Charges left as they are: the owner sets them.
        return $manage->update($package, $attributes, $definition['features'], null, $by);
    }

    /**
     * @return array{attributes: array<string, mixed>, features: array<string, string>}
     */
    protected function wholesale(): array
    {
        return [
            'attributes' => [
                'name' => 'Banij Wholesale',
                'fee' => Money::fromDecimal('990.00', Currency::BDT),
                'short_description' => 'For buyers who want Banij wholesale prices.',
                'short_description_bn' => 'যাঁরা বণিজের পাইকারি দামে কিনতে চান।',
                'badge' => null,
                'badge_bn' => null,
                'builds_on_package_id' => null,
                'card_lines' => [
                    ['en' => 'Wholesale Buying: buy from Banij at wholesale prices', 'bn' => 'পাইকারি কেনাকাটা: পাইকারি দামে বণিজ থেকে কিনুন'],
                    ['en' => 'Premium support', 'bn' => 'প্রিমিয়াম সাপোর্ট'],
                    ['en' => 'Free training videos', 'bn' => 'ফ্রি ট্রেনিং ভিডিও'],
                ],
            ],
            'features' => [
                PackageFeature::WholesaleEnabled->value => '1',
                PackageFeature::PartnerSellingEnabled->value => '0',
                PackageFeature::DedicatedWebsite->value => '0',
                PackageFeature::StaffLimit->value => '0',
                PackageFeature::ContentLibrary->value => '0',
                PackageFeature::PremiumSupport->value => '1',
                PackageFeature::OneToOneSupport->value => '0',
                PackageFeature::DedicatedConsultant->value => '0',
                PackageFeature::AdBudgetUsd->value => '0',
            ],
        ];
    }

    /**
     * @return array{attributes: array<string, mixed>, features: array<string, string>}
     */
    protected function pro(Package $wholesale): array
    {
        return [
            'attributes' => [
                'name' => 'Banij Pro',
                'fee' => Money::fromDecimal('49500.00', Currency::BDT),
                'short_description' => 'For sellers who want their own website without holding stock.',
                'short_description_bn' => 'যাঁরা স্টক না রেখে নিজের ওয়েবসাইটে বিক্রি করতে চান।',
                'badge' => 'Best value',
                'badge_bn' => 'সেরা মূল্য',
                'builds_on_package_id' => $wholesale->id,
                'card_lines' => [
                    ['en' => 'Partner Selling: Banij packs and delivers every order', 'bn' => 'পার্টনার সেলিং: প্রতিটি অর্ডার বণিজ প্যাক ও ডেলিভারি করে'],
                    ['en' => 'Sell unlimited products', 'bn' => 'সীমাহীন পণ্য বিক্রি করুন'],
                    ['en' => 'Your own website, set up by Banij', 'bn' => 'আপনার নিজের ওয়েবসাইট, বণিজ সেট আপ করে দেয়'],
                    ['en' => 'Domain and hosting free for the first year', 'bn' => 'প্রথম বছর ডোমেইন ও হোস্টিং ফ্রি'],
                    ['en' => 'Set your own price and keep the profit', 'bn' => 'নিজের দাম ঠিক করুন, লাভ আপনার'],
                    ['en' => 'Cash on delivery and online payment', 'bn' => 'ক্যাশ অন ডেলিভারি ও অনলাইন পেমেন্ট'],
                    ['en' => 'Free product content: promotional photos and videos', 'bn' => 'ফ্রি পণ্যের কনটেন্ট: প্রোমোশনাল ছবি ও ভিডিও'],
                    ['en' => '2 staff logins', 'bn' => '2টি স্টাফ লগইন'],
                    ['en' => 'One-to-one support', 'bn' => 'ওয়ান-টু-ওয়ান সাপোর্ট'],
                ],
            ],
            'features' => [
                PackageFeature::WholesaleEnabled->value => '1',
                PackageFeature::PartnerSellingEnabled->value => '1',
                PackageFeature::DedicatedWebsite->value => '1',
                PackageFeature::WebsiteLimit->value => '1',
                PackageFeature::DomainIncluded->value => '1',
                PackageFeature::DomainValidityMonths->value => '12',
                PackageFeature::HostingIncluded->value => '1',
                PackageFeature::HostingValidityMonths->value => '12',
                PackageFeature::ProductPublishLimit->value => ManagePackages::UNLIMITED,
                // Two staff logins, besides the owner's own.
                PackageFeature::StaffLimit->value => '2',
                PackageFeature::ContentLibrary->value => '1',
                PackageFeature::PremiumSupport->value => '1',
                PackageFeature::OneToOneSupport->value => '1',
                PackageFeature::DedicatedConsultant->value => '0',
                PackageFeature::AdBudgetUsd->value => '0',
            ],
        ];
    }

    /**
     * @return array{attributes: array<string, mixed>, features: array<string, string>}
     */
    protected function enterprise(Package $pro): array
    {
        return [
            'attributes' => [
                'name' => 'Banij Enterprise',
                'fee' => Money::fromDecimal('99500.00', Currency::BDT),
                'short_description' => 'For businesses that want to grow fast with more websites and personal help.',
                'short_description_bn' => 'যে ব্যবসা আরও ওয়েবসাইট আর ব্যক্তিগত সাহায্যে দ্রুত বাড়তে চায়।',
                'badge' => null,
                'badge_bn' => null,
                'builds_on_package_id' => $pro->id,
                'card_lines' => [
                    ['en' => 'A dedicated business consultant to help your business grow', 'bn' => 'আপনার ব্যবসা বাড়াতে একজন নিজস্ব বিজনেস কনসালট্যান্ট'],
                    ['en' => '$200 ad budget to promote your business', 'bn' => 'আপনার ব্যবসার প্রচারে $200 বিজ্ঞাপন বাজেট'],
                    ['en' => '2 websites, both set up by Banij', 'bn' => '2টি ওয়েবসাইট, দুটোই বণিজ সেট আপ করে দেয়'],
                    ['en' => 'Domain and hosting free for 2 years', 'bn' => '2 বছর ডোমেইন ও হোস্টিং ফ্রি'],
                    ['en' => 'Unlimited staff logins', 'bn' => 'সীমাহীন স্টাফ লগইন'],
                ],
            ],
            'features' => [
                PackageFeature::WholesaleEnabled->value => '1',
                PackageFeature::PartnerSellingEnabled->value => '1',
                PackageFeature::DedicatedWebsite->value => '1',
                PackageFeature::WebsiteLimit->value => '2',
                PackageFeature::DomainIncluded->value => '1',
                PackageFeature::DomainValidityMonths->value => '24',
                PackageFeature::HostingIncluded->value => '1',
                PackageFeature::HostingValidityMonths->value => '24',
                PackageFeature::ProductPublishLimit->value => ManagePackages::UNLIMITED,
                PackageFeature::StaffLimit->value => ManagePackages::UNLIMITED,
                PackageFeature::ContentLibrary->value => '1',
                PackageFeature::PremiumSupport->value => '1',
                PackageFeature::OneToOneSupport->value => '1',
                PackageFeature::DedicatedConsultant->value => '1',
                PackageFeature::AdBudgetUsd->value => '200',
            ],
        ];
    }

    /**
     * Why a package cannot be retired, in counts only (GitHub keeps the log).
     *
     * @param  array<string, array<int, string>>  $blockers
     */
    protected function why(array $blockers): string
    {
        $reasons = [];

        if (isset($blockers['subscriptions'])) {
            $reasons[] = $blockers['subscriptions'][0].' customer(s) still on it';
        }

        if (isset($blockers['kyc_requirements'])) {
            $reasons[] = count($blockers['kyc_requirements']).' KYC rule(s) name it';
        }

        return implode(', ', $reasons);
    }

    /**
     * Every package: slug, name, fee, on sale, listed, customers it grants.
     */
    protected function listPackages(): void
    {
        $this->table(
            ['Slug', 'Name', 'Fee', 'Lasts', 'On sale', 'Listed', 'Customers on it'],
            Package::query()->orderBy('sort_order')->orderBy('id')->get()->map(fn (Package $package) => [
                $package->slug,
                $package->name,
                $package->fee->format(),
                $package->validity_days === null ? 'lifetime' : "{$package->validity_days} days",
                $package->is_active ? 'yes' : 'no',
                $package->is_public ? 'yes' : 'no',
                $package->subscriptions()->whereIn('status', UserPackageStatus::entitling())->count(),
            ])->all(),
        );
    }
}
