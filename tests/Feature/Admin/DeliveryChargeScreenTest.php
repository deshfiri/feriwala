<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Order\Models\Order;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Admin → Delivery settings, the charges: one rate per zone (D37, D46), for
 * customer orders and wholesale purchases alike (D160), and wholesale's own where
 * it has one (D166), on the existing fee rules, changed only by closing a rule and
 * opening the next.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

/** The global rule in force now for a fee type. */
function deliveryChargeScreenRule(FeeType $type): ?FeeRule
{
    return FeeRule::query()->where('fee_type', $type->value)
        ->whereNull('package_id')
        ->effectiveAt(now()->toImmutable())
        ->first();
}

it('shows a rate per zone and nothing else, a server-worked preview, and whether checkout is ready', function () {
    deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '80.00');

    $this->actingAs($this->admin)
        ->get(route('admin.delivery-settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/delivery-settings/index')
            ->where('charges.rates.0.key', 'inside_dhaka')
            ->where('charges.rates.0.rule.amount.amount', '80.00')
            ->where('charges.rates.0.preview.subtotal.amount', '1000.00')
            ->where('charges.rates.0.preview.total.amount', '1080.00')
            // Wholesale pays the same until it is given its own.
            ->where('charges.rates.0.wholesale', null)
            ->where('charges.weight.wholesale.included_kg', null)
            ->where('charges.weight.wholesale.per_kg.0', ['zone' => 'inside_dhaka', 'amount' => null])
            ->where('charges.rates.1.key', 'sub_dhaka')
            ->where('charges.rates.1.rule', null)
            ->where('charges.rates.2.key', 'outside_dhaka')
            ->where('charges.rates.2.rule', null)
            ->has('charges.rates', 3)
            // Two zones have no rate, so nobody can check out there.
            ->where('charges.ready', false)
            ->where('can.manage_charges', true));
});

it('sets a rate and replaces it at the same instant, never editing a rule', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.delivery-charges.store'), ['rate' => 'inside_dhaka', 'amount' => '60'])
        ->assertSessionHasNoErrors();

    $first = deliveryChargeScreenRule(FeeType::CustomerDeliveryInsideDhaka);

    $this->actingAs($this->admin)
        ->post(route('admin.delivery-charges.store'), ['rate' => 'inside_dhaka', 'amount' => '80.50'])
        ->assertSessionHasNoErrors();

    $current = deliveryChargeScreenRule(FeeType::CustomerDeliveryInsideDhaka);

    expect($current->amount->toDecimal())->toBe('80.50')
        ->and($current->id)->not->toBe($first->id)
        ->and($first->refresh()->is_active)->toBeFalse()
        ->and($first->amount->toDecimal())->toBe('60.00')
        ->and($first->effective_until?->equalTo($current->effective_from))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'billing.fee_rule_created')->count())->toBe(2);
});

it('keeps the rates apart: Outside Dhaka is the existing website delivery fee', function () {
    $this->actingAs($this->admin)->post(route('admin.delivery-charges.store'), ['rate' => 'outside_dhaka', 'amount' => '120']);

    expect(deliveryChargeScreenRule(FeeType::WebsiteDelivery)?->amount->toDecimal())->toBe('120.00')
        ->and(deliveryChargeScreenRule(FeeType::CustomerDeliveryInsideDhaka))->toBeNull();
});

it('takes zero as free delivery, and deactivates a rate so its area fails closed', function () {
    $this->actingAs($this->admin)->post(route('admin.delivery-charges.store'), ['rate' => 'inside_dhaka', 'amount' => '0']);
    $this->actingAs($this->admin)->post(route('admin.delivery-charges.store'), ['rate' => 'sub_dhaka', 'amount' => '100']);
    $this->actingAs($this->admin)->post(route('admin.delivery-charges.store'), ['rate' => 'outside_dhaka', 'amount' => '60']);

    $this->actingAs($this->admin)
        ->get(route('admin.delivery-settings.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('charges.rates.0.rule.is_free', true)
            ->where('charges.ready', true));

    $this->actingAs($this->admin)
        ->delete(route('admin.delivery-charges.destroy', deliveryChargeScreenRule(FeeType::CustomerDeliveryInsideDhaka)->public_id))
        ->assertSessionHasNoErrors();

    expect(deliveryChargeScreenRule(FeeType::CustomerDeliveryInsideDhaka))->toBeNull()
        ->and(app(OrderDeliveryCharges::class)->missingRates())->toHaveCount(1);
});

it('gives wholesale a charge of its own in a zone, and takes it away when its box is emptied (D166)', function () {
    $save = fn (string $amount, ?string $wholesale) => $this->actingAs($this->admin)
        ->post(route('admin.delivery-charges.store'), ['rate' => 'sub_dhaka', 'amount' => $amount, 'wholesale_amount' => $wholesale])
        ->assertSessionHasNoErrors();

    $save('100', '75.50');
    $normal = deliveryChargeScreenRule(FeeType::CustomerDeliverySubDhaka);
    $own = deliveryChargeScreenRule(FeeType::WholesaleDeliverySubDhaka);

    $this->actingAs($this->admin)->get(route('admin.delivery-settings.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('charges.rates.1.rule.amount.amount', '100.00')
            ->where('charges.rates.1.wholesale.amount.amount', '75.50')
            ->where('charges.rates.1.wholesale.is_free', false)
            ->where('charges.rates.0.wholesale', null));

    // Only wholesale's changes: the normal charge keeps its rule.
    $save('100', '0');
    expect(deliveryChargeScreenRule(FeeType::CustomerDeliverySubDhaka)?->id)->toBe($normal->id)
        ->and(deliveryChargeScreenRule(FeeType::WholesaleDeliverySubDhaka)?->amount->isZero())->toBeTrue()
        ->and($own->refresh()->amount->toDecimal())->toBe('75.50');

    $save('100', '');
    expect(deliveryChargeScreenRule(FeeType::WholesaleDeliverySubDhaka))->toBeNull()
        ->and(deliveryChargeScreenRule(FeeType::CustomerDeliverySubDhaka)?->id)->toBe($normal->id);

    // A zone that is switched off is off for wholesale too.
    $save('100', '80');
    $this->actingAs($this->admin)->delete(route('admin.delivery-charges.destroy', $normal->public_id))->assertSessionHasNoErrors();
    expect(deliveryChargeScreenRule(FeeType::WholesaleDeliverySubDhaka))->toBeNull();
});

it('saves wholesale\'s own weight figures, each empty one staying the normal one (D166)', function () {
    $save = fn (array $own) => $this->actingAs($this->admin)->patch(route('admin.delivery-charges.weight'), [
        'included_kg' => '1', 'default_item_kg' => '0.5', 'per_kg_inside_dhaka' => '15', 'per_kg_sub_dhaka' => '20', 'per_kg_outside_dhaka' => '20', ...$own,
    ]);
    $shows = fn (?string $included, ?string $inside) => $this->actingAs($this->admin)->get(route('admin.delivery-settings.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('charges.weight.included_kg', '1')
            ->where('charges.weight.wholesale.included_kg', $included)
            ->where('charges.weight.wholesale.per_kg.0.amount', $inside === null ? null : fn ($amount) => $amount['amount'] === $inside)
            ->where('charges.weight.wholesale.per_kg.1.amount', null));

    $save(['wholesale_included_kg' => '2.5', 'wholesale_per_kg_inside_dhaka' => '0', 'wholesale_per_kg_sub_dhaka' => ''])->assertSessionHasNoErrors();
    $shows('2.5', '0.00');

    $save(['wholesale_included_kg' => '-1'])->assertSessionHasErrors('wholesale_included_kg');
    $save(['wholesale_per_kg_sub_dhaka' => '1.234'])->assertSessionHasErrors('wholesale_per_kg_sub_dhaka');
    $shows('2.5', '0.00');

    $save(['wholesale_included_kg' => '', 'wholesale_per_kg_inside_dhaka' => ''])->assertSessionHasNoErrors();
    $shows(null, null);
});

it('refuses a negative or over-precise amount, and anything that is not one of its rates', function () {
    $route = route('admin.delivery-charges.store');

    $this->actingAs($this->admin)->post($route, ['rate' => 'inside_dhaka', 'amount' => '-1'])->assertSessionHasErrors('amount');
    $this->actingAs($this->admin)->post($route, ['rate' => 'inside_dhaka', 'amount' => '10.555'])->assertSessionHasErrors('amount');
    $this->actingAs($this->admin)->post($route, ['rate' => 'registration', 'amount' => '10'])->assertSessionHasErrors('rate');
    $this->actingAs($this->admin)->post($route, ['rate' => 'inside_dhaka', 'amount' => '10', 'wholesale_amount' => '-1'])->assertSessionHasErrors('wholesale_amount');
    // Wholesale's flat charge is gone (D160): its own is set beside a zone's.
    $this->actingAs($this->admin)->post($route, ['rate' => 'wholesale', 'amount' => '10'])->assertSessionHasErrors('rate');

    $registration = FeeRule::create([
        'fee_type' => FeeType::Registration->value, 'currency_code' => 'BDT',
        'amount' => Money::fromDecimal('500.00'), 'effective_from' => now()->subDay(),
    ]);

    $this->actingAs($this->admin)->delete(route('admin.delivery-charges.destroy', $registration->public_id))->assertNotFound();

    expect(FeeRule::query()->count())->toBe(1)
        ->and($registration->refresh()->is_active)->toBeTrue();
});

it('has a deployment readiness check that fails until every zone has a rate', function () {
    $this->artisan('delivery-charges:check')
        ->expectsOutputToContain(OrderDeliveryCharges::NOT_CONFIGURED_MESSAGE)
        ->assertFailed();

    deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '80.00');
    $this->artisan('delivery-charges:check')->assertFailed();

    deliveryTestRate(FeeType::CustomerDeliverySubDhaka, '100.00');
    $this->artisan('delivery-charges:check')->assertFailed();

    deliveryTestRate(FeeType::WebsiteDelivery, '0.00');
    $this->artisan('delivery-charges:check')->assertSuccessful();
});

it('is closed to staff without the billing permission, and to partners', function () {
    $outsider = testPlatformStaff(PlatformRole::InventoryManager);

    $this->actingAs($outsider)->get(route('admin.delivery-settings.index'))->assertForbidden();
    $this->actingAs($outsider)->post(route('admin.delivery-charges.store'), ['rate' => 'inside_dhaka', 'amount' => '1'])->assertForbidden();
    $this->actingAs(testBusinessAccount()->owner)->get(route('admin.delivery-settings.index'))->assertForbidden();

    expect(FeeRule::query()->count())->toBe(0);
});

it('never touches an order already placed when a rate changes', function () {
    deliveryTestRate(FeeType::WebsiteDelivery, '60.00');
    $order = Order::factory()->create([
        'delivery' => Money::fromDecimal('60.00'),
        'total' => Money::fromDecimal('1060.00'),
    ]);

    $this->actingAs($this->admin)->post(route('admin.delivery-charges.store'), ['rate' => 'outside_dhaka', 'amount' => '150']);

    expect($order->refresh()->delivery->toDecimal())->toBe('60.00')
        ->and($order->total->toDecimal())->toBe('1060.00')
        // Placed before the snapshot existed: nothing is guessed for it.
        ->and($order->delivery_area)->toBeNull();
});
