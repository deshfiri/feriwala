<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\AssignCoupon;
use App\Domain\Billing\CouponValidator;
use App\Domain\Billing\Data\PackagePurchase;
use App\Domain\Billing\Enums\CouponMethod;
use App\Domain\Billing\Enums\CouponOverLimit;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponPackage;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Billing\Models\Payment;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * Coupon Management, release 2: package coupons (D124). A package's minimum
 * selling price, the purchases a coupon works on, the packages it is for,
 * coupons that apply themselves, and coupons on upgrades and renewals.
 */

function pkgCouponPackage(string $fee = '5000.00', ?string $minimum = '3000.00', ?string $renewal = null): Package
{
    return Package::create([
        'slug' => 'pkg-'.Str::lower(Str::random(8)),
        'name' => 'Plan '.$fee,
        'fee' => Money::fromDecimal($fee, Currency::BDT),
        'renewal_fee' => Money::fromDecimal($renewal ?? $fee, Currency::BDT),
        'minimum_price' => $minimum === null ? null : Money::fromDecimal($minimum, Currency::BDT),
        'renewal_frequency' => 'yearly',
        'validity_days' => 365,
        'grace_period_days' => 14,
        'required_deposit' => Money::zero(Currency::BDT),
        'minimum_balance' => Money::zero(Currency::BDT),
        'currency_code' => 'BDT',
        'is_active' => true,
        'is_public' => true,
    ]);
}

function pkgCouponCoupon(array $overrides = []): Coupon
{
    return Coupon::create(array_merge([
        'code' => 'PKG'.Str::upper(Str::random(6)),
        'name' => 'Package promotion',
        'discount_type' => DiscountType::Fixed,
        'value' => 0,
        'amount' => Money::fromDecimal('1000.00', Currency::BDT),
        'currency_code' => 'BDT',
        'applies_to' => CouponScope::PackageFee,
        'purchases' => [CouponPurchase::Activation->value],
        'per_account_limit' => null,
        'effective_from' => now()->subDay(),
        'is_active' => true,
    ], $overrides));
}

/**
 * An active account on `$package`, its term ending in `$days` (negative: ended).
 *
 * @return array{0: BusinessAccount, 1: UserPackage}
 */
function pkgCouponAccount(Package $package, int $days = 10, UserPackageStatus $status = UserPackageStatus::Active): array
{
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);

    $term = UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => $status,
        'source' => SubscriptionSource::Purchase,
        'started_at' => now()->subDays(365 - $days),
        'expires_at' => now()->addDays($days),
        'grace_ends_at' => now()->addDays($days + 14),
        'paid_fee' => $package->fee,
        'currency_code' => 'BDT',
        'terms' => SubscriptionTerms::capture($package)->toArray(),
        'terms_captured_at' => now(),
    ]);

    $account->forceFill(['current_user_package_id' => $term->id])->save();
    testBillingAddress($account->refresh());

    return [$account->refresh(), $term];
}

function pkgCouponGateway(): void
{
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    Http::fake(['*' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go'])]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00:00'));
    app(SettingsRepository::class)->define('billing.registration_fee', 'billing', SettingType::Money, '1000.00');
    $this->account = testBusinessAccount(AccountStatus::PackageSelectionPending);
});

describe('the minimum selling price', function () {
    it('lets no coupon work on a package until its minimum price is set', function () {
        $package = pkgCouponPackage(minimum: null);
        $coupon = pkgCouponCoupon();

        $outcome = app(CouponValidator::class)->validate($coupon->code, $this->account, $package, Money::fromDecimal('1000.00'), $package->fee);

        expect($outcome->isAccepted)->toBeFalse()
            ->and($outcome->reason)->toBe('billing.coupons.refused.not_on_package')
            // The partner is never told what the minimum is.
            ->and($outcome->message())->not->toContain('3000');
    });

    it('lowers a discount that would take the package below its minimum', function () {
        $package = pkgCouponPackage('5000.00', '4500.00');
        $coupon = pkgCouponCoupon();

        $outcome = app(CouponValidator::class)->validate($coupon->code, $this->account, $package, Money::fromDecimal('1000.00'), $package->fee);

        expect($outcome->isAccepted)->toBeTrue()
            ->and($outcome->discount?->toDecimal())->toBe('500.00')
            ->and($outcome->requested?->toDecimal())->toBe('1000.00')
            ->and($outcome->protection['most_off'])->toBe('500.00');
    });

    it('refuses it instead when the coupon says so', function () {
        $package = pkgCouponPackage('5000.00', '4500.00');
        $coupon = pkgCouponCoupon(['over_limit' => CouponOverLimit::Refuse]);

        expect(app(CouponValidator::class)->validate($coupon->code, $this->account, $package, Money::fromDecimal('1000.00'), $package->fee)->reason)
            ->toBe('billing.coupons.refused.not_on_package');
    });

    it('never holds the registration fee to the package\'s minimum', function () {
        $package = pkgCouponPackage('5000.00', '5000.00');
        $registration = pkgCouponCoupon(['applies_to' => CouponScope::RegistrationFee, 'amount' => Money::fromDecimal('1500.00', Currency::BDT)]);

        // The 1,000 registration fee may all go; the package fee is at its minimum.
        expect(app(CouponValidator::class)->validate($registration->code, $this->account, $package, Money::fromDecimal('1000.00'), $package->fee)->discount?->toDecimal())
            ->toBe('1000.00');
    });

    it('keeps the package fee\'s share of a both-fees discount above the minimum', function () {
        $package = pkgCouponPackage('5000.00', '4500.00');
        $both = pkgCouponCoupon(['applies_to' => CouponScope::Fees, 'amount' => Money::fromDecimal('1000.00', Currency::BDT)]);

        // The package fee carries 5/6 of a discount on 6,000: 500 × 6000 ÷ 5000 = 600.
        expect(app(CouponValidator::class)->validate($both->code, $this->account, $package, Money::fromDecimal('1000.00'), $package->fee)->discount?->toDecimal())
            ->toBe('600.00');
    });

    it('refuses a package already priced below its minimum, and lists it for staff', function () {
        $package = pkgCouponPackage('5000.00', '6000.00');
        pkgCouponPackage('5000.00', null);
        $coupon = pkgCouponCoupon();

        expect(app(CouponValidator::class)->validate($coupon->code, $this->account, $package, Money::fromDecimal('1000.00'), $package->fee)->reason)
            ->toBe('billing.coupons.refused.not_on_package');

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->get(route('admin.coupons.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pricing', 2)
                ->where('pricing.0.problem', 'below')
                ->where('pricing.1.problem', 'missing'));
    });

    it('is set on the package form', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $package = pkgCouponPackage(minimum: null);

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->patch(route('admin.packages.update', $package), [
                'name' => $package->name, 'slug' => $package->slug, 'fee' => '5000.00',
                'renewal_fee' => '5000.00', 'renewal_frequency' => 'yearly', 'required_deposit' => '0.00', 'minimum_balance' => '0.00',
                'minimum_price' => '3500.50', 'currency_code' => 'BDT', 'is_active' => true, 'is_public' => true,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        expect($package->refresh()->minimum_price?->toDecimal())->toBe('3500.50');
    });
});

describe('which purchases and packages a coupon is for', function () {
    it('keeps a new-package coupon off renewals, and a renewal coupon off new packages', function () {
        $package = pkgCouponPackage();
        $new = pkgCouponCoupon();
        $renewal = pkgCouponCoupon(['purchases' => [CouponPurchase::Renewal->value]]);
        $coupons = app(CouponValidator::class);
        $renewing = PackagePurchase::renewal($package, $package->fee, afterExpiry: false);

        expect($coupons->validateForPackage($new->code, $this->account, $renewing)->reason)->toBe('billing.coupons.refused.not_for_purchase')
            ->and($coupons->validateForPackage($renewal->code, $this->account, $renewing)->isAccepted)->toBeTrue()
            ->and($coupons->validate($renewal->code, $this->account, $package, Money::fromDecimal('1000.00'), $package->fee)->reason)
            ->toBe('billing.coupons.refused.not_for_purchase');
    });

    it('reads a renewal after the term ran out as the partner coming back', function () {
        $package = pkgCouponPackage();
        $back = pkgCouponCoupon(['purchases' => [CouponPurchase::Reactivation->value]]);
        $coupons = app(CouponValidator::class);

        expect($coupons->validateForPackage($back->code, $this->account, PackagePurchase::renewal($package, $package->fee, afterExpiry: true))->isAccepted)->toBeTrue()
            ->and($coupons->validateForPackage($back->code, $this->account, PackagePurchase::renewal($package, $package->fee, afterExpiry: false))->isAccepted)->toBeFalse();
    });

    it('keeps to its chosen packages and off its kept-out ones', function () {
        $chosen = pkgCouponPackage();
        $other = pkgCouponPackage();
        $only = pkgCouponCoupon();
        CouponPackage::create(['coupon_id' => $only->id, 'package_id' => $chosen->id, 'rule' => CouponPackage::INCLUDE]);
        $kept = pkgCouponCoupon();
        CouponPackage::create(['coupon_id' => $kept->id, 'package_id' => $chosen->id, 'rule' => CouponPackage::EXCLUDE]);
        $coupons = app(CouponValidator::class);
        $fee = Money::fromDecimal('1000.00');

        expect($coupons->validate($only->code, $this->account, $chosen, $fee, $chosen->fee)->isAccepted)->toBeTrue()
            ->and($coupons->validate($only->code, $this->account, $other, $fee, $other->fee)->reason)->toBe('billing.coupons.refused.other_package')
            ->and($coupons->validate($kept->code, $this->account, $chosen, $fee, $chosen->fee)->reason)->toBe('billing.coupons.refused.other_package')
            ->and($coupons->validate($kept->code, $this->account, $other, $fee, $other->fee)->isAccepted)->toBeTrue();
    });

    it('saves purchases, package lists and automatic from the admin form', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $chosen = pkgCouponPackage();
        $kept = pkgCouponPackage();

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->post(route('admin.coupons.store'), [
            'code' => 'COMEBACK', 'type' => 'percent', 'value' => '20', 'applies_to' => 'package_fee',
            'purchases' => ['renewal', 'reactivation'],
            'included_packages' => [$chosen->slug], 'excluded_packages' => [$kept->slug],
            'automatic' => true, 'priority' => 5,
        ])->assertSessionHasNoErrors();

        $coupon = Coupon::query()->withCode('COMEBACK')->sole();

        expect($coupon->purchases)->toBe(['renewal', 'reactivation'])
            ->and($coupon->automatic)->toBeTrue()
            ->and($coupon->priority)->toBe(5)
            ->and($coupon->packageRules()->pluck('rule', 'package_id')->all())->toBe([$chosen->id => 'include', $kept->id => 'exclude']);

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->post(route('admin.coupons.store'), [
            'code' => 'NOWHERE', 'type' => 'percent', 'value' => '20', 'applies_to' => 'package_fee', 'purchases' => [],
        ])->assertSessionHasErrors('purchases');
    });
});

describe('coupons that apply themselves', function () {
    beforeEach(function () {
        $this->package = pkgCouponPackage('5000.00', '0.00');
        $this->actingAs($this->account->owner)->post(route('packages.select', $this->package));
    });

    it('shows the best automatic coupon without a code, and stops when it is removed', function () {
        pkgCouponCoupon(['code' => 'SMALL', 'automatic' => true, 'amount' => Money::fromDecimal('300.00', Currency::BDT)]);
        pkgCouponCoupon(['code' => 'BIG', 'automatic' => true, 'amount' => Money::fromDecimal('700.00', Currency::BDT)]);
        pkgCouponCoupon(['code' => 'TYPEDONLY', 'amount' => Money::fromDecimal('900.00', Currency::BDT)]);

        $this->actingAs($this->account->owner)->get(route('checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('coupon.code', 'BIG')
                ->where('coupon.automatic', true)
                ->where('coupon.discount.amount', '700.00'));

        $this->actingAs($this->account->owner)->post(route('checkout.coupon'), ['code' => '']);

        $this->actingAs($this->account->owner)->get(route('checkout.show'))
            ->assertInertia(fn (Assert $page) => $page->where('coupon', null));
    });

    it('holds an automatic coupon as automatic when the partner pays', function () {
        testBillingAddress($this->account);
        pkgCouponGateway();
        pkgCouponCoupon(['code' => 'AUTO', 'automatic' => true]);

        $this->actingAs($this->account->owner)->post(route('checkout.pay'), ['gateway' => 'sslcommerz']);

        $hold = CouponRedemption::query()->sole();

        expect($hold->method)->toBe(CouponMethod::Automatic)
            ->and($hold->amount->toDecimal())->toBe('1000.00')
            ->and($hold->snapshot['protection']['purchase'])->toBe('activation');
    });

    it('asks again rather than charge more when the coupon ends while the page is open', function () {
        testBillingAddress($this->account);
        pkgCouponGateway();
        $coupon = pkgCouponCoupon(['code' => 'ENDING']);
        $owner = $this->account->owner;

        $this->actingAs($owner)->post(route('checkout.coupon'), ['code' => 'ENDING']);
        $shown = $this->actingAs($owner)->get(route('checkout.show'))->inertiaProps('quote.total.amount');
        $coupon->forceFill(['effective_until' => now()->subMinute()])->save();

        $this->actingAs($owner)->from(route('checkout.show'))
            ->post(route('checkout.pay'), ['gateway' => 'sslcommerz', 'shown_total' => $shown])
            ->assertRedirect(route('checkout.show'))
            ->assertSessionHasErrors(['coupon' => __('billing.coupons.refused.expired').' '.__('billing.coupons.total_changed')]);

        expect(Payment::query()->count())->toBe(0);

        // The page now shows the full total, and paying that one goes through.
        $full = $this->actingAs($owner)->get(route('checkout.show'))->inertiaProps('quote.total.amount');

        $this->actingAs($owner)->post(route('checkout.pay'), ['gateway' => 'sslcommerz', 'shown_total' => $full])
            ->assertSessionDoesntHaveErrors('coupon');

        expect(Payment::query()->sole()->amount->toDecimal())->toBe($full)
            ->and((float) $full)->toBeGreaterThan((float) $shown);
    });

    it('offers the codes staff gave the partner', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $given = pkgCouponCoupon(['code' => 'FORYOU', 'assigned_only' => true]);
        app(AssignCoupon::class)->handle(testPlatformStaff(PlatformRole::SuperAdmin), $given, [$this->account->id]);

        $this->actingAs($this->account->owner)->get(route('checkout.show'))
            ->assertInertia(fn (Assert $page) => $page->where('given_coupons.0.code', 'FORYOU'));
    });
});

describe('coupons on renewals and upgrades', function () {
    it('takes a renewal coupon off the renewal fee and holds it at payment', function () {
        $package = pkgCouponPackage('5000.00', '3000.00', renewal: '4000.00');
        [$account] = pkgCouponAccount($package, days: 10);
        $coupon = pkgCouponCoupon(['code' => 'RENEW', 'purchases' => ['renewal']]);
        pkgCouponGateway();

        $this->actingAs($account->owner)->post(route('subscription.renew.coupon'), ['code' => 'renew']);

        $this->actingAs($account->owner)->get(route('subscription.renew.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('coupon.accepted', true)
                ->where('coupon.discount.amount', '1000.00')
                ->where('quote.total.amount', '3000.00'));

        $this->actingAs($account->owner)->post(route('subscription.renew.pay'), ['gateway' => 'sslcommerz']);

        $hold = CouponRedemption::query()->sole();

        expect($hold->coupon_id)->toBe($coupon->id)
            ->and($hold->snapshot['protection']['purchase'])->toBe('renewal')
            ->and($hold->payment?->amount->toDecimal())->toBe('3000.00');
    });

    it('asks again on a renewal and an upgrade too when their coupon has ended', function () {
        $small = pkgCouponPackage('5000.00', '3000.00', renewal: '4000.00');
        $large = pkgCouponPackage('9000.00', '3000.00');
        [$account] = pkgCouponAccount($small, days: 10);
        testBillingAddress($account);
        pkgCouponGateway();
        $coupon = pkgCouponCoupon(['code' => 'BOTH', 'purchases' => ['renewal', 'upgrade']]);
        $owner = $account->owner;

        $this->actingAs($owner)->post(route('subscription.renew.coupon'), ['code' => 'BOTH']);
        $this->actingAs($owner)->post(route('subscription.change.coupon'), ['code' => 'BOTH']);
        $renewal = $this->actingAs($owner)->get(route('subscription.renew.show'))->inertiaProps('quote.total.amount');
        $upgrade = $this->actingAs($owner)->get(route('subscription.change.checkout', $large->slug))->inertiaProps('quote.total.amount');
        $coupon->forceFill(['effective_until' => now()->subMinute()])->save();

        $this->actingAs($owner)->post(route('subscription.renew.pay'), ['gateway' => 'sslcommerz', 'shown_total' => $renewal])
            ->assertSessionHasErrors('coupon');
        $this->actingAs($owner)->post(route('subscription.change.store'), ['package' => $large->slug, 'gateway' => 'sslcommerz', 'shown_total' => $upgrade])
            ->assertSessionHasErrors('coupon');

        expect(Payment::query()->count())->toBe(0);
    });

    it('takes an upgrade coupon only off what is still owed after the credit', function () {
        $small = pkgCouponPackage('5000.00', '0.00');
        $large = pkgCouponPackage('9000.00', '7000.00');
        [$account] = pkgCouponAccount($small, days: 180);
        pkgCouponCoupon(['code' => 'UPNOW', 'purchases' => ['upgrade'], 'amount' => Money::fromDecimal('5000.00', Currency::BDT)]);

        $this->actingAs($account->owner)->post(route('subscription.change.coupon'), ['code' => 'UPNOW']);

        $this->actingAs($account->owner)->get(route('subscription.change.index'))
            ->assertInertia(function (Assert $page) use ($large) {
                $option = collect($page->toArray()['props']['options'])->firstWhere('slug', $large->slug);

                // 9,000 less the credit for unused time; the coupon may take the
                // package no lower than its 7,000 minimum: 2,000 at most.
                expect($option['coupon']['accepted'])->toBeTrue()
                    ->and($option['coupon']['discount']['amount'])->toBe('2000.00')
                    ->and(bccomp($option['quote']['total']['amount'], '0', 2))->toBeGreaterThanOrEqual(0);

                return $page;
            });
    });

    it('lets the app send a coupon with a renewal', function () {
        $package = pkgCouponPackage('5000.00', '3000.00');
        [$account] = pkgCouponAccount($package, days: 10);
        pkgCouponCoupon(['code' => 'APPRENEW', 'purchases' => ['renewal']]);

        Sanctum::actingAs($account->owner);

        $this->getJson(route('mobile.v1.packages.subscription.renew.show', ['coupon' => 'APPRENEW']))
            ->assertOk()
            ->assertJsonPath('coupon.accepted', true)
            ->assertJsonPath('coupon.discount.amount', '1000.00');
    });
});
