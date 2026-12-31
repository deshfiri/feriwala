<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Billing\Models\Payment;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Coupon reports (D124): what coupons did over a period, money kept apart so
 * nothing counts twice, profit for staff who may see costs, and a CSV.
 */

function couponReportCoupon(array $overrides = []): Coupon
{
    return Coupon::create([
        'code' => 'REP'.Str::upper(Str::random(5)),
        'name' => 'Report coupon',
        'discount_type' => DiscountType::Percentage,
        'value' => 1000,
        'currency_code' => 'BDT',
        'applies_to' => CouponScope::Fees,
        'effective_from' => now()->subMonth(),
        'is_active' => true,
        ...$overrides,
    ]);
}

/** A paid package payment of 1,000 + 5,000 in fees, with `$discount` off by the coupon. */
function couponReportUse(Coupon $coupon, string $discount, RedemptionStatus $status = RedemptionStatus::Redeemed): CouponRedemption
{
    $account = testBusinessAccount(AccountStatus::Active);
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);

    $payment = Payment::create([
        'business_account_id' => $account->id,
        'purpose' => PaymentPurpose::Activation,
        'status' => PaymentStatus::Paid,
        'amount' => $money('6000.00')->minus($money($discount)),
        'currency_code' => 'BDT',
    ]);

    foreach ([[AllocationType::RegistrationFee, '1000.00'], [AllocationType::PackageFee, '5000.00'], [AllocationType::Discount, $discount]] as [$type, $amount]) {
        $payment->allocations()->create(['type' => $type, 'amount' => $money($amount), 'currency_code' => 'BDT']);
    }

    return CouponRedemption::create([
        'coupon_id' => $coupon->id,
        'business_account_id' => $account->id,
        'payment_id' => $payment->id,
        'status' => $status,
        'amount' => $money($discount),
        'currency_code' => 'BDT',
        'reserved_at' => now(),
        'redeemed_at' => now(),
        'returned_at' => $status === RedemptionStatus::Returned ? now() : null,
    ]);
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

it('reports a period\'s package coupons with gross, discount and net kept apart', function () {
    $coupon = couponReportCoupon(['budget_total' => Money::fromDecimal('5000.00', Currency::BDT)]);
    couponReportUse($coupon, '600.00');
    couponReportUse($coupon, '400.00', RedemptionStatus::Returned);

    $this->actingAs($this->admin)->get(route('admin.coupons.reports'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/coupons/reports')
            ->where('report.common.uses', 2)
            ->where('report.common.discount.amount', '1000.00')
            ->where('report.common.returned.amount', '400.00')
            ->where('report.common.returned_uses', 1)
            ->where('report.common.collected.amount', '11000.00')
            ->where('report.common.budget.amount', '5000.00')
            ->where('report.package.purchases', 2)
            ->where('report.package.gross.amount', '12000.00')
            ->where('report.package.net.amount', '11000.00')
            ->where('report.coupons.0.code', $coupon->code)
            ->where('report.kinds.0.kind', 'activation'));
});

it('does not count an offer or the credit for the package held as coupon discount', function () {
    $use = couponReportUse(couponReportCoupon(), '600.00');

    foreach (['900.00', '1500.00'] as $other) {
        $use->payment->allocations()->create(['type' => AllocationType::Discount, 'amount' => Money::fromDecimal($other, Currency::BDT), 'currency_code' => 'BDT']);
    }

    $this->actingAs($this->admin)->get(route('admin.coupons.reports'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('report.common.discount.amount', '600.00')
            // 6,000 in fees less the credit and the offer, then less the coupon.
            ->where('report.package.gross.amount', '3600.00')
            ->where('report.package.net.amount', '3000.00'));
});

it('counts only uses in the chosen period', function () {
    $coupon = couponReportCoupon();
    couponReportUse($coupon, '600.00')->forceFill(['redeemed_at' => now()->subMonths(2)])->save();
    couponReportUse($coupon, '300.00');

    $this->actingAs($this->admin)->get(route('admin.coupons.reports', ['from' => now()->subWeek()->toDateString()]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('report.common.uses', 1)
            ->where('report.common.discount.amount', '300.00'));
});

it('reads the period as the dashboards do: a quick period, a range of its own, or all time', function () {
    $coupon = couponReportCoupon();
    couponReportUse($coupon, '600.00')->forceFill(['redeemed_at' => now()->subMonths(2)])->save();
    couponReportUse($coupon, '300.00');

    $this->actingAs($this->admin)->get(route('admin.coupons.reports', ['period' => 'last_7_days']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.period', 'last_7_days')
            ->has('filters.ranges.last_30_days')
            ->has('filters.today')
            ->where('report.common.uses', 1));

    $this->actingAs($this->admin)->get(route('admin.coupons.reports', [
        'period' => 'custom',
        'from' => now()->subMonths(3)->toDateString(),
        'to' => now()->subMonth()->toDateString(),
    ]))->assertInertia(fn (Assert $page) => $page
        ->where('filters.period', 'custom')
        ->where('report.common.discount.amount', '600.00'));

    $this->actingAs($this->admin)->get(route('admin.coupons.reports'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.period', 'all_time')
            ->where('report.common.uses', 2));
});

it('exports each coupon\'s performance as a CSV', function () {
    $coupon = couponReportCoupon(['code' => 'CSVCODE']);
    couponReportUse($coupon, '600.00');

    $response = $this->actingAs($this->admin)->get(route('admin.coupons.reports.export'));

    $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');

    expect($response->streamedContent())->toContain('CSVCODE')->toContain('600.00');
});

it('writes a coupon\'s name as plain text in the CSV when a spreadsheet would run it', function () {
    couponReportUse(couponReportCoupon(['name' => '=HYPERLINK("http://evil")']), '600.00');

    expect($this->actingAs($this->admin)->get(route('admin.coupons.reports.export'))->assertOk()->streamedContent())
        ->toContain("'=HYPERLINK");
});

it('shows the report without export or profit to staff without those permissions', function () {
    $manager = testPlatformStaff(PlatformRole::PackageManager);

    $this->actingAs($manager)->get(route('admin.coupons.reports', ['module' => 'wholesale']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('can.export', false)
            ->where('can.profit', false)
            ->where('report.profit', null));

    $this->actingAs($manager)->get(route('admin.coupons.reports.export'))->assertForbidden();
    $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))->get(route('admin.coupons.reports'))->assertForbidden();
});

it('shows wholesale profit to staff who may see costs', function () {
    $this->actingAs($this->admin)->get(route('admin.coupons.reports', ['module' => 'wholesale']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('module', 'wholesale')
            ->where('can.profit', true)
            ->where('report.profit.before.amount', '0.00')
            ->where('report.wholesale.orders', 0));
});
