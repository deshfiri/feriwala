<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\StuckOrderThresholds;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Stuck-order alerts (D58): orders standing too long in one stage, flagged on
 * the order list, filterable, counted on the dashboard, with limits staff set.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->manager = testPlatformStaff(PlatformRole::OrderManager);
});

/** An order whose stage has stood still for the given number of days. */
function stuckOrderAged(OrderStage $stage, int $days): Order
{
    $order = Order::factory()->create(['business_account_id' => test()->account->id]);

    Order::query()->whereKey($order->id)->update([
        'stage' => $stage->value,
        'stage_changed_at' => now()->subDays($days)->subMinute(),
    ]);

    return $order->refresh();
}

it('stamps when the stage changes, and only then', function () {
    $this->freezeTime();
    $order = Order::factory()->create(['business_account_id' => $this->account->id]);

    expect($order->stage_changed_at?->toIso8601String())->toBe(now()->toIso8601String());

    $this->travel(3)->days();
    $order->forceFill(['hold_reason' => 'Noted, not held.'])->save();
    expect($order->refresh()->stage_changed_at?->toIso8601String())->toBe(now()->subDays(3)->toIso8601String());

    $order->forceFill(['held_at' => now(), 'hold_reason' => 'Held for review.']);
    $order->moveTo(OrderStatus::OnHold, new StatusChange(reason: 'Test move.'), OrderStatusChangeSource::Staff);

    expect($order->refresh()->stage)->toBe(OrderStage::OnHold)
        ->and($order->stage_changed_at?->toIso8601String())->toBe(now()->toIso8601String());
});

it('flags an order once it passes its stage\'s limit, never in a stage an order ends in, and not when the limit is off', function () {
    $thresholds = app(StuckOrderThresholds::class);
    $now = now()->toImmutable();

    // Shipped: 7 days by default.
    expect($thresholds->stuckFor(stuckOrderAged(OrderStage::Shipped, 6), $now))->toBeNull()
        ->and($thresholds->stuckFor(stuckOrderAged(OrderStage::Shipped, 9), $now))->toBe(9)
        ->and($thresholds->stuckFor(stuckOrderAged(OrderStage::Delivered, 90), $now))->toBeNull()
        ->and($thresholds->stuckFor(stuckOrderAged(OrderStage::Cancelled, 90), $now))->toBeNull();

    $thresholds->configure(testPlatformStaff(PlatformRole::SuperAdmin), ['shipped' => 0]);

    expect($thresholds->stuckFor(stuckOrderAged(OrderStage::Shipped, 30), $now))->toBeNull()
        ->and($thresholds->days()['pending'])->toBe(2);
});

it('narrows the order list to stuck orders, marks each row, and counts the tabs under the filter', function () {
    $stuckShipped = stuckOrderAged(OrderStage::Shipped, 8);
    $stuckPacked = stuckOrderAged(OrderStage::Packed, 3);
    stuckOrderAged(OrderStage::Shipped, 2);
    stuckOrderAged(OrderStage::Delivered, 40);

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index', ['stuck' => 1]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/index')
            ->where('filters.stuck', true)
            ->has('orders.data', 2)
            ->where('orders.data', fn ($rows) => collect($rows)->pluck('stuck_days', 'id')->all() === [
                $stuckShipped->public_id => 8,
                $stuckPacked->public_id => 3,
            ] || collect($rows)->pluck('stuck_days', 'id')->all() === [
                $stuckPacked->public_id => 3,
                $stuckShipped->public_id => 8,
            ])
            ->where('counts.all', 2)
            ->where('counts.shipped', 1)
            ->where('counts.delivered', 0));

    $this->actingAs($this->manager)
        ->get(route('admin.orders.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.stuck', false)
            ->has('orders.data', 4));
});

it('counts stuck orders on the admin dashboard and links to the filtered list', function () {
    stuckOrderAged(OrderStage::OutForDelivery, 5);
    stuckOrderAged(OrderStage::OnHold, 6);
    stuckOrderAged(OrderStage::OnHold, 1);

    $page = $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->get(route('admin.dashboard'))
        ->assertOk();

    $card = collect($page->viewData('page')['props']['cards'])->firstWhere('key', 'orders_stuck');

    expect($card['value'])->toBe(2)
        ->and($card['href'])->toBe(route('admin.orders.index', ['stuck' => 1]))
        ->and(app(StuckOrderThresholds::class)->counts()['stages'])->toEqualCanonicalizing(['out_for_delivery' => 1, 'on_hold' => 1]);
});

it('lets only a payments administrator change the limits, checks them, and audits the change', function () {
    $days = StuckOrderThresholds::DEFAULTS;

    $this->actingAs($this->manager)
        ->put(route('admin.gateways.stuck-orders.update'), ['days' => $days])
        ->assertForbidden();

    $admin = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->actingAs($admin)
        ->put(route('admin.gateways.stuck-orders.update'), ['days' => [...$days, 'shipped' => 91]])
        ->assertSessionHasErrors('days.shipped');

    $this->actingAs($admin)
        ->put(route('admin.gateways.stuck-orders.update'), ['days' => [...$days, 'shipped' => 10, 'pending' => 0]])
        ->assertSessionHasNoErrors();

    expect(app(StuckOrderThresholds::class)->days())->toMatchArray(['shipped' => 10, 'pending' => 0, 'packed' => 2]);

    $log = AuditLog::query()->where('action', 'orders.stuck_thresholds_updated')->sole();
    expect($log->before['shipped'])->toBe(7)
        ->and($log->after['shipped'])->toBe(10);

    $this->actingAs($admin)
        ->get(route('admin.gateways.switches'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('stuck_orders.days.shipped', 10)
            ->where('stuck_orders.max', StuckOrderThresholds::CEILING));
});
