<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Order\Models\Order;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Metric;
use App\Domain\Reporting\Queries\BanijRevenueMetrics;
use App\Domain\Reporting\Queries\OrderMetrics;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The admin business dashboard (Banij_Admin_Dashboard spec): every figure
 * checked against known rows, the period and comparison rules, the revenue
 * definition decided on 2026-12-06, partner scoping and permission gating.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
});

function dashboardFilters(array $query = []): DashboardFilters
{
    return DashboardFilters::fromRequest(Request::create('/admin/dashboard', 'GET', $query));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function dashboardOrder(string $placedAt, string $subtotal, array $overrides = [], string $stage = 'pending'): Order
{
    $discount = $overrides['discount'] ?? Money::zero();
    $delivery = $overrides['delivery'] ?? Money::zero();

    $order = Order::factory()->create([
        'subtotal' => Money::fromDecimal($subtotal),
        'total' => Money::fromDecimal($subtotal)->minus($discount)->plus($delivery),
        'placed_at' => CarbonImmutable::parse($placedAt),
        ...$overrides,
    ]);

    DB::table('orders')->where('id', $order->id)->update(['stage' => $stage]);

    return $order;
}

function dashboardDelivered(Order $order, string $at): void
{
    DB::table('order_delivery_status_history')->insert([
        'order_id' => $order->id,
        'previous_status' => null,
        'new_status' => 'delivered',
        'changed_at' => CarbonImmutable::parse($at),
        'source' => 'system',
    ]);
}

it('turns a preset into Dhaka calendar days with an equal previous period', function () {
    $last7 = dashboardFilters(['period' => 'last_7_days']);

    expect($last7->start->toDateTimeString())->toBe('2026-12-09 00:00:00')
        ->and($last7->end->toDateTimeString())->toBe('2026-12-15 23:59:59')
        ->and($last7->previousStart->toDateTimeString())->toBe('2026-12-02 00:00:00')
        ->and($last7->previousEnd->toDateTimeString())->toBe('2026-12-08 23:59:59');

    $lastMonth = dashboardFilters(['period' => 'last_month']);
    expect($lastMonth->start->toDateString())->toBe('2026-11-01')
        ->and($lastMonth->end->toDateString())->toBe('2026-11-30')
        ->and($lastMonth->previousStart->toDateString())->toBe('2026-10-01')
        ->and($lastMonth->previousEnd->toDateString())->toBe('2026-10-31');

    expect(dashboardFilters(['period' => 'all_time'])->hasComparison())->toBeFalse()
        ->and(dashboardFilters()->preset)->toBe('all_time')
        ->and(dashboardFilters(['period' => 'nonsense'])->preset)->toBe('all_time')
        ->and(dashboardFilters(['period' => 'custom', 'from' => '2026-12-10', 'to' => '2026-12-01'])->preset)->toBe('all_time');
});

it('offers 90 and 365 days, each compared with as many days before', function () {
    $last90 = dashboardFilters(['period' => 'last_90_days']);
    expect($last90->start->toDateString())->toBe('2026-09-17')
        ->and($last90->previousStart->toDateString())->toBe('2026-06-19')
        ->and($last90->previousEnd->toDateString())->toBe('2026-09-16');

    $last365 = dashboardFilters(['period' => 'last_365_days']);
    expect($last365->start->toDateString())->toBe('2025-12-16')
        ->and($last365->previousEnd->toDateString())->toBe('2025-12-15');
});

it('gives the date picker today and every quick period\'s days, worked out on the server', function () {
    $filters = dashboardFilters()->toArray();

    expect($filters['today'])->toBe('2026-12-15')
        ->and($filters['ranges']['yesterday'])->toBe(['from' => '2026-12-14', 'to' => '2026-12-14'])
        ->and($filters['ranges']['last_30_days'])->toBe(['from' => '2026-11-16', 'to' => '2026-12-15'])
        ->and($filters['ranges']['last_month'])->toBe(['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->and($filters['ranges']['all_time'])->toBe(['from' => null, 'to' => '2026-12-15'])
        ->and($filters['ranges'])->not->toHaveKey('custom');
});

it('counts placed GMV without delivery or tax, and compares it with the previous period', function () {
    dashboardOrder('2026-12-14 10:00', '1000.00', ['discount' => Money::fromDecimal('100.00'), 'delivery' => Money::fromDecimal('60.00'), 'tax_included' => Money::fromDecimal('50.00')]);
    dashboardOrder('2026-12-13 10:00', '500.00');
    dashboardOrder('2026-12-05 10:00', '400.00');

    $kpis = app(OrderMetrics::class)->kpis(dashboardFilters(['period' => 'last_7_days']));

    expect($kpis['gmv_placed']['value']['amount'])->toBe('1350.00')
        ->and($kpis['gmv_placed']['previous'])->toBe('৳400.00')
        ->and($kpis['gmv_placed']['change'])->toBe(['percent' => '237.5', 'direction' => 'up'])
        ->and($kpis['orders']['value'])->toBe(2)
        ->and($kpis['average_order']['value']['amount'])->toBe('675.00');
});

it('times delivered GMV by the first delivery, not by when the order was placed', function () {
    $early = dashboardOrder('2026-11-01 10:00', '800.00', stage: 'delivered');
    dashboardDelivered($early, '2026-12-12 09:00');
    $notYet = dashboardOrder('2026-12-12 10:00', '300.00', stage: 'shipped');

    $kpis = app(OrderMetrics::class)->kpis(dashboardFilters(['period' => 'last_7_days']));

    expect($kpis['gmv_delivered']['value']['amount'])->toBe('800.00')
        ->and($kpis['gmv_placed']['value']['amount'])->toBe('300.00');
});

it('states delivery success against finished deliveries, and says N/A with none', function () {
    expect(app(OrderMetrics::class)->stages(dashboardFilters())['delivery_success'])->toMatchArray(['formatted' => 'N/A', 'available' => false]);

    dashboardOrder('2026-12-14 10:00', '100.00', stage: 'delivered');
    dashboardOrder('2026-12-14 10:00', '100.00', stage: 'delivered');
    dashboardOrder('2026-12-14 10:00', '100.00', stage: 'returned');
    dashboardOrder('2026-12-14 10:00', '100.00', stage: 'delivery_failed');
    dashboardOrder('2026-12-14 10:00', '100.00', stage: 'shipped');
    dashboardOrder('2026-12-14 10:00', '100.00', stage: 'cancelled');

    $stages = app(OrderMetrics::class)->stages(dashboardFilters());

    expect($stages['delivery_success'])->toMatchArray(['formatted' => '50.0%', 'numerator' => 2, 'denominator' => 4])
        ->and($stages['cancellation'])->toMatchArray(['numerator' => 1, 'denominator' => 6]);
});

it('counts fees, margins and collected SMS as Banij revenue, never deposits or goods payments', function () {
    $account = testBusinessAccount();
    $payment = fn (string $purpose, string $amount, string $status = 'paid') => DB::table('payments')->insert([
        'public_id' => (string) str()->ulid(),
        'reference' => 'PAY-'.str()->random(8),
        'purpose' => $purpose,
        'status' => $status,
        'amount' => $amount,
        'revenue' => $amount,
        'currency_code' => 'BDT',
        'business_account_id' => $account->id,
        'idempotency_key' => (string) str()->uuid(),
        'completed_at' => CarbonImmutable::parse('2026-12-14 10:00'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $payment('activation', '2000.00');
    $payment('domain_charge', '1500.00');
    $payment('package_renewal', '999.00', 'failed');
    $payment('wallet_deposit', '50000.00');
    $payment('wholesale_order', '30000.00');

    DB::table('sms_messages')->insert([
        ['public_id' => (string) str()->ulid(), 'business_account_id' => $account->id, 'event' => 'website_order_update', 'recipient' => '01700000000', 'locale' => 'en', 'body' => 'x', 'segments' => 1, 'status' => 'sent', 'attempts' => 1, 'charge_amount' => '1.50', 'charge_currency_code' => 'BDT', 'charge_status' => 'collected', 'charged_at' => CarbonImmutable::parse('2026-12-14 11:00'), 'created_at' => now(), 'updated_at' => now(), 'dedupe_key' => 'a'],
        ['public_id' => (string) str()->ulid(), 'business_account_id' => $account->id, 'event' => 'website_order_update', 'recipient' => '01700000000', 'locale' => 'en', 'body' => 'x', 'segments' => 1, 'status' => 'sent', 'attempts' => 1, 'charge_amount' => '2.00', 'charge_currency_code' => 'BDT', 'charge_status' => 'pending', 'charged_at' => null, 'created_at' => now(), 'updated_at' => now(), 'dedupe_key' => 'b'],
    ]);

    $revenue = app(BanijRevenueMetrics::class)->summary(dashboardFilters(['period' => 'last_7_days']));
    $pieces = collect($revenue['pieces'])->keyBy('key');

    expect($pieces['fees']['value']['amount'])->toBe('3500.00')
        ->and($pieces['sms_charges']['value']['amount'])->toBe('1.50')
        ->and($revenue['total']['value']['amount'])->toBe('3501.50');

    $other = app(BanijRevenueMetrics::class)->summary(dashboardFilters(['period' => 'last_7_days', 'partner' => testBusinessAccount()->public_id]));
    expect($other['total']['value']['amount'])->toBe('0.00');
});

it('gives no percentage change when the previous period was zero', function () {
    expect(Metric::change('100.00', '0.00'))->toBeNull()
        ->and(Metric::change('50.00', '100.00'))->toBe(['percent' => '50.0', 'direction' => 'down']);
});

it('scopes order figures to one partner', function () {
    $mine = testBusinessAccount();
    dashboardOrder('2026-12-14 10:00', '1000.00', ['business_account_id' => $mine->id]);
    dashboardOrder('2026-12-14 10:00', '5000.00');

    $kpis = app(OrderMetrics::class)->kpis(dashboardFilters(['partner' => $mine->public_id]));

    expect($kpis['gmv_placed']['value']['amount'])->toBe('1000.00')
        ->and($kpis['orders']['value'])->toBe(1);
});

it('shows money only to those allowed to see reports, and each area only to its own viewers', function () {
    dashboardOrder('2026-12-14 10:00', '1000.00');

    $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('kpis')
            // Said up front, so no panel is drawn only to be taken away.
            ->where('has_sales_trend', false)
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('kpis.orders.value', 1)
                ->missing('charts.trend')
                ->missing('kpis.gmv_placed')
                ->missing('kpis.revenue')
                ->has('panels.customers')
                ->missing('panels.wallets')
                ->missing('panels.health')));

    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->get(route('admin.dashboard', ['period' => 'last_7_days']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.period', 'last_7_days')
            ->where('has_sales_trend', true)
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('kpis.gmv_placed.value.amount', '1000.00')
                ->where('kpis.net_profit.available', false)
                ->has('kpis.revenue.pieces', 5)
                ->has('charts.trend.series.0.points', 7)
                ->has('panels.wallets')
                ->has('panels.health')
                ->has('panels.support')
                ->has('lists.recent_orders', 1)));
});

it('shows today so far against yesterday by this time, whatever the period below', function () {
    // It is 12:00 on 15 December.
    dashboardDelivered(dashboardOrder('2026-12-15 09:00', '700.00'), '2026-12-15 11:00');
    dashboardOrder('2026-12-14 10:00', '200.00');
    // Yesterday after this time is not yet comparable, and earlier days are the period's.
    dashboardOrder('2026-12-14 15:00', '5000.00');
    dashboardOrder('2026-12-01 10:00', '9000.00');

    $today = DashboardFilters::today();
    expect($today->previousStart->toDateTimeString())->toBe('2026-12-14 00:00:00')
        ->and($today->previousEnd->toDateTimeString())->toBe('2026-12-14 12:00:00');

    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->get(route('admin.dashboard', ['period' => 'this_month']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('has_today', true)
            ->missing('today')
            ->loadDeferredProps(['today'], fn (Assert $loaded) => $loaded
                ->where('today.gmv_placed.value.amount', '700.00')
                ->where('today.gmv_placed.previous', '৳200.00')
                ->where('today.gmv_placed.change.direction', 'up')
                ->where('today.orders.value', 1)
                ->where('today.orders.previous', '1')
                ->where('today.gmv_delivered.value.amount', '700.00')
                ->has('today.revenue.formatted')));

    // Orders without the money, as in the overview below.
    $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
        ->get(route('admin.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('has_today', true)
            ->loadDeferredProps(['today'], fn (Assert $loaded) => $loaded
                ->where('today.orders.value', 1)
                ->missing('today.gmv_placed')
                ->missing('today.revenue')));

    // Nothing at all, not even the heading, for staff who may see neither.
    $staff = User::factory()->staff()->create();
    $staff->givePermissionTo(PermissionCatalogue::name(PermissionModule::LearningCenter, PermissionAction::View));
    $this->actingAs($staff)
        ->get(route('admin.dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('has_today', false));
});

it('refuses a partner who opens the admin address', function () {
    $this->actingAs(testBusinessAccount()->owner)
        ->get(route('admin.dashboard', ['partner' => testBusinessAccount()->public_id]))
        ->assertForbidden();
});

it('shows staff without the permissions no figures and no partner list', function () {
    dashboardOrder('2026-12-14 10:00', '1000.00');
    $other = testBusinessAccount();

    $staff = User::factory()->staff()->create();
    $staff->givePermissionTo(PermissionCatalogue::name(PermissionModule::LearningCenter, PermissionAction::View));

    $this->actingAs($staff)
        ->get(route('admin.dashboard', ['partner' => $other->public_id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filterOptions.partners', [])
            ->where('filters.partner', null)
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('kpis', [])
                ->where('panels', [])
                ->where('lists', [])));
});
