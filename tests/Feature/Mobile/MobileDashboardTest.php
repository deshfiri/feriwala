<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Order\Models\Order;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * The business home screen over the mobile API (§33.3): the web dashboard's own
 * overview — sales and orders placed, profit credited, orders by stage — only
 * ever for the signed-in person's business, and only what they may see.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
    $this->account = testBusinessAccount();
    $this->owner = $this->account->owner;
});

function mobileDashboardOrder(int $accountId, string $subtotal, string $stage, string $placedAt = '2026-12-14 10:00'): Order
{
    $order = Order::factory()->fromStorefront()->create([
        'business_account_id' => $accountId,
        'subtotal' => Money::fromDecimal($subtotal),
        'total' => Money::fromDecimal($subtotal),
        'placed_at' => CarbonImmutable::parse($placedAt),
    ]);
    DB::table('orders')->where('id', $order->id)->update(['stage' => $stage]);

    return $order;
}

test('the owner sees their own sales, orders and stages, and nobody else\'s', function () {
    mobileDashboardOrder($this->account->id, '1200.00', 'delivered');
    mobileDashboardOrder($this->account->id, '800.50', 'cancelled');
    mobileDashboardOrder($this->account->id, '300.00', 'returned');
    mobileDashboardOrder(testBusinessAccount()->id, '9000.00', 'delivered');

    // Bought from Banij, not sold: no part of their sales (2026-12-18).
    Order::factory()->create(['business_account_id' => $this->account->id, 'subtotal' => Money::fromDecimal('50000.00'), 'total' => Money::fromDecimal('50000.00'), 'placed_at' => CarbonImmutable::parse('2026-12-14 10:00')]);

    Sanctum::actingAs($this->owner);

    $this->getJson(route('mobile.v1.dashboard.show'))
        ->assertOk()
        ->assertJsonPath('data.filters.period', 'all_time')
        ->assertJsonPath('data.overview.sales_placed.value.amount', '2300.50')
        ->assertJsonPath('data.overview.sales_placed.formatted', '৳2,300.50')
        ->assertJsonPath('data.overview.orders_placed.value', 3)
        ->assertJsonPath('data.overview.profit_released.value.amount', '0.00')
        ->assertJsonPath('data.overview.stages.total', 3)
        ->assertJsonPath('data.overview.stages.delivery_success.numerator', 1)
        ->assertJsonPath('data.overview.stages.delivery_success.denominator', 2)
        ->assertJsonPath('data.overview.stages.delivery_success.formatted', '50.0%')
        ->assertJsonPath('data.overview.stages.cancellation.numerator', 1)
        ->assertJsonPath('data.overview.stages.cancellation.formatted', '33.3%')
        ->assertJsonPath('data.overview.stages.return.numerator', 1)
        ->assertJsonCount(3, 'data.overview.stages.slices');
});

test('a period narrows the overview to the orders placed in it', function () {
    mobileDashboardOrder($this->account->id, '1200.00', 'pending');
    mobileDashboardOrder($this->account->id, '500.00', 'pending', '2026-10-01 10:00');

    Sanctum::actingAs($this->owner);

    $this->getJson(route('mobile.v1.dashboard.show', ['period' => 'last_7_days']))
        ->assertOk()
        ->assertJsonPath('data.filters.period', 'last_7_days')
        ->assertJsonPath('data.filters.from', '2026-12-09')
        ->assertJsonPath('data.overview.sales_placed.value.amount', '1200.00')
        ->assertJsonPath('data.overview.orders_placed.value', 1)
        ->assertJsonPath('data.overview.stages.awaiting_processing', 1);

    $this->getJson(route('mobile.v1.dashboard.show', ['period' => 'nonsense']))
        ->assertOk()
        ->assertJsonPath('data.filters.period', 'all_time')
        ->assertJsonPath('data.overview.orders_placed.value', 2);
});

test('a member who may not see orders gets no sales or stages, but still the profit', function () {
    mobileDashboardOrder($this->account->id, '1200.00', 'delivered');
    $staff = User::factory()->staffOf($this->account, AccountRole::Staff)->create();

    Sanctum::actingAs($staff);

    $this->getJson(route('mobile.v1.dashboard.show'))
        ->assertOk()
        ->assertJsonPath('data.overview.sales_placed', null)
        ->assertJsonPath('data.overview.orders_placed', null)
        ->assertJsonPath('data.overview.stages', null)
        ->assertJsonPath('data.overview.profit_released.value.amount', '0.00');
});
