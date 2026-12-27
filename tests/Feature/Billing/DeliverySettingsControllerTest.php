<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\DeliveryChargeSettings;
use App\Domain\Billing\Models\DeliveryChargeRule;
use App\Support\Money\Currency;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;

/*
 * The admin delivery-charge settings screen, gated on its own
 * `delivery_settings.*` permissions rather than any courier or order
 * ability (beta-critical batch, Commit 2).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('lets a CourierManager view, save settings and manage rules', function () {
    $staff = testPlatformStaff(PlatformRole::CourierManager);

    $this->actingAs($staff)
        ->get(route('admin.delivery-settings.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/delivery-settings/index')
            ->where('can.edit', true)
            ->where('can.manage_settings', true));

    $this->actingAs($staff)->patch(route('admin.delivery-settings.update'), [
        'volumetric_divisor' => 5000,
        'use_greater_of_actual_and_volumetric' => true,
        'additional_per_kg_charge' => '10.00',
        'per_box_charge' => '15.00',
        'fragile_handling_charge' => '20.00',
        'minimum_charge' => '50.00',
    ])->assertSessionHasNoErrors();

    $this->actingAs($staff)->post(route('admin.delivery-settings.rules.store'), [
        'weight_from_grams' => 0,
        'base_charge' => '60.00',
        'effective_from' => now()->toDateTimeString(),
    ])->assertSessionHasNoErrors();

    expect(DeliveryChargeRule::query()->count())->toBe(1);
});

it('refuses a staff member without any delivery_settings permission', function () {
    $staff = testPlatformStaff(PlatformRole::OrderManager);

    $this->actingAs($staff)
        ->get(route('admin.delivery-settings.index'))
        ->assertForbidden();
});

it('shows view-only screen state without edit abilities for a viewer without the edit permission', function () {
    // ProductManager has no delivery_settings grant at all -- confirms the
    // permission is genuinely its own, not inherited from an unrelated role.
    $staff = testPlatformStaff(PlatformRole::ProductManager);

    $this->actingAs($staff)
        ->get(route('admin.delivery-settings.index'))
        ->assertForbidden();

    $this->actingAs($staff)->patch(route('admin.delivery-settings.update'), [
        'volumetric_divisor' => 5000,
        'use_greater_of_actual_and_volumetric' => true,
        'additional_per_kg_charge' => '10.00',
        'per_box_charge' => '15.00',
        'fragile_handling_charge' => '20.00',
        'minimum_charge' => '50.00',
    ])->assertForbidden();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function deliverySettingsPayload(array $overrides = []): array
{
    return [
        'volumetric_divisor' => 5000,
        'use_greater_of_actual_and_volumetric' => true,
        'additional_per_kg_charge' => '10.00',
        'per_box_charge' => '15.00',
        'fragile_handling_charge' => '20.00',
        'minimum_charge' => '50.00',
        ...$overrides,
    ];
}

it('records who changed the settings, and what they were before', function () {
    $staff = testPlatformStaff(PlatformRole::CourierManager);

    foreach (['1.234', 'abc', ''] as $refused) {
        $this->actingAs($staff)->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['minimum_charge' => $refused]))
            ->assertSessionHasErrors('minimum_charge');
    }

    expect(AuditLog::query()->where('action', 'delivery_settings.updated')->count())->toBe(0);

    $this->actingAs($staff)->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['minimum_charge' => '45.00']))
        ->assertSessionHasNoErrors();

    $entry = AuditLog::query()->where('action', 'delivery_settings.updated')->sole();
    expect($entry->actor_id)->toBe($staff->id)
        ->and($entry->before['minimum_charge'])->toBe('0.00')
        ->and($entry->after['minimum_charge'])->toBe('45.00');

    $this->actingAs($staff)->get(route('admin.delivery-settings.index'))
        ->assertInertia(fn ($page) => $page->where('settings.minimum_charge.amount', '45.00'));
});

it('lets only staff who may manage delivery settings change them', function () {
    $courier = testPlatformStaff(PlatformRole::CourierManager);
    $this->actingAs($courier)->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['per_box_charge' => '2.00']))
        ->assertSessionHasNoErrors();

    // Pricing payments or finance is not managing delivery settings.
    foreach ([PlatformRole::PaymentManager, PlatformRole::FinanceManager, PlatformRole::OrderManager] as $role) {
        $this->actingAs(testPlatformStaff($role))->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['per_box_charge' => '5.00']))
            ->assertForbidden();
    }

    expect(app(DeliveryChargeSettings::class)->perBoxCharge(Currency::BDT)->toDecimal())->toBe('2.00')
        ->and(AuditLog::query()->where('action', 'delivery_settings.updated')->count())->toBe(1);
});

/*
 * The COD fee was set here until the Platform fee replaced it (D140), which is set in
 * Settings → Payments. An order paid before that keeps the rate it was settled at.
 */
it('no longer has the COD fee, and takes none', function () {
    $staff = testPlatformStaff(PlatformRole::CourierManager);

    $this->actingAs($staff)->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['delivery_success_fee_percent' => '5.00']))
        ->assertSessionHasNoErrors();

    expect(DB::table('settings')->where('key', 'delivery.success_fee_percent')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'delivery_settings.updated')->sole()->after)->not->toHaveKey('delivery_success_fee_percent');

    $this->actingAs($staff)->get(route('admin.delivery-settings.index'))
        ->assertInertia(fn ($page) => $page->has('settings')->missing('settings.delivery_success_fee_percent'));
});
