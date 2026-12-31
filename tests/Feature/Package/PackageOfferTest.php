<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Package\Actions\ManagePackageOffer;
use App\Domain\Package\Actions\ManagePackages;
use App\Domain\Package\Data\PackagePrice;
use App\Domain\Package\Enums\PackageOfferStatus;
use App\Domain\Package\Models\Package;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A package's offer price (D156): when it applies, who may set it, what is
 * refused, and that every change is written down. What a partner is charged is
 * PackageOfferCheckoutTest's.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00', 'Asia/Dhaka'));
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->package = Package::create([
        'name' => 'Banij Pro',
        'slug' => 'banij-pro',
        'fee' => Money::fromDecimal('50000.00', Currency::BDT),
    ])->refresh();
});

/**
 * The discount form as it is sent: 50% off for both, from now until turned off.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function packageOfferForm(array $changes = []): array
{
    return array_replace([
        'packages' => ['banij-pro'],
        'registration' => packageOfferOff('50'),
        'upgrade' => packageOfferOff('50'),
        'starts' => 'now',
        'duration' => 'open',
    ], $changes);
}

/** @return array{on: bool, type: string, value: string} */
function packageOfferOff(string $value, string $type = 'percentage', bool $on = true): array
{
    return ['on' => $on, 'type' => $type, 'value' => $value];
}

/** @param array<string, mixed> $changes */
function packageOfferSave(array $changes = [])
{
    return test()->actingAs(test()->admin)->post(route('admin.coupons.discounts.store'), packageOfferForm($changes));
}

/** @param array<string, mixed> $changes */
function packageOfferEditPackage(array $changes)
{
    return test()->actingAs(test()->admin)->patch(route('admin.packages.update', test()->package), [
        'name' => 'Banij Pro',
        'slug' => 'banij-pro',
        'fee' => '50000.00',
        'currency_code' => 'BDT',
        'required_deposit' => '0',
        'minimum_balance' => '0',
        'is_active' => '1',
        'is_public' => '1',
        ...$changes,
    ]);
}

/**
 * An amount off for both, as a row holds it.
 *
 * @return array<string, mixed>
 */
function packageOfferAmount(string $taka): array
{
    $amount = Money::fromDecimal($taka, Currency::BDT);

    return ['offer_registration_percent' => null, 'offer_registration_amount' => $amount, 'offer_upgrade_percent' => null, 'offer_upgrade_amount' => $amount];
}

function packageOfferPrice(CouponPurchase $purchase = CouponPurchase::Activation): string
{
    return test()->package->refresh()->price($purchase)->payable->toDecimal();
}

/** @param array<string, mixed> $columns */
function packageOfferSet(array $columns = []): Package
{
    $package = test()->package;
    $package->forceFill([
        'offer_enabled' => true,
        'offer_registration_percent' => '50',
        'offer_upgrade_percent' => '50',
        'offer_starts_at' => now()->subDay(),
        'offer_logged_status' => 'active',
        ...$columns,
    ])->save();

    return $package->refresh();
}

function packageOfferStatus(Package $package): ?PackageOfferStatus
{
    return PackagePrice::statusOf($package, CarbonImmutable::now());
}

describe('the price', function () {
    it('is the regular price for a package with no offer', function () {
        expect($this->package->price(CouponPurchase::Activation)->payable->toDecimal())->toBe('50000.00')
            ->and(packageOfferStatus($this->package))->toBeNull()
            ->and($this->package->price(CouponPurchase::Activation)->offer())->toBeNull();
    });

    it('starts on its first second and stops on its last', function () {
        $start = CarbonImmutable::parse('2027-01-11 00:00:00', 'Asia/Dhaka');
        $end = CarbonImmutable::parse('2027-01-15 23:59:00', 'Asia/Dhaka');
        $package = packageOfferSet(['offer_starts_at' => $start, 'offer_ends_at' => $end]);

        $at = fn (CarbonImmutable $moment) => [PackagePrice::statusOf($package, $moment), $package->price(CouponPurchase::Activation, $moment)->payable->toDecimal()];

        expect($at($start->subSecond()))->toBe([PackageOfferStatus::Scheduled, '50000.00'])
            ->and($at($start))->toBe([PackageOfferStatus::Active, '25000.00'])
            ->and($at($end->subSecond()))->toBe([PackageOfferStatus::Active, '25000.00'])
            ->and($at($end))->toBe([PackageOfferStatus::Expired, '50000.00']);
    });

    it('runs until turned off when it has no end', function () {
        expect(packageOfferSet()->price(CouponPurchase::Activation, now()->addYears(5)->toImmutable())->payable->toDecimal())->toBe('25000.00');
    });

    it('never gives a package away, whatever the row says', function () {
        $package = packageOfferSet(packageOfferAmount('60000.00'));

        expect($package->price(CouponPurchase::Activation)->payable->toDecimal())->toBe('50000.00')
            ->and($package->price(CouponPurchase::Activation)->offer())->toBeNull();
    });

    it('rounds the percentage down', function (string $regular, string $offer, int $percent) {
        expect(PackagePrice::percentOff(Money::fromDecimal($regular, Currency::BDT), Money::fromDecimal($offer, Currency::BDT)))->toBe($percent);
    })->with([
        'half' => ['50000.00', '25000.00', 50],
        'a third' => ['49500.00', '33000.00', 33],
        'almost a whole one more' => ['1000.00', '500.01', 49],
        'less than one' => ['1000.00', '999.00', 0],
        'not an offer' => ['1000.00', '1000.00', 0],
        'a free package' => ['0.00', '0.00', 0],
    ]);

    it('has a figure of its own for each kind of purchase, and none for a renewal', function (array $columns, string $registration, string $upgrade) {
        $package = packageOfferSet($columns);

        expect($package->price(CouponPurchase::Activation)->payable->toDecimal())->toBe($registration)
            ->and($package->price(CouponPurchase::Upgrade)->payable->toDecimal())->toBe($upgrade)
            ->and($package->price(CouponPurchase::Renewal)->payable->toDecimal())->toBe('50000.00')
            ->and($package->price(CouponPurchase::Reactivation)->payable->toDecimal())->toBe('50000.00');
    })->with([
        'the same for both' => [[], '25000.00', '25000.00'],
        'less for upgrades' => [['offer_upgrade_percent' => '20'], '25000.00', '40000.00'],
        'new registrations only' => [['offer_upgrade_percent' => null], '25000.00', '50000.00'],
        'upgrades only' => [['offer_registration_percent' => null], '50000.00', '25000.00'],
    ]);

    it('tells a buyer its last day, without a time', function (string $ends, string $day) {
        $package = packageOfferSet(['offer_ends_at' => CarbonImmutable::parse($ends, 'Asia/Dhaka')]);

        expect($package->price(CouponPurchase::Activation)->offer()['ends_label'])->toBe($day);
    })->with([
        'in the evening' => ['2027-01-20 17:59:00', '20 Jan 2027'],
        'at midnight, with the day before' => ['2027-01-21 00:00:00', '20 Jan 2027'],
    ]);

    it('cannot be stored half written', function (array $columns) {
        expect(fn () => DB::transaction(fn () => packageOfferSet($columns)))->toThrow(QueryException::class);
    })->with([
        'no discount' => [['offer_registration_percent' => null, 'offer_upgrade_percent' => null]],
        'no start' => [['offer_starts_at' => null]],
        'ends before it starts' => [fn () => ['offer_ends_at' => now()->subDays(3)]],
        'two discounts for one purchase' => [fn () => ['offer_upgrade_amount' => Money::fromDecimal('25000.00', Currency::BDT)]],
        'all of it off' => [['offer_registration_percent' => '100']],
    ]);
});

describe('setting one', function () {
    it('starts now and runs until turned off', function () {
        packageOfferSave()->assertSessionHasNoErrors();

        expect(packageOfferPrice())->toBe('25000.00')
            ->and(packageOfferStatus($this->package))->toBe(PackageOfferStatus::Active)
            ->and($this->package->fee->toDecimal())->toBe('50000.00')
            ->and($this->package->offer_ends_at)->toBeNull();
    });

    it('goes on every package chosen, and no other', function () {
        foreach (['banij-basic' => '10000.00', 'banij-max' => '90000.00'] as $slug => $fee) {
            Package::create(['name' => $slug, 'slug' => $slug, 'fee' => Money::fromDecimal($fee, Currency::BDT)]);
        }

        packageOfferSave(['packages' => ['banij-pro', 'banij-max']])->assertSessionHasNoErrors();

        $prices = Package::query()->orderBy('id')->get()->map(fn (Package $package) => $package->price(CouponPurchase::Activation)->payable->toDecimal())->all();

        expect($prices)->toBe(['25000.00', '10000.00', '45000.00']);
    });

    it('goes on none when it does not fit one of them, and says which', function () {
        Package::create(['name' => 'Banij Basic', 'slug' => 'banij-basic', 'fee' => Money::fromDecimal('4000.00', Currency::BDT)]);

        packageOfferSave(['packages' => ['banij-pro', 'banij-basic'], 'registration' => packageOfferOff('5000', 'fixed')])
            ->assertSessionHasErrors(['registration.value' => 'Banij Basic: The discount must be below the regular price, ৳4,000.00.']);

        expect(packageOfferStatus($this->package->refresh()))->toBeNull();
    });

    it('takes one figure for new registrations and another for upgrades', function () {
        packageOfferSave(['registration' => packageOfferOff('50'), 'upgrade' => packageOfferOff('4000.00', 'fixed')])->assertSessionHasNoErrors();

        expect(packageOfferPrice())->toBe('25000.00')
            ->and(packageOfferPrice(CouponPurchase::Upgrade))->toBe('46000.00');

        $this->get(route('admin.coupons.discounts.index'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/coupons/discounts')
            ->where('discounts.data.0.name', 'Banij Pro')
            ->where('discounts.data.0.registration.label', '50% off')
            ->where('discounts.data.0.registration.price.amount', '25000.00')
            ->where('discounts.data.0.registration.percent_off', 50)
            ->where('discounts.data.0.upgrade.type', 'fixed')
            ->where('discounts.data.0.upgrade.value', '4000.00')
            ->where('discounts.data.0.upgrade.label', '৳4,000.00 off')
            // It depends on the package the partner holds.
            ->where('discounts.data.0.upgrade.price', null)
            ->where('packages.0.discounted', true));
    });

    it('does not read the figure of one that is switched off', function () {
        packageOfferSave(['upgrade' => packageOfferOff('nonsense', on: false)])->assertSessionHasNoErrors();

        expect(packageOfferPrice(CouponPurchase::Upgrade))->toBe('50000.00');
    });

    it('starts and ends on the dates typed, in Dhaka time', function () {
        packageOfferSave(['starts' => 'scheduled', 'starts_at' => '2027-01-12T09:30', 'duration' => 'limited', 'ends_at' => '2027-01-15T23:59'])
            ->assertSessionHasNoErrors();

        $package = $this->package->refresh();

        expect($package->offer_starts_at->utc()->format('Y-m-d H:i'))->toBe('2027-01-12 03:30')
            ->and($package->offer_ends_at->utc()->format('Y-m-d H:i'))->toBe('2027-01-15 17:59')
            ->and(packageOfferStatus($package))->toBe(PackageOfferStatus::Scheduled);

        $this->get(route('admin.coupons.discounts.index'))->assertInertia(fn (Assert $page) => $page
            ->where('discounts.data.0.status', 'scheduled')
            ->where('discounts.data.0.starts_at', '2027-01-12T09:30')
            ->where('discounts.data.0.ends_label', '15 Jan 2027, 11:59 PM'));
    });

    it('takes a percentage or an amount off the regular price', function (string $fee, array $off, string $price, int $percentOff) {
        $this->package->update(['fee' => Money::fromDecimal($fee, Currency::BDT)]);
        packageOfferSave(['registration' => $off])->assertSessionHasNoErrors();

        expect(packageOfferPrice())->toBe($price);

        // The form opens on what was typed, and the package list says what it comes to.
        $this->get(route('admin.packages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('packages.0.offer.registration.value', $off['value'])
            ->where('packages.0.offer.registration.price.amount', $price)
            ->where('packages.0.offer.registration.percent_off', $percentOff));
    })->with([
        'half' => ['50000.00', packageOfferOff('50'), '25000.00', 50],
        'part of a percent' => ['50000.00', packageOfferOff('12.5'), '43750.00', 12],
        'a figure that does not divide' => ['990.01', packageOfferOff('33'), '663.30', 33],
        'an amount' => ['50000.00', packageOfferOff('5000.00', 'fixed'), '45000.00', 10],
    ]);

    it('is refused when it makes no sense', function (array $changes, string $field, array $package = []) {
        $this->package->update(array_map(fn (string $taka) => Money::fromDecimal($taka, Currency::BDT), $package));

        packageOfferSave($changes)->assertSessionHasErrors($field);

        expect(packageOfferStatus($this->package->refresh()))->toBeNull();
    })->with([
        'no package' => [['packages' => []], 'packages'],
        'an unknown package' => [['packages' => ['banij-pro', 'nothing']], 'packages'],
        'for nobody' => [['registration' => packageOfferOff('50', on: false), 'upgrade' => packageOfferOff('50', on: false)], 'registration.on'],
        'no kind of discount' => [['registration' => packageOfferOff('50', '')], 'registration.type'],
        'an unknown kind of discount' => [['registration' => packageOfferOff('50', 'price')], 'registration.type'],
        'no percentage' => [['registration' => packageOfferOff('')], 'registration.value'],
        'nothing off, as a percentage' => [['registration' => packageOfferOff('0')], 'registration.value'],
        'less than nothing off' => [['registration' => packageOfferOff('-10')], 'registration.value'],
        'all of it off, as a percentage' => [['registration' => packageOfferOff('100')], 'registration.value'],
        'a percentage with three decimals' => [['registration' => packageOfferOff('12.345')], 'registration.value'],
        'a percentage below the minimum selling price' => [[], 'registration.value', ['minimum_price' => '30000.00']],
        'a free package' => [[], 'registration.value', ['fee' => '0']],
        'no amount' => [['registration' => packageOfferOff('', 'fixed')], 'registration.value'],
        'nothing off, as an amount' => [['registration' => packageOfferOff('0', 'fixed')], 'registration.value'],
        'a negative amount' => [['registration' => packageOfferOff('-5', 'fixed')], 'registration.value'],
        'an amount with three decimals' => [['registration' => packageOfferOff('100.005', 'fixed')], 'registration.value'],
        'not a figure' => [['registration' => packageOfferOff('half', 'fixed')], 'registration.value'],
        'all of it off, as an amount' => [['registration' => packageOfferOff('50000.00', 'fixed')], 'registration.value'],
        'more than it costs' => [['registration' => packageOfferOff('60000.00', 'fixed')], 'registration.value'],
        'an upgrade below the minimum selling price' => [['registration' => packageOfferOff('10'), 'upgrade' => packageOfferOff('25000.00', 'fixed')], 'upgrade.value', ['minimum_price' => '30000.00']],
        'an upgrade with all of it off' => [['upgrade' => packageOfferOff('100')], 'upgrade.value'],
        'no start' => [['starts' => 'scheduled'], 'starts_at'],
        'a start gone by' => [['starts' => 'scheduled', 'starts_at' => '2027-01-10T11:59'], 'starts_at'],
        'no end' => [['duration' => 'limited'], 'ends_at'],
        'an end gone by' => [['duration' => 'limited', 'ends_at' => '2027-01-09T10:00'], 'ends_at'],
        'an end before its start' => [['starts' => 'scheduled', 'starts_at' => '2027-02-02T10:00', 'duration' => 'limited', 'ends_at' => '2027-02-01T10:00'], 'ends_at'],
        'an end that is not a date' => [['duration' => 'limited', 'ends_at' => 'tomorrow'], 'ends_at'],
        'an unknown length' => [['duration' => 'forever'], 'duration'],
    ]);

    it('is not put on an archived package', function () {
        $this->package->delete();

        packageOfferSave()->assertSessionHasErrors('packages');
    });
});

describe('changing one', function () {
    it('changes the price of a running offer and keeps when it started', function () {
        $started = packageOfferSet()->offer_starts_at;

        packageOfferSave(['registration' => packageOfferOff('40')])->assertSessionHasNoErrors();

        expect(packageOfferPrice())->toBe('30000.00')
            ->and($this->package->offer_starts_at->equalTo($started))->toBeTrue();
    });

    it('saves a scheduled offer that started while the form was open', function () {
        packageOfferSet(['offer_starts_at' => CarbonImmutable::parse('2027-01-10 11:58:00', 'Asia/Dhaka')]);

        packageOfferSave(['starts' => 'scheduled', 'starts_at' => '2027-01-10T11:58'])->assertSessionHasNoErrors();
    });

    it('is left alone when the package itself is edited', function () {
        packageOfferSet();

        // Nor can it be set there: the package form has no say in it.
        packageOfferEditPackage(['name' => 'Banij Pro+', 'offer_registration_percent' => '99', 'offer' => ['enabled' => '0']])->assertSessionHasNoErrors();

        expect(packageOfferPrice())->toBe('25000.00');
    });

    it('does not bring back an offer someone ended while the form was open', function () {
        $version = ManagePackageOffer::version(packageOfferSet());
        app(ManagePackageOffer::class)->end($this->package, $this->admin);

        packageOfferSave(['versions' => ['banij-pro' => $version]])->assertSessionHasErrors('versions');

        expect(packageOfferStatus($this->package->refresh()))->toBe(PackageOfferStatus::Disabled);
    });

    it('follows a new regular price', function (array $columns, string $price) {
        packageOfferSet($columns);

        packageOfferEditPackage(['fee' => '40000.00'])->assertSessionHasNoErrors();

        expect(packageOfferPrice())->toBe($price);
    })->with([
        'a percentage' => [[], '20000.00'],
        'an amount' => [fn () => packageOfferAmount('25000.00'), '15000.00'],
    ]);

    it('changes from a percentage to an amount', function () {
        packageOfferSet();

        packageOfferSave(['registration' => packageOfferOff('20000.00', 'fixed')])->assertSessionHasNoErrors();

        expect(packageOfferPrice())->toBe('30000.00')
            ->and($this->package->offer_registration_percent)->toBeNull();
    });

    it('stops a new price it does not fit, beside the box that was changed', function (array $changes, string $field) {
        packageOfferSet(packageOfferAmount('25000.00'));

        packageOfferEditPackage($changes)->assertSessionHasErrors($field);

        expect($this->package->refresh()->fee->toDecimal())->toBe('50000.00')
            ->and($this->package->minimum_price)->toBeNull();
    })->with([
        'the regular price' => [['fee' => '20000.00'], 'fee'],
        'the minimum selling price' => [['minimum_price' => '30000.00'], 'minimum_price'],
    ]);

    it('lets the regular price drop below an offer that is over', function () {
        packageOfferSet([...packageOfferAmount('25000.00'), 'offer_ends_at' => now()->subHour()]);

        packageOfferEditPackage(['fee' => '20000.00'])->assertSessionHasNoErrors();

        // And how it finished stays as it was.
        expect(packageOfferStatus($this->package->refresh()))->toBe(PackageOfferStatus::Expired);
    });
});

it('keeps the order of the cards when a package is edited', function () {
    foreach (['banij-basic', 'banij-max'] as $slug) {
        Package::create(['name' => $slug, 'slug' => $slug, 'fee' => Money::fromDecimal('900.00', Currency::BDT)]);
    }

    packageOfferSet();

    expect(Package::query()->publiclyListed()->pluck('slug')->all())
        ->toBe(['banij-pro', 'banij-basic', 'banij-max']);
});

describe('ending one', function () {
    it('puts the regular price back at once', function (array $columns) {
        packageOfferSet($columns);

        $this->actingAs($this->admin)->delete(route('admin.coupons.discounts.end', $this->package))->assertSessionHasNoErrors();

        expect(packageOfferPrice())->toBe('50000.00')
            ->and(packageOfferPrice(CouponPurchase::Upgrade))->toBe('50000.00')
            ->and(packageOfferStatus($this->package))->toBe(PackageOfferStatus::Disabled);
    })->with([
        'running' => [[]],
        'set to start' => [fn () => ['offer_starts_at' => now()->addDay(), 'offer_logged_status' => 'scheduled']],
    ]);

    it('records nothing when there is none to end', function () {
        $this->actingAs($this->admin)->delete(route('admin.coupons.discounts.end', $this->package));

        expect(AuditLog::query()->where('action', 'like', 'package.offer%')->exists())->toBeFalse();
    });

    it('ends when the package is retired, and is not copied to a new one', function () {
        packageOfferSet();
        $copy = app(ManagePackages::class)->copy($this->package, $this->admin);
        app(ManagePackages::class)->archive($this->package, $this->admin);

        expect(packageOfferStatus($copy))->toBeNull()
            ->and(packageOfferStatus($this->package->refresh()))->toBe(PackageOfferStatus::Disabled);
    });
});

describe('who may', function () {
    it('is closed to staff who cannot edit packages, and to partners', function (Closure $someone) {
        packageOfferSet();
        $this->actingAs($someone());

        $this->get(route('admin.coupons.discounts.index'))->assertForbidden();
        $this->post(route('admin.coupons.discounts.store'), packageOfferForm(['registration' => packageOfferOff('99')]))->assertForbidden();
        $this->delete(route('admin.coupons.discounts.end', $this->package))->assertForbidden();
        $this->postJson(route('admin.coupons.discounts.preview'), ['packages' => ['banij-pro'], 'registration' => ['type' => 'percentage', 'value' => '50']])->assertForbidden();

        expect(packageOfferPrice())->toBe('25000.00');
    })->with([
        'other staff' => [function () {
            $user = User::factory()->staff()->withTwoFactor()->create();
            $user->assignRole(PlatformRole::OrderManager->value);

            return $user;
        }],
        'a partner' => [fn () => testBusinessAccount()->owner],
    ]);

    it('shows staff who may only look, with nothing to change', function () {
        packageOfferSet();
        $user = User::factory()->staff()->withTwoFactor()->create();
        $user->givePermissionTo('coupon.view');

        $this->actingAs($user)->get(route('admin.coupons.index'))->assertInertia(fn (Assert $page) => $page
            ->where('tabs', fn ($tabs) => ! collect($tabs)->contains('value', 'discounts')));
        $this->get(route('admin.coupons.discounts.index'))->assertForbidden();

        $user->givePermissionTo('package.view');

        $this->actingAs($user->fresh())->get(route('admin.coupons.discounts.index'))->assertInertia(fn (Assert $page) => $page
            ->where('tabs', fn ($tabs) => collect($tabs)->contains('value', 'discounts'))
            ->where('can.edit', false));
        $this->post(route('admin.coupons.discounts.store'), packageOfferForm())->assertForbidden();
    });
});

describe('what partners would pay, while typing', function () {
    beforeEach(function () {
        $this->small = Package::create(['name' => 'Banij Wholesale', 'slug' => 'banij-wholesale', 'fee' => Money::fromDecimal('990.00', Currency::BDT), 'sort_order' => 9]);
    });

    /** @param array<string, mixed> $typed */
    function packageOfferPreview(array $typed)
    {
        return test()->actingAs(test()->admin)->postJson(route('admin.coupons.discounts.preview'), ['packages' => ['banij-pro'], ...$typed]);
    }

    it('is what the checkout charges, for a new partner and for each move up', function () {
        packageOfferPreview(['registration' => ['type' => 'percentage', 'value' => '50'], 'upgrade' => ['type' => 'percentage', 'value' => '20']])
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.package', 'Banij Pro')
            ->assertJsonPath('0.registration.regular.amount', '50000.00')
            ->assertJsonPath('0.registration.price.amount', '25000.00')
            ->assertJsonPath('0.registration.percent_off', 50)
            ->assertJsonCount(1, '0.upgrades')
            ->assertJsonPath('0.upgrades.0.from', 'Banij Wholesale')
            ->assertJsonPath('0.upgrades.0.regular.amount', '49010.00')
            ->assertJsonPath('0.upgrades.0.price.amount', '39208.00')
            ->assertJsonPath('0.upgrades.0.percent_off', 20);

        // Only shown: nothing is saved.
        expect(packageOfferStatus($this->package->refresh()))->toBeNull();
    });

    it('says when a discount would not be used', function (string $for, array $off) {
        packageOfferPreview([$for => $off])->assertJsonPath($for === 'upgrade' ? '0.upgrades.0.price' : '0.registration.price', null);
    })->with([
        'nothing off' => ['registration', ['type' => 'percentage', 'value' => '0']],
        'all of it off' => ['registration', ['type' => 'percentage', 'value' => '100']],
        'more than it costs' => ['registration', ['type' => 'fixed', 'value' => '60000']],
        'as big as the difference' => ['upgrade', ['type' => 'fixed', 'value' => '49010']],
    ]);

    it('leaves out what it is not for', function () {
        packageOfferPreview(['registration' => ['type' => 'percentage', 'value' => '50'], 'upgrade' => null])
            ->assertJsonPath('0.upgrades', []);
    });
});

describe('the audit log', function () {
    it('names who set, changed and ended it, with the prices before and after', function () {
        packageOfferSave();
        packageOfferSave(['registration' => packageOfferOff('40')]);
        $this->delete(route('admin.coupons.discounts.end', $this->package));

        $entries = AuditLog::query()->where('action', 'like', 'package.offer%')->orderBy('id')->get();

        expect($entries->pluck('action')->all())->toBe([ManagePackageOffer::SAVED, ManagePackageOffer::SAVED, ManagePackageOffer::ENDED])
            ->and($entries->pluck('actor_id')->unique()->all())->toBe([$this->admin->id])
            ->and($entries[1]->before['offer_price'])->toBe('25000.00')
            ->and($entries[1]->after['offer_price'])->toBe('30000.00')
            ->and($entries[1]->after['offer_upgrade_percent'])->toBe('50.00')
            ->and($entries[2]->after['offer_status'])->toBe('disabled');
    });

    it('records nothing when nothing about it changed', function () {
        packageOfferSet();

        packageOfferSave();

        expect(AuditLog::query()->where('action', ManagePackageOffer::SAVED)->exists())->toBeFalse();
    });

    it('records an offer starting and ending by itself, once each', function () {
        packageOfferSet(['offer_starts_at' => now()->addHour(), 'offer_ends_at' => now()->addHours(2), 'offer_logged_status' => 'scheduled']);
        $offers = app(ManagePackageOffer::class);

        expect($offers->recordClockChanges())->toBe(0);

        $this->travel(61)->minutes();
        expect($offers->recordClockChanges())->toBe(1)->and($offers->recordClockChanges())->toBe(0);

        $this->travel(61)->minutes();
        expect($offers->recordClockChanges())->toBe(1)->and($offers->recordClockChanges())->toBe(0);

        $entries = AuditLog::query()->where('action', 'like', 'package.offer%')->orderBy('id')->get();

        expect($entries->pluck('action')->all())->toBe([ManagePackageOffer::STARTED, ManagePackageOffer::EXPIRED])
            ->and($entries->pluck('actor_type')->unique()->all())->toBe(['system']);
    });

    it('records both when an offer came and went between two runs', function () {
        packageOfferSet(['offer_starts_at' => now()->addMinute(), 'offer_ends_at' => now()->addMinutes(3), 'offer_logged_status' => 'scheduled']);
        $this->travel(10)->minutes();

        expect(app(ManagePackageOffer::class)->recordClockChanges())->toBe(2);
    });
});
