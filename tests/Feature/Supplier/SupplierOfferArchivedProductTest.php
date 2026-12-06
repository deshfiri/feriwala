<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Supplier\Models\Supplier;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;

/*
 * An offer outlives its Product being archived (soft-deleted). Every screen
 * that lists offers must still open and name the Product, rather than fail
 * with a server error on the missing relation.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->supplier = Supplier::factory()->create();
    $this->product = websiteTestProduct(['name' => 'Archived kettle']);
    $this->offer = supplierTestOffer($this->supplier, $this->product);

    $this->product->delete();
});

it('still opens the admin offer list and detail', function () {
    $this->actingAs(testPlatformStaff(PlatformRole::SupplierManager))
        ->get(route('admin.supplier-offers.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('offers.data.0.product_name', 'Archived kettle'));

    $this->actingAs(testPlatformStaff(PlatformRole::SupplierManager))
        ->get(route('admin.supplier-offers.show', $this->offer->public_id))
        ->assertOk();
});

it('still opens the supplier\'s own offers and stock pages', function () {
    supplierTestSignIn($this->supplier);

    $this->get(route('supplier.offers.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('offers.data.0.product_name', 'Archived kettle'));
    $this->get(route('supplier.offers.show', $this->offer->public_id))->assertOk();
    $this->get(route('supplier.stock.index'))->assertOk();
});

it('still answers the supplier app\'s offers and stock', function () {
    Sanctum::actingAs($this->supplier);

    $this->getJson(route('mobile.v1.supplier.offers.index'))
        ->assertOk()
        ->assertJsonPath('data.0.product_name', 'Archived kettle');
    $this->getJson(route('mobile.v1.supplier.stock.index'))->assertOk();
});
