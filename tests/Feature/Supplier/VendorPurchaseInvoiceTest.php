<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Supplier\Actions\PlaceSupplierStockOrder;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * A purchase invoice for every payment Banij makes a vendor for goods (D131,
 * release 4): written with the wallet credit, numbered from its own sequence,
 * final once written, and readable, printable and downloadable by the vendor
 * and by staff, never by another vendor.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::Admin);
    $this->staff->givePermissionTo([
        PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::Edit),
        PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::View),
    ]);
    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    $offer = supplierTestOffer($this->supplier);
    supplierTestOfferPriceVersion($offer);

    $order = app(PlaceSupplierStockOrder::class)->handle($offer, Warehouse::create(['code' => 'KHL', 'name' => 'Khulna']), 4, $this->staff);
    $this->order = vendorInvoiceCheck($order, approved: 3);
    $this->payable = SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $this->order->id)->sole();
    $this->invoice = SupplierPurchaseInvoice::query()->sole();
});

/** A stock order taken through handover and Banij's check. */
function vendorInvoiceCheck(SupplierFulfilmentCommitment $order, int $approved): SupplierFulfilmentCommitment
{
    foreach (['confirm', 'mark_ready', 'confirm_handover'] as $action) {
        test()->actingAs(test()->supplier, 'supplier')
            ->post(route('supplier.fulfilment.advance', $order->public_id), ['action' => $action])
            ->assertSessionHasNoErrors();
    }

    test()->actingAs(test()->staff)->post(route('admin.supplier-stock-orders.advance', $order->public_id), ['action' => 'collect'])->assertSessionHasNoErrors();
    test()->actingAs(test()->staff)->post(route('admin.supplier-stock-orders.check', $order->public_id), [
        'received' => $order->quantity, 'approved' => $approved, 'condition' => 'good',
    ])->assertSessionHasNoErrors();

    return $order->refresh();
}

it('writes a numbered invoice for exactly what the wallet credit paid', function () {
    expect($this->invoice->number)->toMatch('/^PINV-\d{4}-\d{6}$/')
        ->and($this->invoice->supplier_payable_id)->toBe($this->payable->id)
        ->and($this->invoice->supplier_fulfilment_commitment_id)->toBe($this->order->id)
        ->and($this->invoice->quantity)->toBe(3)
        ->and($this->invoice->unit_rate->toDecimal())->toBe('1000.00')
        ->and($this->invoice->total->toDecimal())->toBe('3000.00')
        ->and($this->invoice->settlement_reference)->toBe($this->payable->refresh()->settlement_reference);

    expect(fn () => DB::table('supplier_purchase_invoices')->where('id', $this->invoice->id)->update(['total' => '1.00']))
        ->toThrow(Exception::class);
});

it('numbers each invoice after the last', function () {
    $offer = $this->order->offer;
    $second = app(PlaceSupplierStockOrder::class)->handle($offer, Warehouse::query()->firstOrFail(), 2, $this->staff);
    vendorInvoiceCheck($second, approved: 2);

    [$first, $next] = SupplierPurchaseInvoice::query()->orderBy('id')->pluck('number')->all();

    expect((int) substr($next, -6))->toBe((int) substr($first, -6) + 1);
});

it('lets the vendor read, print and download its own invoices, and nobody else\'s', function () {
    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.purchase-invoices.index'))
        ->assertInertia(fn ($page) => $page->where('invoices.data.0.number', $this->invoice->number));

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.purchase-invoices.show', $this->invoice->public_id))
        ->assertInertia(fn ($page) => $page
            ->where('document.kind', 'purchase_invoice')
            ->where('document.number', $this->invoice->number)
            ->where('document.customer.name', $this->supplier->business_name)
            ->where('document.grand_total', '3,000.00'));

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.payables.show', $this->payable->public_id))
        ->assertInertia(fn ($page) => $page->where('payable.purchase_invoice.number', $this->invoice->number));

    $pdf = $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.purchase-invoices.pdf', $this->invoice->public_id))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    expect(substr((string) $pdf->getContent(), 0, 5))->toBe('%PDF-');

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.purchase-invoices.print', $this->invoice->public_id))
        ->assertOk()
        ->assertSee($this->invoice->number);

    $stranger = Supplier::factory()->create(['status' => SupplierStatus::Approved]);

    $this->actingAs($stranger, 'supplier')
        ->get(route('supplier.purchase-invoices.show', $this->invoice->public_id))
        ->assertNotFound();
    $this->actingAs($stranger, 'supplier')
        ->get(route('supplier.purchase-invoices.pdf', $this->invoice->public_id))
        ->assertNotFound();
});

it('shows every vendor\'s invoices to staff who may see vendor payables', function () {
    $this->actingAs($this->staff)
        ->get(route('admin.supplier-purchase-invoices.index'))
        ->assertInertia(fn ($page) => $page->where('invoices.data.0.supplier', $this->supplier->business_name));

    $this->actingAs($this->staff)
        ->get(route('admin.supplier-purchase-invoices.pdf', $this->invoice->public_id))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $viewer = testPlatformStaff(PlatformRole::Admin);
    $viewer->syncRoles([]);
    $viewer->syncPermissions([]);

    $this->actingAs($viewer)->get(route('admin.supplier-purchase-invoices.index'))->assertForbidden();
});

it('gives the app the vendor\'s own invoices and their PDF', function () {
    Sanctum::actingAs($this->supplier);

    $this->getJson(route('mobile.v1.supplier.purchase-invoices.index'))
        ->assertOk()
        ->assertJsonPath('data.0.number', $this->invoice->number)
        ->assertJsonPath('data.0.total.amount', '3000.00');

    $this->get(route('mobile.v1.supplier.purchase-invoices.pdf', $this->invoice->public_id))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    Sanctum::actingAs(Supplier::factory()->create(['status' => SupplierStatus::Approved]));

    $this->getJson(route('mobile.v1.supplier.purchase-invoices.show', $this->invoice->public_id))->assertNotFound();
});

it('writes the missing invoice for a payable Banij paid before this release, once', function () {
    DB::statement('ALTER TABLE supplier_purchase_invoices DISABLE TRIGGER supplier_purchase_invoices_no_delete');
    DB::table('supplier_purchase_invoices')->delete();
    DB::statement('ALTER TABLE supplier_purchase_invoices ENABLE TRIGGER supplier_purchase_invoices_no_delete');

    $migration = require database_path('migrations/2027_03_19_100000_add_vendor_purchase_invoices.php');
    $migration->backfill();
    $migration->backfill();

    $invoice = SupplierPurchaseInvoice::query()->sole();

    expect($invoice->supplier_payable_id)->toBe($this->payable->id)
        ->and($invoice->number)->toMatch('/^PINV-\d{4}-\d{6}$/')
        ->and($invoice->quantity)->toBe(3)
        ->and($invoice->total->toDecimal())->toBe('3000.00')
        ->and($invoice->settlement_reference)->toBe($this->payable->refresh()->settlement_reference)
        ->and(strlen($invoice->public_id))->toBe(26);
});
