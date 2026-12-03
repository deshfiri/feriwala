<?php

use App\Domain\Supplier\Actions\OpenSupplierWallet;
use App\Domain\Supplier\Data\SupplierPostingContext;
use App\Domain\Supplier\Enums\ListingStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\SupplierWalletService;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;

/*
 * The Supplier landing screen over the mobile API (D25, P13-1): the same
 * figures as the web dashboard, self-scoped, money as exact decimal strings,
 * and no snapshot until the supplier is operational.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->supplier = Supplier::factory()->create();
    $this->stranger = Supplier::factory()->create();
});

test('an operational supplier sees only its own figures', function () {
    supplierTestListing($this->supplier, status: ListingStatus::Approved);
    supplierTestListing($this->supplier, status: ListingStatus::Submitted);
    supplierTestListing($this->stranger, status: ListingStatus::Approved);
    supplierTestOffer($this->supplier); // stock quantity 10
    supplierTestOffer($this->stranger);

    app(SupplierWalletService::class)->credit(
        app(OpenSupplierWallet::class)->handle($this->supplier, Currency::BDT),
        Money::fromDecimal('1250.50', Currency::BDT),
        new SupplierPostingContext(source: 'manual', description: 'Test funding', idempotencyKey: 'mobile-supplier-dashboard-test'),
    );

    Sanctum::actingAs($this->supplier);

    $this->getJson(route('mobile.v1.supplier.dashboard'))
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.is_operational', true)
        ->assertJsonPath('data.snapshot.active_listings', 1)
        ->assertJsonPath('data.snapshot.pending_listings', 1)
        ->assertJsonPath('data.snapshot.active_offers', 1)
        ->assertJsonPath('data.snapshot.stock_available', 10)
        ->assertJsonPath('data.snapshot.withdrawals_pending', 0)
        ->assertJsonPath('data.snapshot.payables.pending.amount', '0.00')
        ->assertJsonPath('data.snapshot.wallet.total.amount', '1250.50')
        ->assertJsonPath('data.snapshot.wallet.reserved.amount', '0.00');
});

test('a supplier without a wallet gets a null wallet and zeroed payables', function () {
    Sanctum::actingAs($this->supplier);

    $this->getJson(route('mobile.v1.supplier.dashboard'))
        ->assertOk()
        ->assertJsonPath('data.snapshot.wallet', null)
        ->assertJsonPath('data.snapshot.payables.settled.amount', '0.00');
});

test('a supplier that is not yet operational gets its status and no snapshot', function () {
    Sanctum::actingAs(Supplier::factory()->verificationPending()->create());

    $this->getJson(route('mobile.v1.supplier.dashboard'))
        ->assertOk()
        ->assertJsonPath('data.status', 'verification_pending')
        ->assertJsonPath('data.is_operational', false)
        ->assertJsonPath('data.snapshot', null);
});

test('the dashboard needs a supplier token', function () {
    $this->getJson(route('mobile.v1.supplier.dashboard'))->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());

    $this->getJson(route('mobile.v1.supplier.dashboard'))
        ->assertForbidden()
        ->assertJsonPath('code', 'wrong_audience');
});
