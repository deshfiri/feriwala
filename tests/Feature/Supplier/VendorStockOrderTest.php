<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierWallet;
use App\Notifications\Supplier\SupplierOrderAllocated;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;

/*
 * Banij orders stock from a vendor for its own warehouse, with no customer
 * order behind it (D131, release 3): the vendor accepts it and hands it over
 * like any vendor order, Banij checks it, the approved units arrive in the
 * warehouse and the vendor is paid for them at once.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::Admin);
    $this->staff->givePermissionTo([
        PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::Edit),
        PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::Approve),
    ]);
    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    $this->offer = supplierTestOffer($this->supplier);
    supplierTestOfferPriceVersion($this->offer);
    $this->warehouse = Warehouse::create(['code' => 'CTG', 'name' => 'Chattogram']);
});

function vendorStockOrderPlace(int $quantity = 4): SupplierFulfilmentCommitment
{
    test()->actingAs(test()->staff)
        ->post(route('admin.supplier-stock-orders.store'), [
            'offer' => test()->offer->public_id,
            'warehouse' => test()->warehouse->public_id,
            'quantity' => $quantity,
            'pickup_instructions' => 'Our van comes on Sunday.',
        ])
        ->assertSessionHasNoErrors();

    return SupplierFulfilmentCommitment::query()->whereNull('order_item_id')->latest('id')->firstOrFail();
}

function vendorStockOrderStaff(SupplierFulfilmentCommitment $order, string $route, array $data = []): mixed
{
    return test()->actingAs(test()->staff)->post(route($route, $order->public_id), $data);
}

it('places a stock order with the vendor, holding its units and owing it the agreed rate', function () {
    Notification::fake();

    $order = vendorStockOrderPlace();
    $payable = SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $order->id)->sole();
    $stock = $this->offer->stock->refresh();

    expect($order->isStockOrder())->toBeTrue()
        ->and($order->warehouse_id)->toBe($this->warehouse->id)
        ->and($order->status)->toBe(FulfilmentCommitmentStatus::AwaitingConfirmation)
        ->and([$stock->quantity, $stock->reserved_quantity])->toBe([6, 4])
        ->and($payable->order_id)->toBeNull()
        ->and($payable->triggering_event)->toBe('stock_order')
        ->and($payable->gross_amount->toDecimal())->toBe('4000.00');

    Notification::assertSentTo($this->supplier, SupplierOrderAllocated::class);

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.fulfilment.show', $order->public_id))
        ->assertInertia(fn ($page) => $page
            ->where('commitment.is_stock_order', true)
            ->where('commitment.order_reference', null)
            ->where('commitment.total.amount', '4000.00')
            ->where('commitment.available_actions', ['confirm', 'decline']));

    $this->actingAs($this->staff)
        ->get(route('admin.supplier-stock-orders.index'))
        ->assertInertia(fn ($page) => $page->where('orders.data.0.reference', $order->reference));
});

it('refuses more units than the vendor holds, and an offer that cannot take orders', function () {
    $this->actingAs($this->staff)
        ->post(route('admin.supplier-stock-orders.store'), ['offer' => $this->offer->public_id, 'warehouse' => $this->warehouse->public_id, 'quantity' => 11])
        ->assertSessionHasErrors('quantity');

    $this->offer->forceFill(['is_available' => false])->save();

    $this->actingAs($this->staff)
        ->post(route('admin.supplier-stock-orders.store'), ['offer' => $this->offer->public_id, 'warehouse' => $this->warehouse->public_id, 'quantity' => 1])
        ->assertSessionHasErrors('quantity');

    expect(SupplierFulfilmentCommitment::query()->count())->toBe(0);
});

it('takes a stock order through handover and Banij\'s check: approved units into the warehouse, the vendor paid', function () {
    $order = vendorStockOrderPlace();

    foreach (['confirm', 'mark_ready', 'confirm_handover'] as $action) {
        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.fulfilment.advance', $order->public_id), ['action' => $action])
            ->assertSessionHasNoErrors();
    }

    $stock = $this->offer->stock->refresh();
    expect([$stock->reserved_quantity, $stock->sold_quantity])->toBe([0, 4]);

    vendorStockOrderStaff($order, 'admin.supplier-stock-orders.advance', ['action' => 'collect'])->assertSessionHasNoErrors();
    vendorStockOrderStaff($order, 'admin.supplier-stock-orders.check', ['received' => 4, 'approved' => 3, 'condition' => 'mixed'])->assertSessionHasNoErrors();

    $payable = SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $order->id)->sole();
    $warehouseStock = StockItem::query()->where('warehouse_id', $this->warehouse->id)->where('product_id', $this->offer->product_id)->sole();

    expect($order->refresh()->status)->toBe(FulfilmentCommitmentStatus::Completed)
        ->and($order->receipt->stock_movement_id)->not->toBeNull()
        ->and($warehouseStock->available)->toBe(3)
        ->and($payable->status)->toBe(PayableStatus::Settled)
        ->and($payable->netAmount()->toDecimal())->toBe('3000.00')
        ->and(SupplierWallet::query()->where('supplier_id', $this->supplier->id)->sole()->total->toDecimal())->toBe('3000.00');

    $this->actingAs($this->staff)
        ->get(route('admin.supplier-payables.show', $payable->public_id))
        ->assertInertia(fn ($page) => $page
            ->where('payable.is_stock_order', true)
            ->where('payable.order_reference', $order->reference));
});

it('gives the held units back when the vendor rejects a stock order', function () {
    $order = vendorStockOrderPlace();

    $this->actingAs($this->supplier, 'supplier')
        ->post(route('supplier.fulfilment.advance', $order->public_id), ['action' => 'decline', 'reason' => 'Out of stock this week.'])
        ->assertSessionHasNoErrors();

    $stock = $this->offer->stock->refresh();

    expect($order->refresh()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
        ->and([$stock->quantity, $stock->reserved_quantity])->toBe([10, 0])
        ->and(SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $order->id)->sole()->status)->toBe(PayableStatus::Cancelled);
});

it('lets staff cancel a payable not yet earned, with the vendor order behind it, never once the goods are with Banij', function () {
    $order = vendorStockOrderPlace();
    $payable = SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $order->id)->sole();
    $cancel = fn () => $this->actingAs($this->staff)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.supplier-payables.cancel', $payable->public_id), ['reason' => 'Ordered by mistake.']);

    $this->actingAs($this->staff)
        ->get(route('admin.supplier-payables.show', $payable->public_id))
        ->assertInertia(fn ($page) => $page->where('can.cancel', true));

    $cancel()->assertSessionHasNoErrors();

    expect($payable->refresh()->status)->toBe(PayableStatus::Cancelled)
        ->and($order->refresh()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
        ->and($this->offer->stock->refresh()->quantity)->toBe(10);

    $second = vendorStockOrderPlace(2);
    $secondPayable = SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $second->id)->sole();

    foreach (['confirm', 'mark_ready', 'confirm_handover'] as $action) {
        $this->actingAs($this->supplier, 'supplier')->post(route('supplier.fulfilment.advance', $second->public_id), ['action' => $action]);
    }

    $this->actingAs($this->staff)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.supplier-payables.cancel', $secondPayable->public_id), ['reason' => 'Changed our mind.'])
        ->assertSessionHasErrors('reason');

    expect($secondPayable->refresh()->status)->toBe(PayableStatus::Pending);
});

it('keeps stock orders from staff without the stock permission', function () {
    $viewer = testPlatformStaff(PlatformRole::Admin);
    $viewer->syncRoles([]);
    $viewer->syncPermissions([PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View)]);

    $this->actingAs($viewer)->get(route('admin.supplier-stock-orders.index'))->assertForbidden();
    $this->actingAs($viewer)
        ->post(route('admin.supplier-stock-orders.store'), ['offer' => $this->offer->public_id, 'warehouse' => $this->warehouse->public_id, 'quantity' => 1])
        ->assertForbidden();

    expect(SupplierOffer::query()->sole()->stock->reserved_quantity)->toBe(0);
});
