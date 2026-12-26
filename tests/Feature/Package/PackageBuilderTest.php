<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Package\Actions\ManagePackages;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Package\PackageCard;
use App\Domain\Package\PackageChangePlanner;
use App\Domain\Package\PackageComparison;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The package builder (D136): what a package's card says, limits that can be
 * unlimited, a package started from another, the partner's cards and the
 * table under them, and moving up from a lifetime package.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

/**
 * A lifetime package, made the way the editor makes one.
 *
 * @param  array<string, mixed>  $attributes
 * @param  array<string, string>  $features
 */
function packageBuilderPackage(array $attributes = [], array $features = [], array $charges = []): Package
{
    return app(ManagePackages::class)->create([
        'name' => 'Banij Pro',
        'slug' => 'banij-pro-'.Str::lower(Str::random(6)),
        'fee' => Money::fromDecimal('49500.00', Currency::BDT),
        'currency_code' => 'BDT',
        'validity_days' => null,
        'is_active' => true,
        'is_public' => true,
        ...$attributes,
    ], $features, $charges, test()->admin);
}

/**
 * The editor's form, as an administrator sends it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function packageBuilderForm(array $overrides = []): array
{
    return [
        'name' => 'Banij Pro',
        'slug' => 'banij-pro',
        'fee' => '49500.00',
        'currency_code' => 'BDT',
        'required_deposit' => '0',
        'minimum_balance' => '0',
        'is_active' => true,
        'is_public' => true,
        ...$overrides,
    ];
}

/**
 * @return UserPackage a lifetime term on `$package`
 */
function packageBuilderLifetimeTerm(Package $package): UserPackage
{
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);

    return UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => UserPackageStatus::Active,
        'source' => SubscriptionSource::Purchase,
        'started_at' => now()->subYear(),
        'expires_at' => null,
        'paid_fee' => $package->fee,
        'currency_code' => 'BDT',
        'terms' => SubscriptionTerms::capture($package->load(['features', 'charges']))->toArray(),
        'terms_captured_at' => now(),
    ]);
}

describe('limits', function () {
    it('saves unlimited when the editor says so, and none for a blank box', function () {
        $this->actingAs($this->admin)
            ->from(route('admin.packages.index'))
            ->post(route('admin.packages.store'), packageBuilderForm([
                'features' => [
                    PackageFeature::ProductPublishLimit->value => ManagePackages::UNLIMITED,
                    PackageFeature::StaffLimit->value => '',
                ],
            ]))
            ->assertSessionHasNoErrors();

        $package = Package::query()->where('slug', 'banij-pro')->firstOrFail();

        // A blank box used to read "unlimited" on screen and save as none.
        expect($package->feature(PackageFeature::ProductPublishLimit))->toBeNull()
            ->and($package->feature(PackageFeature::StaffLimit))->toBe(0);
    });

    it('saves a lifetime package with no grace days given', function () {
        $this->actingAs($this->admin)
            ->from(route('admin.packages.index'))
            ->post(route('admin.packages.store'), packageBuilderForm([
                'validity_days' => '',
                'grace_period_days' => '',
                'renewal_fee' => '',
                'renewal_frequency' => '',
            ]))
            ->assertSessionHasNoErrors();

        $package = Package::query()->where('slug', 'banij-pro')->firstOrFail();

        expect($package->validity_days)->toBeNull()
            ->and($package->grace_period_days)->toBe(0);
    });

    it('refuses a limit that is neither a whole number nor unlimited', function () {
        $this->actingAs($this->admin)
            ->from(route('admin.packages.index'))
            ->post(route('admin.packages.store'), packageBuilderForm([
                'features' => [PackageFeature::StaffLimit->value => 'lots'],
            ]))
            ->assertSessionHasErrors('features.'.PackageFeature::StaffLimit->value);
    });

    it('refuses an unlimited ad budget, which is always a figure', function () {
        $this->actingAs($this->admin)
            ->from(route('admin.packages.index'))
            ->post(route('admin.packages.store'), packageBuilderForm([
                'features' => [PackageFeature::AdBudgetUsd->value => ManagePackages::UNLIMITED],
            ]))
            ->assertSessionHasErrors('features.'.PackageFeature::AdBudgetUsd->value);
    });

    it('keeps what a package grants when it is taken off sale', function () {
        $package = packageBuilderPackage(
            features: [PackageFeature::StaffLimit->value => '2', PackageFeature::DedicatedWebsite->value => '1', PackageFeature::WebsiteLimit->value => '1'],
            charges: [['charge_type' => 'hosting', 'amount' => Money::fromDecimal('1500.00', Currency::BDT), 'frequency' => 'yearly']],
        );

        $this->actingAs($this->admin)
            ->patch(route('admin.packages.active', $package), ['is_active' => false])
            ->assertRedirect();

        $package = $package->fresh(['features', 'charges']);

        expect($package->is_active)->toBeFalse()
            ->and($package->feature(PackageFeature::StaffLimit))->toBe(2)
            ->and($package->feature(PackageFeature::WebsiteLimit))->toBe(1)
            ->and($package->charges)->toHaveCount(1);
    });

    it('offers only the settings Banij checks', function () {
        $this->actingAs($this->admin)
            ->get(route('admin.packages.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('features', fn ($features) => collect($features)->pluck('key')->all() === array_map(
                    fn (PackageFeature $feature) => $feature->value,
                    PackageFeature::editable(),
                )),
            );
    });
});

describe('the card', function () {
    it('saves the card lines in order, trimmed, without empty ones', function () {
        $wholesale = packageBuilderPackage(['name' => 'Banij Wholesale', 'slug' => 'banij-wholesale']);

        $this->actingAs($this->admin)
            ->from(route('admin.packages.index'))
            ->post(route('admin.packages.store'), packageBuilderForm([
                'badge' => 'Best value',
                'badge_bn' => 'সেরা মূল্য',
                'builds_on' => 'banij-wholesale',
                'card_lines' => [
                    ['en' => '  Your own website, set up by Banij ', 'bn' => 'আপনার নিজের ওয়েবসাইট'],
                    ['en' => 'One-to-one support', 'bn' => ''],
                ],
            ]))
            ->assertSessionHasNoErrors();

        $package = Package::query()->where('slug', 'banij-pro')->firstOrFail();

        expect($package->badge)->toBe('Best value')
            ->and($package->builds_on_package_id)->toBe($wholesale->id)
            ->and($package->card_lines)->toBe([
                ['en' => 'Your own website, set up by Banij', 'bn' => 'আপনার নিজের ওয়েবসাইট'],
                ['en' => 'One-to-one support', 'bn' => null],
            ]);
    });

    it('does not let a package say it includes itself', function () {
        $package = packageBuilderPackage(['slug' => 'banij-pro']);

        $this->actingAs($this->admin)
            ->from(route('admin.packages.index'))
            ->patch(route('admin.packages.update', $package), packageBuilderForm(['builds_on' => 'banij-pro']))
            ->assertSessionHasErrors('builds_on');
    });

    it('leaves the card alone when a form does not send it', function () {
        $package = packageBuilderPackage([
            'slug' => 'banij-pro',
            'card_lines' => [['en' => 'One-to-one support', 'bn' => null]],
        ]);

        $this->actingAs($this->admin)
            ->from(route('admin.packages.index'))
            ->patch(route('admin.packages.update', $package), packageBuilderForm(['name' => 'Banij Pro+']))
            ->assertSessionHasNoErrors();

        expect($package->fresh()->card_lines)->toBe([['en' => 'One-to-one support', 'bn' => null]]);
    });

    it('shows the lines written for it, in Bangla where they are written', function () {
        $package = packageBuilderPackage([
            'badge' => 'Best value',
            'badge_bn' => 'সেরা মূল্য',
            'card_lines' => [
                ['en' => 'One-to-one support', 'bn' => 'ওয়ান-টু-ওয়ান সাপোর্ট'],
                ['en' => '3 logins', 'bn' => null],
            ],
        ]);

        $card = app(PackageCard::class)->present($package, 'bn');

        expect($card['badge'])->toBe('সেরা মূল্য')
            ->and($card['lines'])->toBe(['ওয়ান-টু-ওয়ান সাপোর্ট', '3 logins'])
            ->and($card['is_lifetime'])->toBeTrue();
    });

    it('works lines out from the settings when none are written', function () {
        $package = packageBuilderPackage(features: [
            PackageFeature::WholesaleEnabled->value => '1',
            PackageFeature::PartnerSellingEnabled->value => '1',
            PackageFeature::DedicatedWebsite->value => '1',
            PackageFeature::WebsiteLimit->value => '2',
            PackageFeature::DomainIncluded->value => '1',
            PackageFeature::DomainValidityMonths->value => '24',
            PackageFeature::HostingIncluded->value => '1',
            PackageFeature::HostingValidityMonths->value => '24',
            PackageFeature::ProductPublishLimit->value => ManagePackages::UNLIMITED,
            PackageFeature::StaffLimit->value => '2',
        ]);

        expect(app(PackageCard::class)->present($package->fresh('features'), 'en')['lines'])->toBe([
            'Wholesale Buying: buy from Banij at wholesale prices',
            '2 websites, set up by Banij',
            'Domain and hosting free for 2 years',
            'Partner Selling: Banij packs and delivers every order',
            'Sell unlimited products',
            // Staff only: the owner's own login is not counted.
            '2 staff logins',
        ]);
    });

    it('says what Banij does for them, the ad budget in dollars', function () {
        $package = packageBuilderPackage(features: [
            PackageFeature::WholesaleEnabled->value => '0',
            PackageFeature::PartnerSellingEnabled->value => '0',
            PackageFeature::StaffLimit->value => '0',
            PackageFeature::ContentLibrary->value => '1',
            PackageFeature::PremiumSupport->value => '1',
            PackageFeature::OneToOneSupport->value => '1',
            PackageFeature::DedicatedConsultant->value => '1',
            PackageFeature::AdBudgetUsd->value => '1500',
        ]);

        // No staff: the owner's own login goes without saying.
        expect(app(PackageCard::class)->automatic($package->fresh('features')))->toBe([
            'Free product content: promotional photos and videos',
            'Premium support',
            'One-to-one support',
            'A dedicated business consultant',
            '$1,500 ad budget to promote your business',
        ]);
    });
});

describe('a copy', function () {
    it('starts a new package from another, off sale and not listed', function () {
        $package = packageBuilderPackage(
            ['slug' => 'banij-pro', 'badge' => 'Best value'],
            [PackageFeature::StaffLimit->value => '2'],
            [['charge_type' => 'hosting', 'amount' => Money::fromDecimal('1500.00', Currency::BDT), 'frequency' => 'yearly']],
        );

        $this->actingAs($this->admin)
            ->post(route('admin.packages.copy', $package))
            ->assertRedirect();

        $copy = Package::query()->where('slug', 'banij-pro-copy')->firstOrFail();

        expect($copy->name)->toBe('Banij Pro (copy)')
            ->and($copy->is_active)->toBeFalse()
            ->and($copy->is_public)->toBeFalse()
            ->and($copy->badge)->toBe('Best value')
            ->and($copy->feature(PackageFeature::StaffLimit))->toBe(2)
            ->and($copy->charges)->toHaveCount(1);

        $this->assertDatabaseHas('audit_logs', ['action' => 'package.copied']);
    });
});

describe('choosing a package', function () {
    it('gives the partner each card and every package side by side', function () {
        app(SettingsRepository::class)->define('billing.registration_fee', 'billing', SettingType::Money, '0');
        $account = testBusinessAccount(AccountStatus::PackageSelectionPending);

        $wholesale = packageBuilderPackage(['name' => 'Banij Wholesale', 'slug' => 'banij-wholesale', 'fee' => Money::fromDecimal('990.00', Currency::BDT), 'sort_order' => 1], [
            PackageFeature::PartnerSellingEnabled->value => '0',
        ]);
        packageBuilderPackage(['slug' => 'banij-pro', 'badge' => 'Best value', 'builds_on_package_id' => $wholesale->id, 'sort_order' => 2], [
            PackageFeature::DedicatedWebsite->value => '1',
            PackageFeature::WebsiteLimit->value => '1',
        ]);

        $this->actingAs($account->owner)
            ->get(route('packages.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('onboarding/packages')
                ->where('packages.1.card.badge', 'Best value')
                ->where('packages.1.card.builds_on', 'Banij Wholesale')
                ->where('packages.1.card.is_lifetime', true)
                ->where('comparison', fn ($rows) => collect($rows)->pluck('key')->all() === [
                    'wholesale', 'wholesale_prices',
                    'partner_selling', 'no_stock', 'delivery', 'products', 'own_price', 'payments', 'take_orders', 'fraud_protection', 'wallet',
                    'website_setup', 'websites', 'domain', 'hosting', 'coupons', 'ad_tracking', 'customer_updates',
                    'content_library', 'training',
                    'logins', 'premium_support', 'one_to_one_support', 'dedicated_consultant',
                    'ad_budget',
                ])
                ->where('comparison.0.group_label', 'Wholesale Buying')
                ->where('comparison.0.label', 'Wholesale Buying')
                ->where('comparison.0.cells.0.kind', 'yes')
                ->where('comparison.2.group_label', 'Partner Selling & Fulfillment')
                ->where('comparison.2.label', 'Partner Selling')
                // Partner Selling is never Banij Wholesale's.
                ->where('comparison.2.cells.0.kind', 'no')
                ->where('comparison.12.key', 'websites')
                ->where('comparison.12.cells.0.kind', 'no')
                ->where('comparison.12.cells.1.text', '1'),
            );
    });

    it('shows in detail what each package has and has not', function () {
        $packages = [
            packageBuilderPackage(['slug' => 'banij-wholesale'], [
                PackageFeature::PartnerSellingEnabled->value => '0',
                PackageFeature::PremiumSupport->value => '1',
            ]),
            packageBuilderPackage(['slug' => 'banij-enterprise', 'fee' => Money::fromDecimal('99500.00', Currency::BDT)], [
                PackageFeature::ProductPublishLimit->value => ManagePackages::UNLIMITED,
                PackageFeature::StaffLimit->value => ManagePackages::UNLIMITED,
                PackageFeature::ContentLibrary->value => '1',
                PackageFeature::PremiumSupport->value => '1',
                PackageFeature::OneToOneSupport->value => '1',
                PackageFeature::DedicatedConsultant->value => '1',
                PackageFeature::AdBudgetUsd->value => '200',
            ]),
        ];

        $rows = collect(app(PackageComparison::class)->rows(array_map(fn (Package $one) => $one->fresh('features'), $packages)))
            ->mapWithKeys(fn (array $row) => [$row['key'] => array_map(fn (array $cell) => $cell['text'], $row['cells'])]);

        expect($rows['delivery'])->toBe(['Not included', 'Included'])
            ->and($rows['products'])->toBe(['Not included', 'Unlimited'])
            // What comes with Partner Selling, and with a website.
            ->and($rows['payments'])->toBe(['Not included', 'Included'])
            ->and($rows['wallet'])->toBe(['Not included', 'Included'])
            ->and($rows['coupons'])->toBe(['Not included', 'Not included'])
            ->and($rows['content_library'])->toBe(['Not included', 'Included'])
            ->and($rows['training'])->toBe(['Included', 'Included'])
            ->and($rows['logins'])->toBe(['Not included', 'Unlimited'])
            ->and($rows['premium_support'])->toBe(['Included', 'Included'])
            ->and($rows['one_to_one_support'])->toBe(['Not included', 'Included'])
            ->and($rows['dedicated_consultant'])->toBe(['Not included', 'Included'])
            ->and($rows['ad_budget'])->toBe(['Not included', '$200']);
    });
});

describe('your package', function () {
    it('writes out everything the partner has, the package it builds on included, and offers only a move up', function () {
        $wholesale = packageBuilderPackage(['name' => 'Banij Wholesale', 'slug' => 'banij-wholesale', 'fee' => Money::fromDecimal('990.00', Currency::BDT), 'card_lines' => [
            ['en' => 'Buy from Banij at wholesale prices', 'bn' => null],
        ]]);
        $pro = packageBuilderPackage(['name' => 'Banij Pro', 'badge' => 'Best value', 'builds_on_package_id' => $wholesale->id, 'card_lines' => [
            ['en' => 'Your own website, set up by Banij', 'bn' => null],
        ]]);
        packageBuilderPackage(['name' => 'Banij Enterprise', 'fee' => Money::fromDecimal('99500.00', Currency::BDT)]);
        $term = packageBuilderLifetimeTerm($pro);

        $this->actingAs($term->businessAccount->owner)
            ->get(route('subscription.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('current.card.badge', 'Best value')
                // What it includes, in the comparison's groups, only what it has.
                ->where('current.includes.0.key', 'wholesale')
                ->where('current.includes.0.group_label', 'Wholesale Buying')
                ->where('current.includes', fn ($rows) => collect($rows)->pluck('kind')->doesntContain('no')
                    // Short: no row that only says a core service again.
                    && collect($rows)->pluck('key')->intersect(['wholesale_prices', 'no_stock', 'website_setup'])->isEmpty())
                ->where('current.card.badge', 'Best value')
                ->where('current.is_paid_package', true)
                ->where('current.price.amount', '49500.00')
                ->where('current.can_upgrade', true)
                ->where('can.cancel', false),
            );
    });

    it('says what the term holds when the package has changed since', function () {
        $package = packageBuilderPackage(features: [PackageFeature::StaffLimit->value => '2'], attributes: ['card_lines' => [
            ['en' => 'Unlimited staff logins', 'bn' => null],
        ]]);
        $term = packageBuilderLifetimeTerm($package);

        // The package now promises more than this partner bought (§8.3).
        app(ManagePackages::class)->update($package, [], [PackageFeature::StaffLimit->value => ManagePackages::UNLIMITED], null, $this->admin);

        expect(app(PackageCard::class)->forSubscription($term->fresh())['lines'])->toContain('2 staff logins')
            ->not->toContain('Unlimited staff logins');
    });

    it('leaves out a smaller package\'s line that the bigger one says its own way', function () {
        $pro = packageBuilderPackage(['name' => 'Banij Pro', 'card_lines' => [
            ['en' => 'Partner Selling: Banij packs and delivers every order', 'bn' => null],
            ['en' => 'Domain and hosting free for the first year', 'bn' => null],
            ['en' => '2 staff logins', 'bn' => null],
        ]]);
        $enterprise = packageBuilderPackage(['name' => 'Banij Enterprise', 'builds_on_package_id' => $pro->id, 'card_lines' => [
            ['en' => 'Domain and hosting free for 2 years', 'bn' => null],
            ['en' => 'Unlimited staff logins', 'bn' => null],
        ]]);

        expect(app(PackageCard::class)->forSubscription(packageBuilderLifetimeTerm($enterprise))['lines'])->toBe([
            'Partner Selling: Banij packs and delivers every order',
            'Domain and hosting free for 2 years',
            'Unlimited staff logins',
        ]);
    });

    it('offers no move up from the biggest package', function () {
        $term = packageBuilderLifetimeTerm(packageBuilderPackage(['fee' => Money::fromDecimal('99500.00', Currency::BDT)]));

        $this->actingAs($term->businessAccount->owner)
            ->get(route('subscription.show'))
            ->assertInertia(fn (Assert $page) => $page->where('current.can_upgrade', false));
    });
});

describe('moving up from a lifetime package', function () {
    it('costs the difference between the two packages', function () {
        $pro = packageBuilderPackage(['fee' => Money::fromDecimal('49500.00', Currency::BDT)]);
        $enterprise = packageBuilderPackage(['name' => 'Banij Enterprise', 'fee' => Money::fromDecimal('99500.00', Currency::BDT)]);

        $plan = app(PackageChangePlanner::class)->plan(packageBuilderLifetimeTerm($pro), $enterprise);

        expect($plan->direction)->toBe(SubscriptionSource::Upgrade)
            ->and($plan->credit->toDecimal())->toBe('49500.00')
            ->and($plan->grossFee->minus($plan->credit)->toDecimal())->toBe('50000.00')
            ->and($plan->expiresAt)->toBeNull();
    });

    it('makes a lifetime package never end, whatever term it replaces', function () {
        $yearly = packageBuilderPackage(['fee' => Money::fromDecimal('5000.00', Currency::BDT), 'validity_days' => 365]);
        $lifetime = packageBuilderPackage(['fee' => Money::fromDecimal('49500.00', Currency::BDT)]);

        $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
        $term = UserPackage::create([
            'business_account_id' => $account->id,
            'package_id' => $yearly->id,
            'status' => UserPackageStatus::Active,
            'source' => SubscriptionSource::Purchase,
            'started_at' => now()->subDays(100),
            'expires_at' => now()->addDays(265),
            'paid_fee' => $yearly->fee,
            'currency_code' => 'BDT',
            'terms' => SubscriptionTerms::capture($yearly->load(['features', 'charges']))->toArray(),
            'terms_captured_at' => now(),
        ]);

        $plan = app(PackageChangePlanner::class)->plan($term, $lifetime);

        expect($plan->expiresAt)->toBeNull()
            // The yearly term's unused days are still credited, as before.
            ->and($plan->credit->isPositive())->toBeTrue();
    });
});
