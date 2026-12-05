<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Supplier\Enums\OfferStatus;
use App\Domain\Supplier\Enums\SupplyMode;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;

/*
 * The Supplier portal's Allocations screens read the same lines as the mobile
 * API: a line staff allocated to the Supplier is its own, and on a line split
 * between Suppliers each sees only its own quantity, rate and payable.
 */

function supplierPortalAllocatedOffer(Supplier $supplier, int $productId, string $supplierRate): SupplierOffer
{
    $offer = SupplierOffer::create([
        'supplier_id' => $supplier->id,
        'product_id' => $productId,
        'status' => OfferStatus::Active,
        'supplier_rate' => Money::fromDecimal($supplierRate, Currency::BDT),
        'platform_rate' => Money::fromDecimal('700.00', Currency::BDT),
        'currency_code' => 'BDT',
        'activated_at' => now(),
        'supply_mode' => SupplyMode::OnDemand->value,
        'fulfilment_capacity' => null,
        'lead_time_days' => null,
    ]);
    supplierTestOfferPriceVersion($offer);

    return $offer;
}

/**
 * A three-unit line staff split: two units to `$first` at 500.00, one to `$second` at 450.00.
 */
function supplierPortalAllocatedSplitLine(Supplier $first, Supplier $second): OrderItem
{
    $product = websiteTestProduct(['name' => 'Portal Split Product']);
    $staff = testPlatformStaff(PlatformRole::Admin);

    $line = OrderItem::create([
        'order_id' => Order::factory()->create()->id,
        'line_number' => 1,
        'product_id' => $product->id,
        'sku' => $product->sku,
        'product_name' => $product->name,
        'quantity' => 3,
        'currency_code' => 'BDT',
        'unit_price' => Money::fromDecimal('700.00', Currency::BDT),
        'line_subtotal' => Money::fromDecimal('2100.00', Currency::BDT),
        'line_total' => Money::fromDecimal('2100.00', Currency::BDT),
        'created_at' => now(),
    ]);

    app(AllocateOrderLineSource::class)->handle(
        $line, AllocationSourceType::SupplierOffer, supplierPortalAllocatedOffer($first, $product->id, '500.00')->public_id,
        $staff, 'Split: first part.', quantity: 2,
    );
    app(AllocateOrderLineSource::class)->handle(
        $line, AllocationSourceType::SupplierOffer, supplierPortalAllocatedOffer($second, $product->id, '450.00')->public_id,
        $staff, 'Split: the rest.', quantity: 1,
    );

    return $line;
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->supplier = Supplier::factory()->create();
    $this->other = Supplier::factory()->create();
    $this->line = supplierPortalAllocatedSplitLine($this->supplier, $this->other);
});

test('a staff-allocated line is listed with only this supplier\'s share', function () {
    $payable = SupplierPayable::query()->where('order_item_id', $this->line->id)->where('supplier_id', $this->supplier->id)->sole();

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.allocations.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('allocations.data', 1)
            ->where('allocations.data.0.id', $this->line->public_id)
            ->where('allocations.data.0.quantity', 2)
            ->where('allocations.data.0.supplier_rate.amount', '500.00')
            ->where('allocations.data.0.payable.id', $payable->public_id));
});

test('the detail shows the other supplier only its own share and payable', function () {
    $payable = SupplierPayable::query()->where('order_item_id', $this->line->id)->where('supplier_id', $this->other->id)->sole();

    $this->actingAs($this->other, 'supplier')
        ->get(route('supplier.allocations.show', $this->line->public_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('allocation.quantity', 1)
            ->where('allocation.supplier_rate.amount', '450.00')
            ->where('allocation.payable.id', $payable->public_id)
            ->where('allocation.payable.gross_amount.amount', '450.00')
            ->where('allocation.payable.reversals', []));
});

test('a supplier with nothing allocated sees an empty list and cannot open another\'s line', function () {
    $stranger = Supplier::factory()->create();

    $this->actingAs($stranger, 'supplier')
        ->get(route('supplier.allocations.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('allocations.data', 0));

    $this->actingAs($stranger, 'supplier')
        ->get(route('supplier.allocations.show', $this->line->public_id))
        ->assertNotFound();
});
