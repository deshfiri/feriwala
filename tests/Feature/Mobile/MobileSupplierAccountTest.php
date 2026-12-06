<?php

use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * The Supplier's own account, KYC, addresses and payout methods over the mobile
 * API (D25). The controllers mirror the web portal; these tests pin that each is
 * reachable, self-scoped, and gated by status exactly as the web is.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
    Storage::fake('kyc');
});

function mobileSupplierAccountNotify(Supplier $supplier, string $event = 'supplier.approved'): string
{
    $id = (string) Str::uuid();

    $supplier->notifications()->create([
        'id' => $id,
        'type' => 'App\\Notifications\\Supplier\\SupplierLifecycleNotification',
        'data' => ['event' => $event],
    ]);

    return $id;
}

test('a supplier lists and reads only its own notifications', function () {
    $supplier = Supplier::factory()->create();
    $stranger = Supplier::factory()->create();
    $mine = mobileSupplierAccountNotify($supplier);
    $theirs = mobileSupplierAccountNotify($stranger);

    Sanctum::actingAs($supplier);

    $this->getJson(route('mobile.v1.supplier.notifications.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine)
        ->assertJsonPath('data.0.is_read', false);

    $this->postJson(route('mobile.v1.supplier.notifications.read-one', $theirs))->assertNotFound();
    $this->postJson(route('mobile.v1.supplier.notifications.read-one', $mine))->assertNoContent();

    expect($supplier->unreadNotifications()->count())->toBe(0)
        ->and($stranger->unreadNotifications()->count())->toBe(1);

    mobileSupplierAccountNotify($supplier);
    $this->postJson(route('mobile.v1.supplier.notifications.read'))->assertNoContent();

    expect($supplier->unreadNotifications()->count())->toBe(0);
});

test('a supplier in review reaches its profile, verification and KYC', function () {
    KycDocumentType::factory()->create(['audience' => KycAudience::Supplier, 'key' => 'trade_licence']);
    $supplier = Supplier::factory()->kycPending()->create();

    Sanctum::actingAs($supplier);

    $this->getJson(route('mobile.v1.supplier.profile.show'))->assertOk();
    $this->getJson(route('mobile.v1.supplier.verification.show'))
        ->assertOk()
        ->assertJsonStructure(['email_verified', 'mobile_verified', 'mobile_required', 'is_complete']);

    $this->getJson(route('mobile.v1.supplier.kyc.show'))
        ->assertOk()
        ->assertJsonPath('data.supplier_status', $supplier->status->value)
        ->assertJsonStructure(['data' => ['batch', 'round' => ['id', 'status', 'is_editable'], 'history', 'requirements']]);
});

test('addresses and payout methods are closed until the supplier is operational', function () {
    Sanctum::actingAs(Supplier::factory()->kycPending()->create());

    $this->getJson(route('mobile.v1.supplier.addresses.index'))
        ->assertForbidden()
        ->assertJsonPath('code', 'supplier_not_operational');
    $this->getJson(route('mobile.v1.supplier.payout-methods.index'))
        ->assertForbidden()
        ->assertJsonPath('code', 'supplier_not_operational');
});

test('an operational supplier reaches its addresses and payout methods', function () {
    Sanctum::actingAs(Supplier::factory()->create());

    $this->getJson(route('mobile.v1.supplier.addresses.index'))->assertOk()->assertJsonPath('data', []);
    $this->getJson(route('mobile.v1.supplier.payout-methods.index'))->assertOk()->assertJsonPath('data', []);
});

test('a forgotten password can be asked for without a token', function () {
    $supplier = Supplier::factory()->create();

    $this->postJson(route('mobile.v1.supplier.password.forgot'), ['email' => $supplier->email])
        ->assertOk();
});

test('the account routes need a supplier token', function () {
    $this->getJson(route('mobile.v1.supplier.kyc.show'))->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());

    $this->getJson(route('mobile.v1.supplier.notifications.index'))
        ->assertForbidden()
        ->assertJsonPath('code', 'wrong_audience');
});
