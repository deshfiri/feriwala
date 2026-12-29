<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Staff narrowing vendor allocations and payables to one order: the order's
 * reference however it is typed, the way every search box reads it.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
});

/** One vendor-filled line on an order, and what the vendor is owed for it. */
function supplierOrderFilterLine(Supplier $supplier, Order $order): SupplierPayable
{
    $offer = supplierTestOffer($supplier);
    $price = supplierTestOfferPriceVersion($offer);
    $rate = $offer->supplier_rate;

    $line = DB::table('order_items')->insertGetId([
        'public_id' => (string) str()->ulid(), 'order_id' => $order->id, 'line_number' => 1,
        'product_id' => $offer->product_id, 'product_variant_id' => $offer->product_variant_id,
        'sku' => 'SKU-'.str()->random(6), 'product_name' => 'Lamp', 'quantity' => 1, 'currency_code' => 'BDT',
        'unit_price' => '150.00', 'line_subtotal' => '150.00', 'line_total' => '150.00',
        'supplier_id' => $supplier->id, 'supplier_offer_id' => $offer->id, 'supplier_offer_price_change_id' => $price->id,
        'supplier_rate' => $rate->toDecimal(), 'platform_rate' => $offer->platform_rate->toDecimal(),
        'platform_margin' => $offer->platform_rate->minus($rate)->toDecimal(), 'supplier_currency_code' => 'BDT',
        'supplier_allocated_quantity' => 1, 'supplier_allocated_at' => now(), 'created_at' => now(),
    ]);

    return SupplierPayable::create([
        'supplier_id' => $supplier->id, 'order_id' => $order->id, 'order_item_id' => $line,
        'supplier_offer_id' => $offer->id, 'supplier_offer_price_change_id' => $price->id,
        'quantity' => 1, 'supplier_rate' => $rate, 'gross_amount' => $rate, 'currency_code' => 'BDT',
        'status' => 'pending', 'triggering_event' => 'order_placed', 'idempotency_key' => (string) str()->uuid(),
    ]);
}

it('finds an order\'s vendor lines and payables by its reference typed in small letters without its dashes', function () {
    $supplier = Supplier::factory()->create();
    $wanted = Order::factory()->create(['placed_at' => now()]);
    supplierOrderFilterLine($supplier, $wanted);
    supplierOrderFilterLine($supplier, Order::factory()->create(['placed_at' => now()]));
    $typed = strtolower(str_replace('-', '', $wanted->reference));

    $this->actingAs($this->staff)
        ->get(route('admin.supplier-allocations.index', ['order' => $typed]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('allocations.data', 1)
            ->where('allocations.data.0.order_reference', $wanted->reference));

    $this->actingAs($this->staff)
        ->get(route('admin.supplier-payables.index', ['order' => $typed]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('payables.data', 1)
            ->where('payables.data.0.order_reference', $wanted->reference));
});

it('lists the vendor lines of the whole last day of the days chosen', function () {
    supplierOrderFilterLine(Supplier::factory()->create(), Order::factory()->create(['placed_at' => '2026-11-01 08:00:00']));

    foreach (['2026-11-01' => 1, '2026-10-31' => 0] as $to => $lines) {
        $this->actingAs($this->staff)
            ->get(route('admin.supplier-allocations.index', ['date_from' => '2026-10-01', 'date_to' => $to]))
            ->assertInertia(fn (Assert $page) => $page->has('allocations.data', $lines));
    }
});
