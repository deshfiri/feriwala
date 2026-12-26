<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierGoodsReceipt;
use App\Domain\Supplier\Models\SupplierStockMovement;
use App\Notifications\Supplier\SupplierGoodsChecked;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;

/*
 * Every order line given to a vendor is a purchase request from Banij (D131,
 * release 2): the vendor accepts or rejects it, prepares it, makes it ready
 * and hands it over; Banij collects it, checks it and approves all, part or
 * none of it. Units leave the vendor's stock at the handover, and the order
 * is not dispatched before the goods are approved.
 */

/** A ready-stock line of 4 given by staff to a vendor holding 10 units. */
function vendorOrderFlowCommitment(Supplier $supplier): SupplierFulfilmentCommitment
{
    $offer = supplierTestOffer($supplier);
    supplierTestOfferPriceVersion($offer);

    $order = Order::factory()->create();
    $line = OrderItem::create([
        'order_id' => $order->id,
        'line_number' => 1,
        'product_id' => $offer->product_id,
        'sku' => $offer->product->sku,
        'product_name' => $offer->product->name,
        'quantity' => 4,
        'currency_code' => 'BDT',
        'unit_price' => Money::fromDecimal('1300.00', Currency::BDT),
        'line_subtotal' => Money::fromDecimal('5200.00', Currency::BDT),
        'line_total' => Money::fromDecimal('5200.00', Currency::BDT),
        'created_at' => now(),
    ]);

    app(AllocateOrderLineSource::class)->handle(
        $line, AllocationSourceType::SupplierOffer, $offer->public_id, test()->staff, 'Ready stock from the vendor.',
    );

    return SupplierFulfilmentCommitment::query()->where('order_item_id', $line->id)->sole();
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::Admin);
    $this->staff->givePermissionTo(PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View));
    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    $this->commitment = vendorOrderFlowCommitment($this->supplier);
    $this->order = $this->commitment->orderItem->order;
    $this->line = $this->commitment->orderItem;
});

function vendorOrderFlowAdvance(string $action): void
{
    test()->actingAs(test()->supplier, 'supplier')
        ->post(route('supplier.fulfilment.advance', test()->commitment->public_id), ['action' => $action])
        ->assertSessionHasNoErrors();
}

function vendorOrderFlowStaff(string $route, array $data = []): mixed
{
    return test()->actingAs(test()->staff)->post(route($route, [
        test()->order->public_id, test()->line->public_id, test()->commitment->public_id,
    ]), $data);
}

it('gives a ready-stock line to the vendor to accept, with its rate, total and pickup instructions', function () {
    expect($this->commitment->status)->toBe(FulfilmentCommitmentStatus::AwaitingConfirmation)
        ->and($this->commitment->quantity)->toBe(4);

    vendorOrderFlowStaff('admin.orders.lines.fulfilment-commitments.pickup', ['pickup_instructions' => 'Our van comes at 3 pm.'])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.fulfilment.show', $this->commitment->public_id))
        ->assertInertia(fn ($page) => $page
            ->where('commitment.order_reference', $this->order->reference)
            ->where('commitment.rate.amount', '1000.00')
            ->where('commitment.total.amount', '4000.00')
            ->where('commitment.pickup_instructions', 'Our van comes at 3 pm.')
            ->where('commitment.available_actions', ['confirm', 'decline'])
            ->missing('commitment.platform_rate'));

    expect(app(DispatchGate::class)->awaitsVendorGoods($this->order))->toBeTrue();

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertInertia(fn ($page) => $page->where('snapshot.orders', ['new' => 1, 'in_progress' => 0, 'ready' => 0, 'awaiting_check' => 0]));
});

it('moves from acceptance to Banij\'s approval, the units leaving the vendor at the handover', function () {
    Notification::fake();
    $stock = $this->commitment->offer->stock;

    foreach (['confirm', 'start_preparing', 'mark_ready'] as $action) {
        vendorOrderFlowAdvance($action);
    }

    expect($this->commitment->refresh()->status)->toBe(FulfilmentCommitmentStatus::Ready)
        ->and($stock->refresh()->reserved_quantity)->toBe(4);

    vendorOrderFlowAdvance('confirm_handover');

    expect($this->commitment->refresh()->status)->toBe(FulfilmentCommitmentStatus::HandedOver)
        ->and($stock->refresh()->reserved_quantity + $stock->processing_quantity)->toBe(0)
        ->and($stock->sold_quantity)->toBe(4)
        ->and($stock->quantity)->toBe(6)
        ->and(SupplierStockMovement::query()->where('source', 'handed_over')->count())->toBe(1);

    vendorOrderFlowStaff('admin.orders.lines.fulfilment-commitments.advance', ['action' => 'collect'])->assertSessionHasNoErrors();
    expect($this->commitment->refresh()->status)->toBe(FulfilmentCommitmentStatus::UnderVerification);

    vendorOrderFlowStaff('admin.orders.lines.fulfilment-commitments.check', ['received' => 4, 'approved' => 4, 'condition' => 'good'])
        ->assertSessionHasNoErrors();

    $receipt = SupplierGoodsReceipt::query()->sole();

    // Approved, then paid at once, so Completed (release 3).
    expect($this->commitment->refresh()->status)->toBe(FulfilmentCommitmentStatus::Completed)
        ->and($receipt->approved_quantity)->toBe(4)
        ->and(app(DispatchGate::class)->awaitsVendorGoods($this->order))->toBeFalse();
    Notification::assertSentTo($this->supplier, SupplierGoodsChecked::class);
});

it('approves part of the goods, and keeps the check once written', function () {
    foreach (['confirm', 'mark_ready'] as $action) {
        vendorOrderFlowAdvance($action);
    }
    vendorOrderFlowStaff('admin.orders.lines.fulfilment-commitments.advance', ['action' => 'collect']);

    vendorOrderFlowStaff('admin.orders.lines.fulfilment-commitments.check', ['received' => 4, 'approved' => 5, 'condition' => 'good'])
        ->assertSessionHasErrors('approved');

    vendorOrderFlowStaff('admin.orders.lines.fulfilment-commitments.check', ['received' => 3, 'approved' => 2, 'condition' => 'mixed', 'note' => 'One cracked, one missing.'])
        ->assertSessionHasNoErrors();

    $receipt = SupplierGoodsReceipt::query()->sole();

    expect($this->commitment->refresh()->status)->toBe(FulfilmentCommitmentStatus::Completed)
        ->and([$receipt->received_quantity, $receipt->approved_quantity, $receipt->rejected_quantity])->toBe([3, 2, 1]);
    expect(fn () => $receipt->forceFill(['approved_quantity' => 3])->save())->toThrow(Exception::class);
});

it('rejects goods none of which are fit: no earning, and the line goes back to staff', function () {
    foreach (['confirm', 'mark_ready', 'confirm_handover'] as $action) {
        vendorOrderFlowAdvance($action);
    }
    vendorOrderFlowStaff('admin.orders.lines.fulfilment-commitments.advance', ['action' => 'collect']);
    vendorOrderFlowStaff('admin.orders.lines.fulfilment-commitments.check', ['received' => 4, 'approved' => 0, 'condition' => 'damaged'])
        ->assertSessionHasNoErrors();

    $allocation = $this->commitment->refresh()->allocation;

    expect($this->commitment->status)->toBe(FulfilmentCommitmentStatus::Rejected)
        ->and($allocation->status)->toBe(AllocationStatus::Released)
        ->and($allocation->payable->status)->toBe(PayableStatus::Cancelled);
});

it('lets only staff collect and check, never the vendor', function () {
    foreach (['confirm', 'mark_ready'] as $action) {
        vendorOrderFlowAdvance($action);
    }

    $this->actingAs($this->supplier, 'supplier')
        ->post(route('supplier.fulfilment.advance', $this->commitment->public_id), ['action' => 'collect'])
        ->assertSessionHasErrors('action');

    // A vendor session is not a staff session: the staff route turns it away.
    $status = $this->actingAs($this->supplier, 'supplier')
        ->post(route('admin.orders.lines.fulfilment-commitments.check', [$this->order->public_id, $this->line->public_id, $this->commitment->public_id]), ['received' => 4, 'approved' => 4, 'condition' => 'good'])
        ->status();

    expect($status)->toBeIn([302, 403]);

    expect(SupplierGoodsReceipt::query()->count())->toBe(0);
});
