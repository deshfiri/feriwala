<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\AssignCoupon;
use App\Domain\Billing\Actions\ReleaseStrandedCouponHolds;
use App\Domain\Billing\Actions\ReserveCoupon;
use App\Domain\Billing\Actions\SettleCouponRedemption;
use App\Domain\Billing\CouponValidator;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Enums\CouponAudience;
use App\Domain\Billing\Enums\CouponMethod;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\CouponOverLimit;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponAssignment;
use App\Domain\Billing\Models\CouponEvent;
use App\Domain\Billing\Models\CouponPartner;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Billing\Models\CouponVersion;
use App\Domain\Billing\Models\Payment;
use App\Domain\Package\Models\Package;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Coupon Management (D124): budgets, partner rules, coupons staff give to
 * partners, versions, archiving and giving a use back after a full refund.
 * Every limit left empty is no limit, never ৳0.
 */

function couponMgmtCoupon(array $overrides = []): Coupon
{
    return Coupon::create(array_merge([
        'code' => 'MGMT'.Str::upper(Str::random(6)),
        'name' => 'Campaign',
        'discount_type' => DiscountType::Fixed,
        'value' => 0,
        'amount' => Money::fromDecimal('1000.00', Currency::BDT),
        'currency_code' => 'BDT',
        'applies_to' => CouponScope::Fees,
        'per_account_limit' => null,
        'effective_from' => now()->subDay(),
        'is_active' => true,
    ], $overrides));
}

function couponMgmtPayment(BusinessAccount $account, PaymentStatus $status = PaymentStatus::Draft, PaymentPurpose $purpose = PaymentPurpose::Activation): Payment
{
    return Payment::create([
        'business_account_id' => $account->id,
        'purpose' => $purpose,
        'status' => $status,
        'amount' => Money::fromDecimal('5000.00', Currency::BDT),
        'currency_code' => 'BDT',
    ]);
}

/** Check a code against the 1,000 + 5,000 taka fees. */
function couponMgmtCheck(Coupon $coupon, BusinessAccount $account, Package $package): CouponOutcome
{
    return app(CouponValidator::class)->validate(
        $coupon->code,
        $account,
        $package,
        Money::fromDecimal('1000.00', Currency::BDT),
        Money::fromDecimal('5000.00', Currency::BDT),
    );
}

/** Hold the coupon for a fresh payment by this account, as the checkout does. */
function couponMgmtHold(Coupon $coupon, BusinessAccount $account, Package $package): CouponRedemption
{
    $outcome = couponMgmtCheck($coupon, $account, $package);

    expect($outcome->isAccepted)->toBeTrue();

    return app(ReserveCoupon::class)->handle($coupon, $account, couponMgmtPayment($account), $outcome->discount, $outcome);
}

beforeEach(function () {
    app(SettingsRepository::class)->define('billing.registration_fee', 'billing', SettingType::Money, '1000.00');

    $this->account = testBusinessAccount(AccountStatus::PackageSelectionPending);
    $this->other = testBusinessAccount(AccountStatus::PackageSelectionPending);
    $this->package = Package::create([
        'name' => 'Growth',
        'slug' => 'growth',
        'fee' => Money::fromDecimal('5000.00', Currency::BDT),
        // Coupons need a minimum selling price (D124); nothing is held back here.
        'minimum_price' => Money::fromDecimal('0.00', Currency::BDT),
        'validity_days' => 365,
    ]);
});

describe('budgets', function () {
    it('treats an empty budget as no budget at all', function () {
        $coupon = couponMgmtCoupon();

        expect(couponMgmtCheck($coupon, $this->account, $this->package)->discount?->toDecimal())->toBe('1000.00');
    });

    it('lowers the discount to what the campaign budget has left', function () {
        $coupon = couponMgmtCoupon(['budget_total' => Money::fromDecimal('1500.00', Currency::BDT)]);

        couponMgmtHold($coupon, $this->other, $this->package);
        $outcome = couponMgmtCheck($coupon, $this->account, $this->package);

        expect($outcome->isAccepted)->toBeTrue()
            ->and($outcome->discount?->toDecimal())->toBe('500.00')
            ->and($outcome->requested?->toDecimal())->toBe('1000.00');
    });

    it('refuses the code instead when the coupon says so', function () {
        $coupon = couponMgmtCoupon([
            'budget_total' => Money::fromDecimal('1500.00', Currency::BDT),
            'over_limit' => CouponOverLimit::Refuse,
        ]);

        couponMgmtHold($coupon, $this->other, $this->package);

        expect(couponMgmtCheck($coupon, $this->account, $this->package)->reason)->toBe('billing.coupons.refused.budget');
    });

    it('keeps to the daily and per-partner budgets', function () {
        $daily = couponMgmtCoupon(['budget_daily' => Money::fromDecimal('1000.00', Currency::BDT)]);
        couponMgmtHold($daily, $this->other, $this->package);

        $perPartner = couponMgmtCoupon(['budget_per_partner' => Money::fromDecimal('1200.00', Currency::BDT)]);
        couponMgmtHold($perPartner, $this->account, $this->package);

        expect(couponMgmtCheck($daily, $this->account, $this->package)->reason)->toBe('billing.coupons.refused.budget')
            // This partner has 200 left of their own; another partner all of theirs.
            ->and(couponMgmtCheck($perPartner, $this->account, $this->package)->discount?->toDecimal())->toBe('200.00')
            ->and(couponMgmtCheck($perPartner, $this->other, $this->package)->discount?->toDecimal())->toBe('1000.00');
    });

    it('frees a budget when a hold is released', function () {
        $coupon = couponMgmtCoupon(['budget_total' => Money::fromDecimal('1000.00', Currency::BDT)]);
        $hold = couponMgmtHold($coupon, $this->other, $this->package);

        expect(couponMgmtCheck($coupon, $this->account, $this->package)->isAccepted)->toBeFalse();

        app(SettleCouponRedemption::class)->release($hold->payment);

        expect(couponMgmtCheck($coupon, $this->account, $this->package)->discount?->toDecimal())->toBe('1000.00');
    });

    it('refuses a hold the budget can no longer pay for, checked under the lock', function () {
        // Two checkouts were both shown the whole discount; only one may hold it.
        $coupon = couponMgmtCoupon(['budget_total' => Money::fromDecimal('1000.00', Currency::BDT)]);
        $first = couponMgmtCheck($coupon, $this->account, $this->package);
        $second = couponMgmtCheck($coupon, $this->other, $this->package);

        app(ReserveCoupon::class)->handle($coupon, $this->account, couponMgmtPayment($this->account), $first->discount, $first);

        expect(fn () => app(ReserveCoupon::class)->handle($coupon, $this->other, couponMgmtPayment($this->other), $second->discount, $second))
            ->toThrow(RuntimeException::class, 'That coupon has reached its limit.');

        expect(CouponRedemption::query()->count())->toBe(1);
    });
});

describe('who may use a coupon', function () {
    it('refuses a partner kept out, and anyone outside an only-these list', function () {
        $kept = couponMgmtCoupon();
        CouponPartner::create(['coupon_id' => $kept->id, 'business_account_id' => $this->account->id, 'rule' => CouponPartner::EXCLUDE]);

        $only = couponMgmtCoupon();
        CouponPartner::create(['coupon_id' => $only->id, 'business_account_id' => $this->other->id, 'rule' => CouponPartner::INCLUDE]);

        expect(couponMgmtCheck($kept, $this->account, $this->package)->reason)->toBe('billing.coupons.refused.not_for_account')
            ->and(couponMgmtCheck($kept, $this->other, $this->package)->isAccepted)->toBeTrue()
            ->and(couponMgmtCheck($only, $this->account, $this->package)->reason)->toBe('billing.coupons.refused.not_for_account')
            ->and(couponMgmtCheck($only, $this->other, $this->package)->isAccepted)->toBeTrue();
    });

    it('keeps a first-purchase coupon from a partner who bought before, and the reverse', function () {
        couponMgmtPayment($this->other, PaymentStatus::Paid);

        $first = couponMgmtCoupon(['audience' => CouponAudience::FirstPurchase]);
        $returning = couponMgmtCoupon(['audience' => CouponAudience::Returning]);

        expect(couponMgmtCheck($first, $this->account, $this->package)->isAccepted)->toBeTrue()
            ->and(couponMgmtCheck($first, $this->other, $this->package)->reason)->toBe('billing.coupons.refused.first_purchase_only')
            ->and(couponMgmtCheck($returning, $this->account, $this->package)->reason)->toBe('billing.coupons.refused.returning_only')
            ->and(couponMgmtCheck($returning, $this->other, $this->package)->isAccepted)->toBeTrue();
    });

    it('counts only purchases in the coupon\'s own module as buying before', function () {
        couponMgmtPayment($this->other, PaymentStatus::Paid, PaymentPurpose::WholesaleOrder);

        $first = couponMgmtCoupon(['audience' => CouponAudience::FirstPurchase]);

        expect(couponMgmtCheck($first, $this->other, $this->package)->isAccepted)->toBeTrue();
    });
});

describe('coupons staff give to partners', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    });

    it('lets only the partners it was given to use an assigned-only coupon', function () {
        $coupon = couponMgmtCoupon(['assigned_only' => true]);

        expect(couponMgmtCheck($coupon, $this->account, $this->package)->reason)->toBe('billing.coupons.refused.not_for_account');

        app(AssignCoupon::class)->handle($this->admin, $coupon, [$this->account->id], usesAllowed: 1);

        $outcome = couponMgmtCheck($coupon, $this->account, $this->package);
        $hold = app(ReserveCoupon::class)->handle($coupon, $this->account, couponMgmtPayment($this->account), $outcome->discount, $outcome);

        expect($outcome->method)->toBe(CouponMethod::Assigned)
            ->and($hold->method)->toBe(CouponMethod::Assigned)
            ->and($hold->coupon_assignment_id)->not->toBeNull()
            // Its own one use is held now.
            ->and(couponMgmtCheck($coupon, $this->account, $this->package)->reason)->toBe('billing.coupons.refused.already_used')
            ->and(couponMgmtCheck($coupon, $this->other, $this->package)->isAccepted)->toBeFalse();
    });

    it('refuses a coupon taken back or past its own end', function () {
        $coupon = couponMgmtCoupon(['assigned_only' => true]);
        [$given] = app(AssignCoupon::class)->handle($this->admin, $coupon, [$this->account->id]);

        app(AssignCoupon::class)->revoke($this->admin, $given);

        expect(couponMgmtCheck($coupon, $this->account, $this->package)->isAccepted)->toBeFalse();

        app(AssignCoupon::class)->handle($this->admin, $coupon, [$this->account->id], expiresAt: now()->addHour()->toImmutable());
        $this->travel(2)->hours();

        expect(couponMgmtCheck($coupon, $this->account, $this->package)->isAccepted)->toBeFalse()
            ->and(CouponAssignment::query()->count())->toBe(2);
    });

    it('gives a coupon from its page, and takes it back', function () {
        $coupon = couponMgmtCoupon();

        $this->actingAs($this->admin)
            ->post(route('admin.coupons.assign', $coupon), ['partners' => [$this->account->public_id, $this->other->public_id], 'uses_allowed' => 2])
            ->assertSessionHasNoErrors();

        $given = CouponAssignment::query()->where('business_account_id', $this->account->id)->sole();

        expect($given->uses_allowed)->toBe(2)
            ->and(CouponEvent::query()->where('event', CouponEvent::ASSIGNED)->count())->toBe(2);

        $this->actingAs($this->admin)
            ->delete(route('admin.coupons.revoke', [$coupon, $given]))
            ->assertSessionHasNoErrors();

        expect($given->refresh()->revoked_at)->not->toBeNull();
    });

    it('refuses to take back an assignment through another coupon', function () {
        $coupon = couponMgmtCoupon();
        $elsewhere = couponMgmtCoupon();
        [$given] = app(AssignCoupon::class)->handle($this->admin, $coupon, [$this->account->id]);

        $this->actingAs($this->admin)
            ->delete(route('admin.coupons.revoke', [$elsewhere, $given]))
            ->assertNotFound();
    });
});

describe('versions, archiving and history', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    });

    it('keeps each change of terms as a version, and a purchase keeps the one it used', function () {
        $this->actingAs($this->admin)->post(route('admin.coupons.store'), [
            'code' => 'EID', 'type' => 'fixed', 'value' => '500', 'applies_to' => 'fees',
            'budget_total' => '10000',
        ])->assertSessionHasNoErrors();

        $coupon = Coupon::query()->withCode('EID')->sole();
        $hold = couponMgmtHold($coupon, $this->account, $this->package);

        $this->actingAs($this->admin)->put(route('admin.coupons.update', $coupon), [
            'code' => 'EID', 'type' => 'fixed', 'value' => '800', 'applies_to' => 'fees',
            'budget_total' => '10000',
        ])->assertSessionHasNoErrors();

        // Switching it off is not a change of terms.
        $this->actingAs($this->admin)->patch(route('admin.coupons.toggle', $coupon), ['is_active' => false]);

        expect($coupon->refresh()->version)->toBe(2)
            ->and(CouponVersion::query()->where('coupon_id', $coupon->id)->pluck('version')->all())->toBe([1, 2])
            ->and($hold->refresh()->coupon_version)->toBe(1)
            ->and($hold->amount->toDecimal())->toBe('500.00')
            ->and($hold->snapshot['terms']['amount'])->toBe('500.00')
            ->and($hold->snapshot['terms']['budget_total'])->toBe('10000.00')
            ->and(CouponEvent::query()->where('coupon_id', $coupon->id)->pluck('event')->all())
            ->toBe([CouponEvent::CREATED, CouponEvent::HELD, CouponEvent::CHANGED, CouponEvent::SWITCHED_OFF]);
    });

    it('returns a new coupon to the list it was made from, its search and filters kept', function () {
        $list = route('admin.coupons.index', ['module' => 'package', 'search' => 'EID', 'page' => 2]);

        $this->actingAs($this->admin)->from($list)->post(route('admin.coupons.store'), [
            'code' => 'BACKTO', 'type' => 'fixed', 'value' => '100', 'applies_to' => 'fees',
        ])->assertSessionHasNoErrors()->assertRedirect($list);

        expect(Coupon::query()->withCode('BACKTO')->exists())->toBeTrue();
    });

    it('saves the partner lists and refuses a partner on both', function () {
        $this->actingAs($this->admin)->post(route('admin.coupons.store'), [
            'code' => 'CHOSEN', 'type' => 'percent', 'value' => '10', 'applies_to' => 'fees',
            'included_partners' => [$this->account->public_id],
            'excluded_partners' => [$this->other->public_id],
            'audience' => 'first_purchase',
        ])->assertSessionHasNoErrors();

        $coupon = Coupon::query()->withCode('CHOSEN')->sole();

        expect($coupon->audience)->toBe(CouponAudience::FirstPurchase)
            ->and($coupon->partners()->pluck('rule', 'business_account_id')->all())
            ->toBe([$this->account->id => 'include', $this->other->id => 'exclude']);

        $this->actingAs($this->admin)->post(route('admin.coupons.store'), [
            'code' => 'BOTH', 'type' => 'percent', 'value' => '10', 'applies_to' => 'fees',
            'included_partners' => [$this->account->public_id],
            'excluded_partners' => [$this->account->public_id],
        ])->assertSessionHasErrors('excluded_partners');
    });

    it('refuses a budget of nothing: empty is no budget, ৳0 is a mistake', function () {
        $this->actingAs($this->admin)->post(route('admin.coupons.store'), [
            'code' => 'ZERO', 'type' => 'percent', 'value' => '10', 'applies_to' => 'fees', 'budget_daily' => '0',
        ])->assertSessionHasErrors('budget_daily');
    });

    it('archives a coupon so nobody new can use it, and restores it switched off', function () {
        $coupon = couponMgmtCoupon(['code' => 'PUTAWAY']);

        $this->actingAs($this->admin)->post(route('admin.coupons.archive', $coupon))->assertSessionHasNoErrors();

        expect(couponMgmtCheck($coupon->refresh(), $this->account, $this->package)->isAccepted)->toBeFalse();

        $this->actingAs($this->admin)->get(route('admin.coupons.index'))
            ->assertInertia(fn (Assert $page) => $page->has('coupons.data', 0));

        $this->actingAs($this->admin)->get(route('admin.coupons.index', ['state' => 'archived']))
            ->assertInertia(fn (Assert $page) => $page->has('coupons.data', 1)->where('coupons.data.0.state', 'archived'));

        $this->actingAs($this->admin)->post(route('admin.coupons.restore', $coupon))->assertSessionHasNoErrors();

        expect($coupon->refresh()->archived_at)->toBeNull()->and($coupon->is_active)->toBeFalse();
    });

    it('shows a coupon with its figures, uses, partners and history', function () {
        $coupon = couponMgmtCoupon(['budget_total' => Money::fromDecimal('5000.00', Currency::BDT)]);
        $hold = couponMgmtHold($coupon, $this->account, $this->package);
        app(SettleCouponRedemption::class)->redeem($hold->payment);
        couponMgmtHold($coupon, $this->other, $this->package);

        $this->actingAs($this->admin)->get(route('admin.coupons.show', $coupon))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/coupons/show')
                ->where('figures.given.amount', '1000.00')
                ->where('figures.held.amount', '1000.00')
                ->where('figures.left.amount', '3000.00')
                ->has('uses.data', 2)
                ->where('uses.data.1.status', 'redeemed')
                ->has('history', 3));
    });

    it('filters the list by the partners a coupon was given to or used by', function () {
        $given = couponMgmtCoupon(['code' => 'GIVEN']);
        couponMgmtCoupon(['code' => 'OTHER']);
        app(AssignCoupon::class)->handle($this->admin, $given, [$this->account->id]);

        $this->actingAs($this->admin)->get(route('admin.coupons.index', ['partner' => $this->account->public_id]))
            ->assertInertia(fn (Assert $page) => $page->has('coupons.data', 1)->where('coupons.data.0.code', 'GIVEN'));
    });

    it('keeps wholesale coupons off the package list, and out of reach while Banij does not offer them', function () {
        couponMgmtCoupon(['code' => 'BULK', 'applies_to' => CouponScope::WholesaleOrder]);

        expect(Coupon::query()->withCode('BULK')->sole()->module)->toBe(CouponModule::Wholesale);

        config()->set('payment.platform_coupons', false);

        $this->actingAs($this->admin)->get(route('admin.coupons.index', ['module' => 'wholesale']))
            ->assertInertia(fn (Assert $page) => $page->where('module', 'package')->has('modules', 1)->has('coupons.data', 0));

        $this->actingAs($this->admin)->post(route('admin.coupons.store'), [
            'module' => 'wholesale', 'code' => 'NEWBULK', 'type' => 'percent', 'value' => '5', 'applies_to' => 'wholesale_order',
        ])->assertSessionHasErrors('module');
    });

    it('opens the old package coupons address on Coupon Management', function () {
        $this->actingAs($this->admin)->get('/admin/package-coupons')->assertRedirect(route('admin.coupons.index'));
    });
});

describe('who may manage coupons', function () {
    beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

    it('is open to package managers', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::PackageManager))
            ->get(route('admin.coupons.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.create', true)->where('can.assign', true));
    });

    it('is closed to staff without the coupon permissions', function () {
        $coupon = couponMgmtCoupon();
        $staff = testPlatformStaff(PlatformRole::ContentManager);

        $this->actingAs($staff)->get(route('admin.coupons.show', $coupon))->assertForbidden();
        $this->actingAs($staff)->post(route('admin.coupons.archive', $coupon))->assertForbidden();
        $this->actingAs($staff)->post(route('admin.coupons.assign', $coupon), ['partners' => [$this->account->public_id]])->assertForbidden();
    });
});

describe('giving a use back', function () {
    it('gives the use and its budget back after a full refund', function () {
        $coupon = couponMgmtCoupon(['usage_limit' => 1, 'budget_total' => Money::fromDecimal('1000.00', Currency::BDT)]);
        $hold = couponMgmtHold($coupon, $this->other, $this->package);
        app(SettleCouponRedemption::class)->redeem($hold->payment);

        expect(couponMgmtCheck($coupon, $this->account, $this->package)->isAccepted)->toBeFalse();

        app(SettleCouponRedemption::class)->giveBack($hold->payment);
        app(SettleCouponRedemption::class)->giveBack($hold->payment);

        expect($hold->refresh()->status)->toBe(RedemptionStatus::Returned)
            ->and($coupon->refresh()->redeemed_count)->toBe(0)
            ->and(couponMgmtCheck($coupon, $this->account, $this->package)->discount?->toDecimal())->toBe('1000.00')
            ->and(CouponEvent::query()->where('event', CouponEvent::GIVEN_BACK)->count())->toBe(1);
    });

    it('keeps the use when the coupon says a refund does not give it back', function () {
        $coupon = couponMgmtCoupon(['give_back_on_refund' => false]);
        $hold = couponMgmtHold($coupon, $this->other, $this->package);
        app(SettleCouponRedemption::class)->redeem($hold->payment);

        app(SettleCouponRedemption::class)->giveBack($hold->payment);

        expect($hold->refresh()->status)->toBe(RedemptionStatus::Redeemed);
    });

    it('gives back a hold whose payment already ended without money', function () {
        $coupon = couponMgmtCoupon(['usage_limit' => 1]);
        $hold = couponMgmtHold($coupon, $this->other, $this->package);
        $open = couponMgmtHold(couponMgmtCoupon(), $this->account, $this->package);

        $hold->payment->forceFill(['status' => PaymentStatus::Cancelled])->saveQuietly();

        expect(app(ReleaseStrandedCouponHolds::class)->handle())->toBe(1)
            ->and($hold->refresh()->status)->toBe(RedemptionStatus::Released)
            ->and($open->refresh()->status)->toBe(RedemptionStatus::Reserved)
            ->and($coupon->refresh()->redeemed_count)->toBe(0);
    });
});

describe('the checkout', function () {
    it('limits how fast codes can be tried', function () {
        testBillingAddress($this->account);
        $this->actingAs($this->account->owner)->post(route('packages.select', $this->package));

        foreach (range(1, 10) as $try) {
            $this->actingAs($this->account->owner)->post(route('checkout.coupon'), ['code' => 'GUESS'.$try])->assertRedirect();
        }

        $this->actingAs($this->account->owner)->post(route('checkout.coupon'), ['code' => 'GUESS11'])->assertTooManyRequests();
    });
});
