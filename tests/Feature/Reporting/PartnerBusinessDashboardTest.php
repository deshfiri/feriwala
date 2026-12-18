<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A partner's own business overview on their dashboard: the admin dashboard's
 * figures, only ever for this business, whatever the address asks for, and
 * only what this member may open elsewhere.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
    $this->account = testBusinessAccount();
    $this->owner = $this->account->owner;
});

/** An order a customer placed on one of the business's websites. */
function partnerDashboardOrder(int $accountId, string $subtotal, string $placedAt = '2026-12-14 10:00'): Order
{
    $order = Order::factory()->fromStorefront()->create([
        'business_account_id' => $accountId,
        'subtotal' => Money::fromDecimal($subtotal),
        'total' => Money::fromDecimal($subtotal),
        'placed_at' => CarbonImmutable::parse($placedAt),
    ]);
    DB::table('orders')->where('id', $order->id)->update(['stage' => 'pending']);

    return $order;
}

it('shows the owner their own business only, even when the address names another', function () {
    partnerDashboardOrder($this->account->id, '1200.00');
    $other = testBusinessAccount();
    partnerDashboardOrder($other->id, '9000.00');

    $this->actingAs($this->owner)
        ->get(route('dashboard', ['partner' => $other->public_id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.partner.value', $this->account->public_id)
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('kpis.sales_placed.value.amount', '1200.00')
                ->where('kpis.orders.value', 1)
                ->where('charts.stages.total', 1)
                // The area-by-area panels are off the partner dashboard (decided 2026-12-15).
                ->missing('panels')
                ->has('lists.recent_orders', 1)));
});

it('counts what customers bought as sales, never the partner\'s own wholesale purchases', function () {
    partnerDashboardOrder($this->account->id, '1200.00');
    // Bought from Banij, not sold (D79).
    $purchase = Order::factory()->create([
        'business_account_id' => $this->account->id,
        'subtotal' => Money::fromDecimal('50000.00'),
        'total' => Money::fromDecimal('50000.00'),
        'placed_at' => CarbonImmutable::parse('2026-12-14 11:00'),
    ]);
    expect($purchase->source->value)->toBe('erp_wholesale');

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $loaded) => $loaded
            ->where('kpis.sales_placed.value.amount', '1200.00')
            ->where('kpis.orders.value', 1)
            ->where('charts.stages.total', 1)
            // Still one of their orders, so it is listed as one.
            ->has('lists.recent_orders', 2)));
});

it('shows the partner today so far against yesterday by this time, and what was delivered and an average order', function () {
    // It is 12:00 on 15 December; the helper's own order is yesterday at 10:00.
    partnerDashboardOrder($this->account->id, '500.00');
    partnerDashboardOrder($this->account->id, '800.00', '2026-12-15 09:00');
    // Their own purchase today is not a sale (D79), nor is another business's order.
    Order::factory()->create([
        'business_account_id' => $this->account->id,
        'subtotal' => Money::fromDecimal('50000.00'),
        'total' => Money::fromDecimal('50000.00'),
        'placed_at' => CarbonImmutable::parse('2026-12-15 10:00'),
    ]);
    partnerDashboardOrder(testBusinessAccount()->id, '9000.00', '2026-12-15 09:00');

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('today')
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('today.sales_placed.value.amount', '800.00')
                ->where('today.sales_placed.previous', '৳500.00')
                ->where('today.orders.value', 1)
                ->where('today.orders.previous', '1')
                ->where('today.profit_released.value.amount', '0.00')
                ->has('today.sales_delivered')
                // The period below, all time: two orders, ৳650 on average.
                ->where('kpis.average_order.value.amount', '650.00')
                ->has('kpis.sales_delivered')
                // What is still waiting to be paid, and the business behind it.
                ->where('kpis.profit_holding.value.amount', '0.00')
                ->where('kpis.customers.value', 0)
                ->where('kpis.live_websites.value', 0)));
});

it('links recent orders to the partner\'s own screens, never the admin\'s', function () {
    partnerDashboardOrder($this->account->id, '500.00');

    $this->actingAs($this->owner)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $loaded) => $loaded
            ->where('lists.recent_orders.0.href', fn (string $href) => ! str_contains($href, '/admin/'))));
});

it('ignores a website that is not this business\'s', function () {
    $theirs = Website::factory()->forAccount(testBusinessAccount())->create();
    $mine = Website::factory()->forAccount($this->account)->create();

    $this->actingAs($this->owner)
        ->get(route('dashboard', ['website' => $theirs->public_id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.website', null)
            ->where('websiteOptions', [['value' => $mine->public_id, 'label' => $mine->name]]));
});

it('keeps sales away from a member who may not see orders, and shows them the wallet', function () {
    partnerDashboardOrder($this->account->id, '1200.00');
    $staff = User::factory()->staffOf($this->account, AccountRole::Staff)->create();

    $this->actingAs($staff)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('websiteOptions', [])
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->missing('kpis.sales_placed')
                ->missing('kpis.orders')
                ->missing('kpis.average_order')
                ->missing('kpis.customers')
                ->has('kpis.profit_released')
                ->has('kpis.profit_holding')
                ->missing('today.sales_placed')
                ->has('today.profit_released')
                ->where('charts', [])
                ->missing('panels')
                ->where('lists', [])));
});
