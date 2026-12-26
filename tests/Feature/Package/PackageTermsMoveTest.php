<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Models\Payment;
use App\Domain\Package\Actions\ApplyPackageTerms;
use App\Domain\Package\Actions\ManagePackages;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;

/*
 * Moving a package's current customers to what it says today (D136): every
 * partner on the old yearly Pro gets the new lifetime Pro, and nothing else
 * about them changes.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-26 10:00:00'));
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);

    // The old Pro: yearly, two staff, ten products, one website.
    $this->pro = app(ManagePackages::class)->create([
        'name' => 'Pro',
        'slug' => 'pro',
        'fee' => Money::fromDecimal('15000.00', Currency::BDT),
        'renewal_fee' => Money::fromDecimal('15000.00', Currency::BDT),
        'renewal_frequency' => 'yearly',
        'currency_code' => 'BDT',
        'validity_days' => 365,
        'grace_period_days' => 14,
        'is_active' => true,
        'is_public' => true,
    ], [
        PackageFeature::DedicatedWebsite->value => '1',
        PackageFeature::WebsiteLimit->value => '1',
        PackageFeature::ProductPublishLimit->value => '10',
        PackageFeature::StaffLimit->value => '2',
    ], [], $this->admin);
});

/**
 * A customer on `$package`, as their subscription was bought.
 *
 * @param  array<string, mixed>  $overrides
 */
function packageTermsCustomer(Package $package, array $overrides = [], ?callable $tweakTerms = null): UserPackage
{
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $terms = SubscriptionTerms::capture($package->load(['features', 'charges']))->toArray();

    if ($tweakTerms !== null) {
        $terms = $tweakTerms($terms);
    }

    $subscription = UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => UserPackageStatus::Active,
        'source' => SubscriptionSource::Purchase,
        'started_at' => now()->subDays(300),
        'expires_at' => now()->addDays(65),
        'grace_ends_at' => now()->addDays(79),
        'paid_fee' => $package->fee,
        'currency_code' => 'BDT',
        'terms' => $terms,
        'terms_captured_at' => now()->subDays(300),
        ...$overrides,
    ]);

    $account->forceFill(['current_user_package_id' => $subscription->id])->save();

    return $subscription;
}

/** The new Pro: lifetime, unlimited products, two staff logins. */
function packageTermsNewPro(Package $pro): Package
{
    return app(ManagePackages::class)->update($pro, [
        'name' => 'Banij Pro',
        'fee' => Money::fromDecimal('49500.00', Currency::BDT),
        'validity_days' => null,
        'renewal_fee' => null,
        'renewal_frequency' => null,
        'grace_period_days' => 0,
    ], [
        PackageFeature::DedicatedWebsite->value => '1',
        PackageFeature::WebsiteLimit->value => '1',
        PackageFeature::DomainIncluded->value => '1',
        PackageFeature::HostingIncluded->value => '1',
        PackageFeature::ProductPublishLimit->value => ManagePackages::UNLIMITED,
        PackageFeature::StaffLimit->value => '2',
    ], null, test()->admin);
}

it('changes nothing until the package\'s customers are moved on purpose', function () {
    $customer = packageTermsCustomer($this->pro);

    packageTermsNewPro($this->pro);

    // The customer keeps the copy they bought (§8.3).
    expect($customer->fresh()->terms()->feature(PackageFeature::ProductPublishLimit))->toBe(10)
        ->and($customer->fresh()->expires_at)->not->toBeNull();
});

it('shows who would move and changes nothing on a dry run', function () {
    $customer = packageTermsCustomer($this->pro);
    packageTermsCustomer($this->pro, ['status' => UserPackageStatus::Expired, 'expires_at' => now()->subDay()]);
    packageTermsNewPro($this->pro);

    $preview = app(ApplyPackageTerms::class)->preview($this->pro->fresh());

    expect($preview['lifetime'])->toBeTrue()
        ->and($preview['moving'])->toHaveCount(1)
        ->and($preview['moving'][0]['changes'])->toContain('product_publish_limit: 10 → unlimited')
        ->and(collect($preview['skipped'])->pluck('reason')->all())->toBe(['ended'])
        ->and($customer->fresh()->terms()->feature(PackageFeature::ProductPublishLimit))->toBe(10);
});

it('gives every current customer the new lifetime Pro, and nothing else', function () {
    Notification::fake();

    $customer = packageTermsCustomer($this->pro);
    $due = packageTermsCustomer($this->pro, ['status' => UserPackageStatus::RenewalDue, 'expires_at' => now()->addDays(5)]);
    $unpaidRenewal = UserPackage::create([
        'business_account_id' => $due->business_account_id,
        'package_id' => $this->pro->id,
        'status' => UserPackageStatus::PendingPayment,
        'source' => SubscriptionSource::Renewal,
        'renews_user_package_id' => $due->id,
        'currency_code' => 'BDT',
    ]);
    packageTermsNewPro($this->pro);

    $done = app(ApplyPackageTerms::class)->apply($this->pro->fresh());

    expect($done['moved'])->toBe(2)
        ->and($done['renewals_cancelled'])->toBe(1);

    foreach ([$customer, $due] as $one) {
        $one = $one->fresh();

        expect($one->id)->toBe($one->businessAccount->current_user_package_id)
            ->and($one->status)->toBe(UserPackageStatus::Active)
            ->and($one->expires_at)->toBeNull()
            ->and($one->grace_ends_at)->toBeNull()
            ->and($one->terms()->name)->toBe('Banij Pro')
            ->and($one->terms()->feature(PackageFeature::ProductPublishLimit))->toBeNull()
            ->and($one->terms()->feature(PackageFeature::DomainIncluded))->toBeTrue();
    }

    expect($unpaidRenewal->fresh()->status)->toBe(UserPackageStatus::Cancelled);
    expect(AuditLog::query()->where('action', ApplyPackageTerms::AUDIT_ACTION)->count())->toBe(2);

    // Nothing is charged and nobody is told.
    Notification::assertNothingSent();
});

it('never lowers what a customer already had', function () {
    $customer = packageTermsCustomer($this->pro, tweakTerms: function (array $terms) {
        // Given five staff and API access by hand, at some point.
        $terms['features'][PackageFeature::StaffLimit->value] = 5;
        $terms['features'][PackageFeature::ApiAccess->value] = true;

        return $terms;
    });
    packageTermsNewPro($this->pro);

    app(ApplyPackageTerms::class)->apply($this->pro->fresh());

    $terms = $customer->fresh()->terms();

    expect($terms->feature(PackageFeature::StaffLimit))->toBe(5)
        ->and($terms->feature(PackageFeature::ApiAccess))->toBeTrue()
        ->and($terms->feature(PackageFeature::ProductPublishLimit))->toBeNull();
});

it('leaves a moved customer with unlimited products, and a dry run says nothing more would change', function () {
    $customer = packageTermsCustomer($this->pro);
    packageTermsNewPro($this->pro);

    app(ApplyPackageTerms::class)->apply($this->pro->fresh());

    $preview = app(ApplyPackageTerms::class)->preview($this->pro->fresh());

    expect(app(Entitlements::class)->limit($customer->businessAccount->fresh(), PackageFeature::ProductPublishLimit))->toBeNull()
        // Unlimited is not read back as none (D136, found on the live move).
        ->and($preview['moving'][0]['changes'])->toBe([]);
});

describe('a package chosen at sign-up and not paid for yet', function () {
    it('gets the new terms for when it is paid, at the price that was quoted, and is not made active', function () {
        Notification::fake();
        $quotedFee = $this->pro->fee->toDecimal();
        $unpaid = packageTermsCustomer($this->pro, [
            'status' => UserPackageStatus::PendingPayment,
            'started_at' => null,
            'expires_at' => null,
            'grace_ends_at' => null,
        ]);
        $unpaid->businessAccount->forceFill(['status' => AccountStatus::PaymentPending])->save();
        packageTermsNewPro($this->pro);

        $preview = app(ApplyPackageTerms::class)->preview($this->pro->fresh());
        $done = app(ApplyPackageTerms::class)->apply($this->pro->fresh());
        $unpaid = $unpaid->fresh();

        expect($preview['unpaid'])->toHaveCount(1)
            ->and($done['unpaid_moved'])->toBe(1)
            // The package as it is now, for when they pay.
            ->and($unpaid->terms()->feature(PackageFeature::ProductPublishLimit))->toBeNull()
            ->and($unpaid->terms()->feature(PackageFeature::StaffLimit))->toBe(2)
            ->and($unpaid->terms()->validityDays)->toBeNull()
            // At the price they were shown.
            ->and($unpaid->terms()->fee->toDecimal())->toBe($quotedFee)
            // Still not paid, nothing activated, charged or sent (owner: "do not make them active").
            ->and($unpaid->status)->toBe(UserPackageStatus::PendingPayment)
            ->and($unpaid->started_at)->toBeNull()
            ->and($unpaid->businessAccount->fresh()->status)->toBe(AccountStatus::PaymentPending)
            ->and(Payment::query()->count())->toBe(0);

        Notification::assertNothingSent();

        // And it can be put back with the rest of the batch.
        app(ApplyPackageTerms::class)->undo($done['batch']);
        expect($unpaid->fresh()->terms()->feature(PackageFeature::ProductPublishLimit))->toBe(10);
    });

    it('leaves a move to another package that waits for payment alone', function () {
        $change = packageTermsCustomer($this->pro, [
            'status' => UserPackageStatus::PendingPayment,
            'source' => SubscriptionSource::Upgrade,
            'started_at' => null,
            'expires_at' => null,
            'grace_ends_at' => null,
        ]);
        $before = $change->terms;
        packageTermsNewPro($this->pro);

        $done = app(ApplyPackageTerms::class)->apply($this->pro->fresh());

        expect($done['unpaid_moved'])->toBe(0)
            ->and($change->fresh()->terms)->toEqual($before);
    });
});

it('changes nothing the second time', function () {
    packageTermsCustomer($this->pro);
    packageTermsNewPro($this->pro);

    app(ApplyPackageTerms::class)->apply($this->pro->fresh());
    $again = app(ApplyPackageTerms::class)->apply($this->pro->fresh());

    expect($again['moved'])->toBe(0)
        ->and($again['unchanged'])->toBe(1);
});

it('leaves an account part way through a package change alone', function () {
    $customer = packageTermsCustomer($this->pro);
    UserPackage::create([
        'business_account_id' => $customer->business_account_id,
        'package_id' => $this->pro->id,
        'status' => UserPackageStatus::PendingPayment,
        'source' => SubscriptionSource::Upgrade,
        'currency_code' => 'BDT',
    ]);
    packageTermsNewPro($this->pro);

    $done = app(ApplyPackageTerms::class)->apply($this->pro->fresh());

    expect($done['moved'])->toBe(0)
        ->and(collect($done['skipped'])->pluck('reason')->all())->toContain('moving to another package')
        ->and($customer->fresh()->expires_at)->not->toBeNull();
});

it('puts a batch back exactly', function () {
    $customer = packageTermsCustomer($this->pro);
    $bought = $customer->fresh();
    packageTermsNewPro($this->pro);

    $done = app(ApplyPackageTerms::class)->apply($this->pro->fresh());
    $undone = app(ApplyPackageTerms::class)->undo($done['batch']);

    $customer = $customer->fresh();

    expect($undone['restored'])->toBe(1)
        ->and($customer->terms)->toEqual($bought->terms)
        ->and($customer->expires_at?->toIso8601String())->toBe($bought->expires_at?->toIso8601String())
        ->and($customer->grace_ends_at?->toIso8601String())->toBe($bought->grace_ends_at?->toIso8601String());
});

describe('setting up the three packages', function () {
    it('changes nothing on a dry run', function () {
        $this->artisan('packages:lineup', ['--pro' => 'pro'])->assertSuccessful();

        expect(Package::query()->count())->toBe(1)
            ->and($this->pro->fresh()->name)->toBe('Pro');
    });

    it('makes Wholesale and Enterprise and turns the customers\' package into Banij Pro, in place', function () {
        $customer = packageTermsCustomer($this->pro);

        $this->artisan('packages:lineup', ['--pro' => 'pro', '--apply' => true])->assertSuccessful();
        // Run again: nothing new.
        $this->artisan('packages:lineup', ['--pro' => 'pro', '--apply' => true])->assertSuccessful();

        $pro = $this->pro->fresh(['features']);
        $wholesale = Package::query()->where('slug', 'banij-wholesale')->firstOrFail();
        $enterprise = Package::query()->where('slug', 'banij-enterprise')->firstOrFail();

        expect(Package::query()->count())->toBe(3)
            ->and($pro->name)->toBe('Banij Pro')
            ->and($pro->fee->toDecimal())->toBe('49500.00')
            ->and($pro->validity_days)->toBeNull()
            ->and($pro->badge)->toBe('Best value')
            // Pro: everything in Wholesale (Wholesale Buying), plus Partner Selling first.
            ->and($pro->builds_on_package_id)->toBe($wholesale->id)
            ->and($pro->card_lines[0]['en'])->toBe('Partner Selling: Banij packs and delivers every order')
            ->and($wholesale->card_lines[0]['en'])->toBe('Wholesale Buying: buy from Banij at wholesale prices')
            ->and(collect($wholesale->card_lines)->pluck('en')->filter(fn ($line) => str_contains($line, 'Partner Selling'))->all())->toBe([])
            ->and($pro->feature(PackageFeature::ProductPublishLimit))->toBeNull()
            ->and($wholesale->fee->toDecimal())->toBe('990.00')
            ->and($enterprise->fee->toDecimal())->toBe('99500.00')
            // Enterprise: everything in Pro, plus what it adds (owner, 2026-12-26).
            ->and($enterprise->builds_on_package_id)->toBe($pro->id)
            ->and($enterprise->card_lines[0]['en'])->toBe('A dedicated business consultant to help your business grow')
            ->and($enterprise->feature(PackageFeature::WebsiteLimit))->toBe(2)
            // Still on the same package, and still on what they bought until moved.
            ->and($customer->fresh()->package_id)->toBe($pro->id)
            ->and($customer->fresh()->expires_at)->not->toBeNull();
    });

    it('gives each package what Banij does for it', function () {
        $this->artisan('packages:lineup', ['--pro' => 'pro', '--apply' => true])->assertSuccessful();

        $wholesale = Package::query()->where('slug', 'banij-wholesale')->firstOrFail();
        $pro = $this->pro->fresh(['features']);
        $enterprise = Package::query()->where('slug', 'banij-enterprise')->firstOrFail();

        expect($wholesale->feature(PackageFeature::PremiumSupport))->toBeTrue()
            ->and($wholesale->feature(PackageFeature::ContentLibrary))->toBeFalse()
            ->and($pro->feature(PackageFeature::ContentLibrary))->toBeTrue()
            ->and($pro->feature(PackageFeature::OneToOneSupport))->toBeTrue()
            ->and($pro->feature(PackageFeature::DedicatedConsultant))->toBeFalse()
            ->and($pro->feature(PackageFeature::AdBudgetUsd))->toBe(0)
            ->and($enterprise->feature(PackageFeature::DedicatedConsultant))->toBeTrue()
            ->and($enterprise->feature(PackageFeature::AdBudgetUsd))->toBe(200)
            ->and($enterprise->feature(PackageFeature::StaffLimit))->toBeNull();
    });

    it('removes the old packages, and only hides one someone is still on', function () {
        $unused = packageTermsOldPackage('starter');
        $held = packageTermsOldPackage('growth');
        $customer = packageTermsCustomer($held);

        // A dry run removes nothing.
        $this->artisan('packages:lineup', ['--pro' => 'pro', '--remove-others' => true])->assertSuccessful();
        expect(Package::query()->count())->toBe(3);

        $this->artisan('packages:lineup', ['--pro' => 'pro', '--apply' => true, '--remove-others' => true])->assertSuccessful();

        $held = $held->fresh();

        expect(Package::query()->pluck('slug')->sort()->values()->all())->toBe(['banij-enterprise', 'banij-wholesale', 'growth', 'pro'])
            ->and(Package::withTrashed()->find($unused->id)?->trashed())->toBeTrue()
            ->and($held->is_active)->toBeFalse()
            ->and($held->is_public)->toBeFalse()
            // The customer keeps what they bought.
            ->and($customer->fresh()->package_id)->toBe($held->id)
            ->and($customer->fresh()->status)->toBe(UserPackageStatus::Active);

        $this->assertDatabaseHas('audit_logs', ['action' => 'package.archived']);
    });

    it('refuses without the customers\' package named', function () {
        $this->artisan('packages:lineup')->assertFailed();
    });
});

/**
 * An old package, on sale and listed, that is not one of the three.
 */
function packageTermsOldPackage(string $slug): Package
{
    return app(ManagePackages::class)->create([
        'name' => ucfirst($slug),
        'slug' => $slug,
        'fee' => Money::fromDecimal('5000.00', Currency::BDT),
        'currency_code' => 'BDT',
        'validity_days' => 365,
        'grace_period_days' => 0,
        'is_active' => true,
        'is_public' => true,
    ], [], [], test()->admin);
}
