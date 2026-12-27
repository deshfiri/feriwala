<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Models\DeliveryChargeRule;
use App\Domain\Order\CodFeeRate;
use Database\Seeders\RolesAndPermissionsSeeder;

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
        'delivery_success_fee_percent' => '1.00',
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
        'delivery_success_fee_percent' => '1.00',
    ])->assertForbidden();
});

/*
 * The COD fee (owner's decision of 2026-12-14): the delivery success fee is
 * Banij's cash-on-delivery fee. One rate, set here, taken from the Partner's
 * profit on a COD sale and charged to the vendor at delivery. Since the Platform
 * fee (D140) it is only for orders placed before that, and says so.
 */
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
        'delivery_success_fee_percent' => '1.00',
        ...$overrides,
    ];
}

it('says it is the COD fee of older orders, and where the Platform fee is, in English and Bangla', function () {
    expect(__('delivery_settings.admin.delivery_success_fee_percent', [], 'en'))->toBe('COD fee on older orders (%)')
        ->and(__('delivery_settings.admin.delivery_success_fee_percent', [], 'bn'))->toBe('আগের অর্ডারের সিওডি ফি (%)')
        ->and(__('delivery_settings.admin.delivery_success_fee_percent_help', [], 'en'))->toBe('Only for orders paid before the Platform fee, and for older vendor payments. The Platform fee is in Settings, under Payments.')
        ->and(__('delivery_settings.admin.delivery_success_fee_percent_help', [], 'bn'))->toBe('শুধু প্ল্যাটফর্ম ফি চালুর আগে পরিশোধিত অর্ডার ও পুরোনো ভেন্ডর পেমেন্টে প্রযোজ্য। প্ল্যাটফর্ম ফি সেটিংসের পেমেন্ট অংশে।');
});

it('saves the COD fee from 0 to 100 to the hundredth, audited, and the COD fee rate follows it', function () {
    $staff = testPlatformStaff(PlatformRole::CourierManager);

    expect(app(CodFeeRate::class)->percent())->toBe('1.00');

    foreach (['100.01', '-1', '1.234', 'abc', ''] as $refused) {
        $this->actingAs($staff)->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['delivery_success_fee_percent' => $refused]))
            ->assertSessionHasErrors('delivery_success_fee_percent');
    }

    expect(AuditLog::query()->where('action', 'delivery_settings.updated')->count())->toBe(0);

    $this->actingAs($staff)->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['delivery_success_fee_percent' => '1.5']))
        ->assertSessionHasNoErrors();

    $entry = AuditLog::query()->where('action', 'delivery_settings.updated')->sole();
    expect(app(CodFeeRate::class)->percent())->toBe('1.50')
        ->and($entry->actor_id)->toBe($staff->id)
        ->and($entry->before['delivery_success_fee_percent'])->toBe('1')
        ->and($entry->after['delivery_success_fee_percent'])->toBe('1.5');

    $this->actingAs($staff)->get(route('admin.delivery-settings.index'))
        ->assertInertia(fn ($page) => $page->where('settings.delivery_success_fee_percent', '1.5'));

    // Both ends of the range are a rate.
    foreach (['0' => '0.00', '100' => '100.00'] as $sent => $rate) {
        $this->actingAs($staff)->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['delivery_success_fee_percent' => $sent]))
            ->assertSessionHasNoErrors();
        expect(app(CodFeeRate::class)->percent())->toBe($rate);
    }
});

it('lets only staff who may manage delivery settings change the COD fee', function () {
    $courier = testPlatformStaff(PlatformRole::CourierManager);
    $this->actingAs($courier)->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['delivery_success_fee_percent' => '2.00']))
        ->assertSessionHasNoErrors();

    // Pricing payments or finance is not managing delivery settings.
    foreach ([PlatformRole::PaymentManager, PlatformRole::FinanceManager, PlatformRole::OrderManager] as $role) {
        $this->actingAs(testPlatformStaff($role))->patch(route('admin.delivery-settings.update'), deliverySettingsPayload(['delivery_success_fee_percent' => '5.00']))
            ->assertForbidden();
    }

    expect(app(CodFeeRate::class)->percent())->toBe('2.00')
        ->and(AuditLog::query()->where('action', 'delivery_settings.updated')->count())->toBe(1);
});
