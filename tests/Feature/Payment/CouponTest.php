<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\ReserveCoupon;
use App\Domain\Billing\Actions\SettleCouponRedemption;
use App\Domain\Billing\CouponValidator;
use App\Domain\Billing\Data\WholesalePurchase;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Billing\Models\Payment;
use App\Domain\Package\Models\Package;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Coupons and promotional discounts (P1-46, §9).
 *
 * A code is held when somebody commits to paying, used when the money arrives,
 * and given back if it never does. Looking at a checkout page must not spend it.
 */

function couponTestCoupon(array $overrides = []): Coupon
{
    return Coupon::create(array_merge([
        'code' => 'SAVE'.Str::upper(Str::random(6)),
        'name' => 'Launch promotion',
        'discount_type' => DiscountType::Percentage,
        'value' => 1000,
        'currency_code' => 'BDT',
        'applies_to' => CouponScope::Fees,
        'per_account_limit' => 1,
        'effective_from' => now()->subDay(),
        'is_active' => true,
    ], $overrides));
}

function couponTestPayment(BusinessAccount $account): Payment
{
    return Payment::create([
        'business_account_id' => $account->id,
        'purpose' => PaymentPurpose::Activation,
        'status' => PaymentStatus::Draft,
        'amount' => Money::fromDecimal('5400.00', Currency::BDT),
        'currency_code' => 'BDT',
    ]);
}

/**
 * The undiscounted fees a coupon is worked out against: 1,000 + 5,000 taka.
 *
 * @return array<int, Money>
 */
function couponTestFees(): array
{
    return [Money::fromDecimal('1000.00', Currency::BDT), Money::fromDecimal('5000.00', Currency::BDT)];
}

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->define('billing.registration_fee', 'billing', SettingType::Money, '1000.00');
    $settings->define('billing.gateway_charge_percent', 'billing', SettingType::Decimal, '0');
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    $this->account = testBusinessAccount(AccountStatus::PackageSelectionPending);
    testBillingAddress($this->account);
    $this->applicant = $this->account->owner;

    $this->package = Package::create([
        'name' => 'Growth',
        'slug' => 'growth',
        'fee' => Money::fromDecimal('5000.00', Currency::BDT),
        // Coupons need a minimum selling price (D124); nothing is held back here.
        'minimum_price' => Money::fromDecimal('0.00', Currency::BDT),
        'validity_days' => 365,
    ]);
});

describe('what a coupon is worth', function () {
    it('works the discount out against the fees its scope names', function () {
        // §9 keeps the two fees separate, so a coupon for one of them is worked
        // out against that one alone — otherwise "20% off the package fee"
        // would quietly discount the registration fee too.
        $coupon = couponTestCoupon(['applies_to' => CouponScope::PackageFee, 'value' => 2000]);

        $outcome = app(CouponValidator::class)->validate(
            $coupon->code,
            $this->account,
            $this->package,
            ...couponTestFees(),
        );

        expect($outcome->isAccepted)->toBeTrue()
            // 20% of the package fee alone, not of the 600,000 total.
            ->and($outcome->discount?->toDecimal())->toBe('1000.00');
    });

    it('rounds a percentage down', function () {
        // Never a unit more generous than the rate says.
        $coupon = couponTestCoupon(['value' => 1234, 'applies_to' => CouponScope::PackageFee]);

        $outcome = app(CouponValidator::class)->validate(
            $coupon->code,
            $this->account,
            $this->package,
            Money::zero(Currency::BDT),
            Money::fromDecimal('9.99', Currency::BDT),
        );

        // 9.99 × 12.34% = 1.2328…
        expect($outcome->discount?->toDecimal())->toBe('1.23');
    });

    it('takes a fixed amount off as given', function () {
        $coupon = couponTestCoupon([
            'discount_type' => DiscountType::Fixed,
            'value' => 0,
            'amount' => Money::fromDecimal('750.00', Currency::BDT),
        ]);

        $outcome = app(CouponValidator::class)
            ->validate($coupon->code, $this->account, $this->package, ...couponTestFees());

        expect($outcome->discount?->toDecimal())->toBe('750.00');
    });

    it('caps a percentage at the configured maximum', function () {
        $coupon = couponTestCoupon(['value' => 5000, 'maximum_discount' => Money::fromDecimal('500.00', Currency::BDT)]);

        $outcome = app(CouponValidator::class)
            ->validate($coupon->code, $this->account, $this->package, ...couponTestFees());

        expect($outcome->discount?->toDecimal())->toBe('500.00');
    });

    it('never discounts more than the base', function () {
        // A coupon cannot turn a sale into a payout.
        $coupon = couponTestCoupon(['discount_type' => DiscountType::Fixed, 'value' => 0, 'amount' => Money::fromDecimal('90000.00', Currency::BDT)]);

        $outcome = app(CouponValidator::class)
            ->validate($coupon->code, $this->account, $this->package, ...couponTestFees());

        expect($outcome->discount?->toDecimal())->toBe('6000.00');
    });

    it('is case-insensitive about the code somebody typed', function () {
        // A code read off a poster arrives with whatever capitals the reader used.
        $coupon = couponTestCoupon(['code' => 'LAUNCH25']);

        $outcome = app(CouponValidator::class)
            ->validate('  launch25 ', $this->account, $this->package, ...couponTestFees());

        expect($outcome->isAccepted)->toBeTrue()
            ->and($outcome->coupon?->id)->toBe($coupon->id);
    });
});

describe('refusing a code, and saying why', function () {
    it('names the cause rather than saying "not valid"', function () {
        /*
         * "That code ended on 30 June" and "that code is for a different
         * package" are different problems with different next steps.
         */
        $validator = app(CouponValidator::class);

        $cases = [
            'billing.coupons.refused.unknown' => 'NOTACODE',
            'billing.coupons.refused.expired' => couponTestCoupon([
                'effective_from' => now()->subDays(30),
                'effective_until' => now()->subDay(),
            ])->code,
            'billing.coupons.refused.not_started' => couponTestCoupon([
                'effective_from' => now()->addDay(),
            ])->code,
            'billing.coupons.refused.other_package' => couponTestCoupon([
                'package_id' => Package::create([
                    'name' => 'Enterprise',
                    'slug' => 'enterprise',
                    'fee' => Money::fromDecimal('9000.00', Currency::BDT),
                ])->id,
            ])->code,
            'billing.coupons.refused.minimum_spend' => couponTestCoupon([
                'minimum_spend' => Money::fromDecimal('9000.00', Currency::BDT),
            ])->code,
        ];

        foreach ($cases as $expected => $code) {
            $outcome = $validator->validate($code, $this->account, $this->package, ...couponTestFees());

            expect($outcome->isAccepted)->toBeFalse()
                ->and($outcome->reason)->toBe($expected);
        }
    });

    it('refuses a withdrawn coupon', function () {
        $coupon = couponTestCoupon(['is_active' => false]);

        $outcome = app(CouponValidator::class)
            ->validate($coupon->code, $this->account, $this->package, ...couponTestFees());

        expect($outcome->isAccepted)->toBeFalse();
    });

    it('refuses one this account has already used', function () {
        $coupon = couponTestCoupon(['per_account_limit' => 1]);

        CouponRedemption::create([
            'coupon_id' => $coupon->id,
            'business_account_id' => $this->account->id,
            'status' => RedemptionStatus::Redeemed,
            'amount' => Money::fromDecimal('500.00', Currency::BDT),
            'currency_code' => 'BDT',
            'redeemed_at' => now(),
        ]);

        $outcome = app(CouponValidator::class)
            ->validate($coupon->code, $this->account, $this->package, ...couponTestFees());

        expect($outcome->reason)->toBe('billing.coupons.refused.already_used');
    });

    it('refuses one that has been fully used', function () {
        $coupon = couponTestCoupon(['usage_limit' => 2, 'redeemed_count' => 2]);

        $outcome = app(CouponValidator::class)
            ->validate($coupon->code, $this->account, $this->package, ...couponTestFees());

        expect($outcome->reason)->toBe('billing.coupons.refused.exhausted');
    });

    it('does not let a released hold keep an account out', function () {
        // A checkout that was abandoned is not a use, and the applicant has to
        // be able to come back and try again.
        $coupon = couponTestCoupon(['per_account_limit' => 1]);
        $payment = couponTestPayment($this->account);

        app(ReserveCoupon::class)->handle($coupon, $this->account, $payment, Money::fromDecimal('600.00', Currency::BDT));
        app(SettleCouponRedemption::class)->release($payment);

        $outcome = app(CouponValidator::class)
            ->validate($coupon->code, $this->account, $this->package, ...couponTestFees());

        expect($outcome->isAccepted)->toBeTrue();
    });
});

describe('holding and spending a use', function () {
    it('holds rather than redeems when a payment is recorded', function () {
        $coupon = couponTestCoupon(['usage_limit' => 5]);
        $payment = couponTestPayment($this->account);

        $reservation = app(ReserveCoupon::class)->handle(
            $coupon,
            $this->account,
            $payment,
            Money::fromDecimal('600.00', Currency::BDT),
        );

        expect($reservation->status)->toBe(RedemptionStatus::Reserved)
            // A hold occupies a slot, or two checkouts could both spend the last.
            ->and($coupon->refresh()->redeemed_count)->toBe(1);
    });

    it('holds once however many times the form is submitted', function () {
        $coupon = couponTestCoupon();
        $payment = couponTestPayment($this->account);
        $reserve = app(ReserveCoupon::class);

        $first = $reserve->handle($coupon, $this->account, $payment, Money::fromDecimal('600.00', Currency::BDT));
        $second = $reserve->handle($coupon, $this->account, $payment, Money::fromDecimal('600.00', Currency::BDT));

        expect($second->id)->toBe($first->id)
            ->and($coupon->refresh()->redeemed_count)->toBe(1);
    });

    it('refuses to hold the last slot twice', function () {
        // Re-checked inside the lock, not trusted from the render that offered it.
        $coupon = couponTestCoupon(['usage_limit' => 1]);
        $reserve = app(ReserveCoupon::class);

        $reserve->handle($coupon, $this->account, couponTestPayment($this->account), Money::fromDecimal('600.00', Currency::BDT));

        $other = testBusinessAccount(AccountStatus::PaymentPending);

        expect(fn () => $reserve->handle(
            $coupon->refresh(),
            $other,
            couponTestPayment($other),
            Money::fromDecimal('600.00', Currency::BDT),
        ))->toThrow(RuntimeException::class);
    });

    it('refuses a hold on a coupon whose window closed while the page was open', function () {
        $coupon = couponTestCoupon();
        $payment = couponTestPayment($this->account);

        $coupon->forceFill(['is_active' => false])->save();

        expect(fn () => app(ReserveCoupon::class)->handle(
            $coupon,
            $this->account,
            $payment,
            Money::fromDecimal('600.00', Currency::BDT),
        ))->toThrow(RuntimeException::class);
    });

    it('turns the hold into a use when the money arrives', function () {
        $coupon = couponTestCoupon();
        $payment = couponTestPayment($this->account);

        app(ReserveCoupon::class)->handle($coupon, $this->account, $payment, Money::fromDecimal('600.00', Currency::BDT));
        app(SettleCouponRedemption::class)->redeem($payment);

        $redemption = CouponRedemption::query()->firstOrFail();

        expect($redemption->status)->toBe(RedemptionStatus::Redeemed)
            ->and($redemption->redeemed_at)->not->toBeNull()
            ->and($coupon->refresh()->redeemed_count)->toBe(1);
    });

    it('gives the slot back when the checkout never pays', function () {
        $coupon = couponTestCoupon(['usage_limit' => 1]);
        $payment = couponTestPayment($this->account);

        app(ReserveCoupon::class)->handle($coupon, $this->account, $payment, Money::fromDecimal('600.00', Currency::BDT));
        app(SettleCouponRedemption::class)->release($payment);

        $redemption = CouponRedemption::query()->firstOrFail();

        expect($redemption->status)->toBe(RedemptionStatus::Released)
            // Kept, not deleted: "tried in March and did not pay" is worth seeing.
            ->and($redemption->released_at)->not->toBeNull()
            ->and($coupon->refresh()->redeemed_count)->toBe(0);
    });

    it('settles once however many times the gateway says so', function () {
        $coupon = couponTestCoupon(['usage_limit' => 1]);
        $payment = couponTestPayment($this->account);
        $settle = app(SettleCouponRedemption::class);

        app(ReserveCoupon::class)->handle($coupon, $this->account, $payment, Money::fromDecimal('600.00', Currency::BDT));

        $settle->release($payment);
        $settle->release($payment);

        // A slot given back twice would inflate the coupon's remaining uses.
        expect($coupon->refresh()->redeemed_count)->toBe(0);
    });

    it('will not redeem a hold that was already released', function () {
        $coupon = couponTestCoupon();
        $payment = couponTestPayment($this->account);
        $settle = app(SettleCouponRedemption::class);

        app(ReserveCoupon::class)->handle($coupon, $this->account, $payment, Money::fromDecimal('600.00', Currency::BDT));
        $settle->release($payment);
        $settle->redeem($payment);

        expect(CouponRedemption::query()->firstOrFail()->status)
            ->toBe(RedemptionStatus::Released);
    });
});

describe('the checkout', function () {
    beforeEach(function () {
        $this->actingAs($this->applicant)->post(route('packages.select', $this->package));
    });

    it('shows the discount once a code is applied, and holds nothing', function () {
        // §9: a code is not spent because a checkout page was opened.
        $coupon = couponTestCoupon(['value' => 1000]);

        $this->actingAs($this->applicant)
            ->post(route('checkout.coupon'), ['code' => $coupon->code])
            ->assertRedirect();

        $this->actingAs($this->applicant)
            ->get(route('checkout.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('onboarding/checkout')
                ->where('coupon.accepted', true)
                // 10% of the 6,000.00 in fees.
                ->where('coupon.discount.amount', '600.00')
                ->where('quote.total.amount', '5400.00'),
            );

        expect(CouponRedemption::query()->count())->toBe(0)
            ->and($coupon->refresh()->redeemed_count)->toBe(0);
    });

    it('keeps the discount as its own line', function () {
        /*
         * §9 stores each amount separately for reports, invoices,
         * reconciliation, the ledger, refunds and revenue analysis — a netted
         * total answers none of those.
         */
        $coupon = couponTestCoupon(['value' => 1000]);

        $this->actingAs($this->applicant)->post(route('checkout.coupon'), ['code' => $coupon->code]);

        $this->actingAs($this->applicant)
            ->get(route('checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('quote.lines.0.type', 'registration_fee')
                ->where('quote.lines.1.type', 'package_fee')
                ->where('quote.lines.2.type', 'discount')
                ->where('quote.lines.2.amount.amount', '600.00')
                ->where('quote.lines.2.is_deduction', true),
            );
    });

    it('tells the applicant why a code was refused', function () {
        couponTestCoupon(['code' => 'GONE', 'effective_until' => now()->subDay()]);

        $this->actingAs($this->applicant)->post(route('checkout.coupon'), ['code' => 'GONE']);

        $this->actingAs($this->applicant)
            ->get(route('checkout.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('coupon.accepted', false)
                ->whereNot('coupon.reason', null)
                // Refused means not applied: the total is the undiscounted one.
                ->where('quote.total.amount', '6000.00'),
            );
    });

    it('clears the code when the field is submitted empty', function () {
        $coupon = couponTestCoupon();

        $this->actingAs($this->applicant)->post(route('checkout.coupon'), ['code' => $coupon->code]);
        $this->actingAs($this->applicant)->post(route('checkout.coupon'), ['code' => '']);

        $this->actingAs($this->applicant)
            ->get(route('checkout.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('coupon', null)
                ->where('quote.total.amount', '6000.00'),
            );
    });

    it('holds the coupon and charges the discounted amount when the payment is recorded', function () {
        Http::fake([
            '*' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go']),
        ]);

        $coupon = couponTestCoupon(['value' => 1000, 'usage_limit' => 1]);

        $this->actingAs($this->applicant)->post(route('checkout.coupon'), ['code' => $coupon->code]);
        $this->actingAs($this->applicant)->post(route('checkout.pay'), ['gateway' => 'sslcommerz']);

        $payment = Payment::query()->firstOrFail();

        expect($payment->amount->toDecimal())->toBe('5400.00')
            ->and($coupon->refresh()->redeemed_count)->toBe(1);

        $redemption = CouponRedemption::query()->firstOrFail();

        expect($redemption->status)->toBe(RedemptionStatus::Reserved)
            ->and($redemption->payment_id)->toBe($payment->id)
            // Snapshotted: the coupon can be edited afterwards and this still
            // has to reconcile with the allocation it produced.
            ->and($redemption->amount->toDecimal())->toBe('600.00');
    });

    it('charges the full amount when the last slot went while the page was open', function () {
        /*
         * The code is revalidated at payment, not honoured from the render that
         * offered it. Charging a discounted total against a coupon somebody else
         * has since taken would be revenue given away twice.
         */
        Http::fake([
            '*' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go']),
        ]);

        $coupon = couponTestCoupon(['value' => 1000, 'usage_limit' => 1]);

        $this->actingAs($this->applicant)->post(route('checkout.coupon'), ['code' => $coupon->code]);

        $other = testBusinessAccount(AccountStatus::PaymentPending);
        $taken = couponTestPayment($other);
        app(ReserveCoupon::class)->handle($coupon, $other, $taken, Money::fromDecimal('600.00', Currency::BDT));

        $this->actingAs($this->applicant)->post(route('checkout.pay'), ['gateway' => 'sslcommerz']);

        $payment = Payment::query()->where('business_account_id', $this->account->id)->firstOrFail();

        expect($payment->amount->toDecimal())->toBe('6000.00')
            // Still the one hold the other account took, and no second.
            ->and($coupon->refresh()->redeemed_count)->toBe(1)
            ->and(CouponRedemption::query()->where('payment_id', $payment->id)->exists())->toBeFalse();
    });
});

describe('package coupons, back for the package payment (D118)', function () {
    it('accepts a code on the package checkout, and refuses every wholesale code while wholesale coupons are switched off', function () {
        config()->set('payment.platform_coupons', false);
        config()->set('payment.package_coupons', true);
        couponTestCoupon(['code' => 'LAUNCH']);

        expect(app(CouponValidator::class)->validate('LAUNCH', $this->account, $this->package, ...couponTestFees())->isAccepted)->toBeTrue()
            ->and(app(CouponValidator::class)->validateForWholesale('LAUNCH', $this->account, new WholesalePurchase([], Money::zero(Currency::BDT), Currency::BDT))->reason)->toBe('billing.coupons.refused.unknown')
            // Wholesale coupons are back on by default (D124), with profit protection.
            ->and((require config_path('payment.php'))['platform_coupons'])->toBeTrue();
    });

    it('takes a fixed amount off in Taka, as typed', function () {
        $coupon = couponTestCoupon(['discount_type' => DiscountType::Fixed, 'value' => 0, 'amount' => Money::fromDecimal('250.50', Currency::BDT)]);

        expect(app(CouponValidator::class)->validate($coupon->code, $this->account, $this->package, ...couponTestFees())->discount?->toDecimal())->toBe('250.50');
    });
});

describe('issuing package coupons from the admin panel', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    });

    it('lists the package coupons with their figures, never a wholesale one', function () {
        couponTestCoupon(['code' => 'WELCOME', 'redeemed_count' => 3]);
        couponTestCoupon(['code' => 'BULK', 'applies_to' => CouponScope::WholesaleOrder]);
        couponTestCoupon(['code' => 'OLD', 'is_active' => false]);

        $this->actingAs($this->admin)->get(route('admin.coupons.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/coupons/index')
                ->has('coupons.data', 2)
                ->where('figures.on', 1)
                ->where('figures.uses', 3)
                ->where('figures.ended', 1)
                ->where('coupons.data.1.state', 'on')
                ->where('can.create', true));
    });

    it('creates a percentage coupon for one package, and a fixed one in Taka', function () {
        $this->actingAs($this->admin)->post(route('admin.coupons.store'), [
            'code' => 'welcome20', 'type' => 'percent', 'value' => '12.5', 'applies_to' => 'package_fee',
            'package' => $this->package->slug, 'usage_limit' => 100, 'per_partner' => 1, 'max_discount' => '1000',
        ])->assertSessionHasNoErrors();

        $percent = Coupon::query()->withCode('WELCOME20')->sole();

        expect($percent->value)->toBe(1250)
            ->and($percent->amount)->toBeNull()
            ->and($percent->packageRules()->pluck('package_id')->all())->toBe([$this->package->id])
            ->and($percent->maximum_discount?->toDecimal())->toBe('1000.00')
            ->and($percent->applies_to)->toBe(CouponScope::PackageFee);

        $this->actingAs($this->admin)->post(route('admin.coupons.store'), [
            'code' => 'FLAT500', 'type' => 'fixed', 'value' => '500', 'applies_to' => 'fees',
        ])->assertSessionHasNoErrors();

        expect(Coupon::query()->withCode('FLAT500')->sole()->amount?->toDecimal())->toBe('500.00');
    });

    it('refuses a code already in use, an impossible percentage and a wholesale scope', function () {
        couponTestCoupon(['code' => 'TAKEN']);

        $this->actingAs($this->admin)->post(route('admin.coupons.store'), ['code' => 'taken', 'type' => 'percent', 'value' => '10', 'applies_to' => 'fees'])
            ->assertSessionHasErrors('code');
        $this->actingAs($this->admin)->post(route('admin.coupons.store'), ['code' => 'NEW', 'type' => 'percent', 'value' => '101', 'applies_to' => 'fees'])
            ->assertSessionHasErrors('value');
        $this->actingAs($this->admin)->post(route('admin.coupons.store'), ['code' => 'NEW', 'type' => 'percent', 'value' => '10', 'applies_to' => 'wholesale_order'])
            ->assertSessionHasErrors('applies_to');

        expect(Coupon::query()->count())->toBe(1);
    });

    it('changes a coupon and switches it off, which refuses the code', function () {
        $coupon = couponTestCoupon(['code' => 'EDITME']);

        $this->actingAs($this->admin)->put(route('admin.coupons.update', $coupon->public_id), [
            'code' => 'EDITME', 'name' => 'Eid', 'type' => 'fixed', 'value' => '300', 'applies_to' => 'package_fee',
        ])->assertSessionHasNoErrors();

        expect($coupon->refresh()->name)->toBe('Eid')->and($coupon->amount?->toDecimal())->toBe('300.00');

        $this->actingAs($this->admin)->patch(route('admin.coupons.toggle', $coupon->public_id), ['is_active' => false])
            ->assertSessionHasNoErrors();

        expect($coupon->refresh()->is_active)->toBeFalse()
            ->and(app(CouponValidator::class)->validate('EDITME', $this->account, $this->package, ...couponTestFees())->isAccepted)->toBeFalse();
    });

    it('is closed to staff who may not see coupons', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
            ->get(route('admin.coupons.index'))
            ->assertForbidden();
    });
});
