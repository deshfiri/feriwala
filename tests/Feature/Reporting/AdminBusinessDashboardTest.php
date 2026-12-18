<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Order\Models\Order;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Insights;
use App\Domain\Reporting\Metric;
use App\Domain\Reporting\Performance;
use App\Domain\Reporting\Queries\BanijRevenueMetrics;
use App\Domain\Reporting\Queries\OrderMetrics;
use App\Domain\Reporting\Timeline;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

it('makes a total the sum of the line drawn under it, whatever the period', function (string $period) {
    dashboardOrder('2025-03-02 10:00', '700.00');
    dashboardOrder('2026-11-20 10:00', '450.00');
    dashboardOrder('2026-12-14 23:30', '1000.50');
    dashboardOrder('2026-12-15 09:10', '250.25');

    $filters = dashboardFilters(['period' => $period]);
    $metrics = app(OrderMetrics::class);
    $timeline = Timeline::for($filters, $metrics->firstPlacedAt($filters));
    $placed = $metrics->placedOverTime($filters, $timeline, $filters->start, $filters->end);

    // Every order lands on a step the chart draws, and the steps add up to the figure.
    expect(array_diff_key($placed['sales'], $timeline->steps()))->toBe([])
        ->and(Performance::sum($placed['sales']))->toBe($metrics->kpis($filters)['gmv_placed']['value']['amount'])
        ->and(array_sum($placed['orders']))->toBe($metrics->kpis($filters)['orders']['value']);
})->with(['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'this_year', 'all_time']);

it('counts weeks as the database does, whatever the language says a week starts on', function () {
    app()->setLocale('bn');
    Carbon::setLocale('bn');
    dashboardOrder('2026-06-03 10:00', '800.00');

    $filters = dashboardFilters(['period' => 'this_year']);
    $timeline = Timeline::for($filters);
    $placed = app(OrderMetrics::class)->placedOverTime($filters, $timeline, $filters->start, $filters->end);

    expect($timeline->unit)->toBe('week')
        ->and(array_diff_key($placed['sales'], $timeline->steps()))->toBe([]);

    Carbon::setLocale('en');
});

it('draws a single day by the hour and stops at now', function () {
    $timeline = Timeline::for(dashboardFilters(['period' => 'today']));

    expect($timeline->unit)->toBe('hour')
        ->and($timeline->steps())->toHaveCount(13)
        ->and(array_key_last($timeline->steps()))->toBe('2026-12-15 12');
});

it('holds today against yesterday up to the same time', function () {
    dashboardOrder('2026-12-15 10:00', '300.00');
    dashboardOrder('2026-12-14 10:00', '200.00');
    // Later yesterday than it is now: not held against a day still running.
    dashboardOrder('2026-12-14 20:00', '900.00');

    $filters = dashboardFilters(['period' => 'today']);

    expect(app(OrderMetrics::class)->kpis($filters)['gmv_placed'])
        ->toMatchArray(['previous' => '৳200.00', 'change' => ['percent' => '50.0', 'direction' => 'up']])
        ->and($filters->toArray()['previous_until'])->toBe('12:00 PM')
        ->and(dashboardFilters(['period' => 'last_7_days'])->toArray()['previous_until'])->toBeNull();
});

it('never compares a month with a piece of itself', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00'));
    $december = dashboardFilters(['period' => 'this_month']);

    expect($december->previousStart->toDateString())->toBe('2026-11-01')
        ->and($december->previousEnd->toDateTimeString())->toBe('2026-11-30 23:59:59');
});

it('dates each piece of gross profit and adds them up to the total', function () {
    $order = dashboardOrder('2026-12-10 10:00', '1000.00', stage: 'delivered');
    dashboardDelivered($order, '2026-12-14 09:00');
    DB::table('order_items')->insert([
        'public_id' => (string) str()->ulid(), 'order_id' => $order->id, 'line_number' => 1, 'sku' => 'SKU-1', 'product_name' => 'Lamp', 'quantity' => 1,
        'currency_code' => 'BDT', 'unit_price' => '1000.00', 'line_subtotal' => '1000.00', 'line_total' => '1000.00', 'platform_retained_amount' => '120.00', 'created_at' => now(),
    ]);

    $filters = dashboardFilters(['period' => 'last_7_days']);
    $revenue = app(BanijRevenueMetrics::class);
    $steps = $revenue->overTime($filters, Timeline::for($filters), $filters->start, $filters->end);

    expect($steps['central_stock'])->toBe(['2026-12-14 00' => '120.00'])
        ->and(Performance::sum(BanijRevenueMetrics::together($steps)))->toBe($revenue->summary($filters)['total']['value']['amount']);
});

it('says what the figures add up to, and only once there are enough of them', function () {
    $stages = fn () => app(OrderMetrics::class)->stages(dashboardFilters());
    $keys = fn () => array_column((new Insights)->deliveries($stages())->toArray(), 'key');

    dashboardOrder('2026-12-14 10:00', '100.00', stage: 'returned');
    // One parcel back out of one is not a trend.
    expect($keys())->toBe([]);

    foreach (['returned', 'delivery_failed', 'delivered', 'delivered', 'cancelled', 'cancelled'] as $stage) {
        dashboardOrder('2026-12-14 10:00', '100.00', stage: $stage);
    }

    expect($keys())->toBe(['deliveries_lost', 'cancellations']);
});

it('shows money only to those allowed to see reports, and each area only to its own viewers', function () {
    dashboardOrder('2026-12-14 10:00', '1000.00');

    $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('performance')
            // Said up front, so no chart is drawn only to be taken away.
            ->where('hasPerformance', true)
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                // Orders are counted; nothing in taka reaches somebody without reports.
                ->has('performance.measures', 1)
                ->where('performance.measures.0.key', 'orders')
                ->where('performance.measures.0.metric.value', 1)
                ->missing('today.sales')
                ->missing('today.gross_profit')
                ->has('today.orders')
                ->where('revenue', [])
                ->missing('lists.top_partners')
                ->has('panels.customers')
                ->missing('panels.wallets')
                ->missing('panels.health')));

    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->get(route('admin.dashboard', ['period' => 'last_7_days']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.period', 'last_7_days')
            ->where('hasPerformance', true)
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('performance.measures.0.key', 'sales')
                ->where('performance.measures.0.metric.value.amount', '1000.00')
                ->where('performance.measures.2.key', 'gross_profit')
                ->has('performance.measures', 5)
                // Seven days, and the seven before them laid behind.
                ->has('performance.measures.0.series', 2)
                ->has('performance.measures.0.series.0.points', 7)
                ->has('performance.measures.0.series.1.points', 7)
                ->has('revenue.pieces', 5)
                ->has('panels.wallets')
                ->has('panels.health')
                ->has('panels.support')
                ->has('lists.recent_orders', 1)));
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
                ->where('performance.measures', [])
                ->where('today', [])
                ->where('panels', [])
                ->where('lists', [])));
});
