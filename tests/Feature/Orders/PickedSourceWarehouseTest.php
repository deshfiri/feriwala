<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Courier\Actions\RecordManualCourierStatusUpdate;
use App\Domain\Courier\Queries\ResolveShipmentWarehouse;
use App\Domain\Inventory\Actions\ReleaseExpiredReservations;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockAllocations;
use App\Domain\Inventory\StockEnforcement;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\GiveBackOrderStock;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Actions\ResendUndeliveredOrder;
use App\Domain\Order\Actions\StoreWholesalePurchase;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Exceptions\AllocationRefused;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Order\Queries\AllocationSourceCandidates;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Order\Queries\WholesaleOrderTracking;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Risk\OrderHolds;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Staff pick the Banij warehouse a wholesale line comes from (found 2026-12-17).
 * The line's stock was set aside where checkout found it first; the pick took a
 * second hold beside it, in any warehouse, and payment sold the units of the
 * first. Now the line's one hold moves to the warehouse picked, and everything
 * after it counts there.
 */

require_once __DIR__.'/WholesaleOpsFixtures.php';
require_once __DIR__.'/../Courier/ShipmentLabelFixtures.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::preventStrayRequests();
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ProductPublishLimit->value => null]);
    websiteTestWallet($this->account, '0.00');

    // Checkout looks in Tejgaon first; Mirpur has ten of the same product.
    $this->tejgaon = wholesaleOpsStock();
    $this->tejgaon->warehouse->forceFill(['is_default' => true])->save();
    $this->mirpur = pickedSourceStock(10);
});

/** The same product's stock in another warehouse. */
function pickedSourceStock(int $units): StockItem
{
    return StockItem::create(['warehouse_id' => wholesaleOpsWarehouse()->id, 'product_id' => test()->tejgaon->product_id, 'available' => $units])->refresh();
}

function pickedSource(Order $order, Warehouse $warehouse, ?int $quantity = null, ?OrderItemAllocation $replacing = null): OrderItemAllocation
{
    return app(AllocateOrderLineSource::class)->handle(
        $order->items()->sole(), AllocationSourceType::Warehouse, $warehouse->public_id, test()->staff, 'It is nearer to the business.',
        quantity: $quantity, replacingAllocationId: $replacing?->public_id,
    );
}

/** @return array<string, int> the figures that are not zero */
function pickedSourceShelf(StockItem $stock): array
{
    return array_filter($stock->refresh()->buckets());
}

/** Units of the product held or committed for orders, anywhere, with how many holds do it. */
function pickedSourceHolds(): array
{
    $holds = StockReservation::query()->where('status', StockReservationStatus::Active)->get();

    return [$holds->count(), (int) $holds->sum('quantity')];
}

/** An order whose one line was placed while stock did not block orders, with nothing held for it. */
function pickedSourceUnheld(int $quantity = 2, array $overrides = []): Order
{
    app(StockEnforcement::class)->switchTo(false, test()->staff, 'Partners must always be able to order.');
    $order = wholesaleOpsOrder(test()->account, test()->tejgaon, $quantity, $overrides);
    $placed = $order->items()->sole();
    app(StockReservations::class)->release($placed->stockReservation, 'Given back by hand.');
    $pdo = DB::connection()->getPdo();
    $pdo->exec('ALTER TABLE order_items DISABLE TRIGGER USER');
    DB::table('order_items')->where('id', $placed->id)->update(['stock_reservation_id' => null]);
    $pdo->exec('ALTER TABLE order_items ENABLE TRIGGER USER');

    return $order->refresh();
}

function pickedSourceVendor(Order $order, ?OrderItemAllocation $replacing = null, ?int $quantity = null, bool $override = false): OrderItemAllocation
{
    $offer = supplierTestOffer(Supplier::factory()->create(['status' => SupplierStatus::Approved]), test()->tejgaon->product, supplierRate: '300.00');
    $offer->stock()->update(['quantity' => 10]);
    supplierTestOfferPriceVersion($offer);

    return app(AllocateOrderLineSource::class)->handle(
        $order->items()->sole(), AllocationSourceType::SupplierOffer, $offer->public_id, test()->staff, 'The Vendor has it ready.',
        override: $override, quantity: $quantity, replacingAllocationId: $replacing?->public_id,
    );
}

/** The order is packed and handed over, and its courier found nobody to take it: the parcel is on its way back. */
function pickedSourceComingBack(Order $order): void
{
    $shipment = shipmentLabelManual($order, cod: null);

    foreach (['start_processing', 'mark_packed', 'dispatch'] as $step) {
        test()->actingAs(test()->staff)->post(route('admin.orders.steps.advance', [$order->public_id, $step]))->assertSessionHasNoErrors();
    }

    foreach ([OrderCourierStatus::PickupRequested, OrderCourierStatus::PickedUp, OrderCourierStatus::InTransit, OrderCourierStatus::FailedDelivery] as $status) {
        if ($shipment->refresh()->canTransitionTo($status)) {
            app(RecordManualCourierStatusUpdate::class)->handle($shipment, $status, test()->staff, 'Nobody was there to take it.');
        }
    }
}

describe('before the order is paid', function () {
    it('moves the line\'s one hold to the warehouse picked, where payment then sells it', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2);
        $until = $order->items()->sole()->stockReservation->expires_at;
        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 48, 'reserved' => 2]);

        $allocation = pickedSource($order, $this->mirpur->warehouse);
        $hold = OrderLineReservation::current($order->items()->sole());

        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'reserved' => 2])
            ->and(pickedSourceHolds())->toBe([1, 2])
            ->and($hold->stock_item_id)->toBe($this->mirpur->id)
            ->and($allocation->stock_reservation_id)->toBe($hold->id)
            // The business still has as long to pay, and sees its stock held.
            ->and($hold->expires_at->greaterThanOrEqualTo($until))->toBeTrue()
            ->and(app(WholesaleOrderTracking::class)->detail($order->refresh())['stock']['state'])->toBe('held');

        $order = wholesaleOpsPayOnline($order->refresh());

        expect($order->status)->toBe(OrderStatus::Paid)
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'processing' => 2])
            ->and(app(WholesaleOrderTracking::class)->detail($order)['stock']['state'])->toBe('committed')
            ->and(app(ResolveShipmentWarehouse::class)->handle($order)->quantities)->toBe([$this->mirpur->warehouse_id => 2]);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.lines.0.reservation.status', 'committed'));

        $this->actingAs($this->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'The business changed its mind.'])->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);
    });

    it('can be picked again, and again where the units are, without a second hold', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2);
        $third = pickedSourceStock(2);

        $first = pickedSource($order, $this->mirpur->warehouse);
        $second = pickedSource($order, $third->warehouse, replacing: $first);

        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10])
            ->and(pickedSourceShelf($third))->toBe(['reserved' => 2])
            ->and($first->refresh()->status)->toBe(AllocationStatus::Superseded);

        // Nothing is left there but the line's own units, and they count for it.
        $there = collect(app(AllocationSourceCandidates::class)->forLine($order->items()->sole(), $second))->firstWhere('sourceId', $third->warehouse->public_id);
        expect($there->isEligible)->toBeTrue()->and($there->availableToPromise)->toBe(2);

        pickedSource($order, $third->warehouse, replacing: $second);

        expect(pickedSourceShelf($third))->toBe(['reserved' => 2])
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceHolds())->toBe([1, 2])
            ->and(wholesaleOpsPayOnline($order->refresh())->status)->toBe(OrderStatus::Paid)
            ->and(pickedSourceShelf($third))->toBe(['processing' => 2]);
    });

    it('draws on what is set aside for the business there, and gives back what was set aside first', function () {
        app(StockAllocations::class)->allocate($this->tejgaon, $this->account, 5);
        app(StockAllocations::class)->allocate($this->mirpur, $this->account, 3);
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2);
        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 45, 'reserved' => 2, 'allocated' => 3]);

        pickedSource($order, $this->mirpur->warehouse);

        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 45, 'allocated' => 5])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'reserved' => 2, 'allocated' => 1]);
    });

    it('is refused where there are too few, and the hold stays where it was', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 12);

        expect(fn () => pickedSource($order, $this->mirpur->warehouse))->toThrow(AllocationRefused::class)
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 38, 'reserved' => 12])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10])
            ->and(OrderItemAllocation::query()->count())->toBe(0);
    });

    it('keeps the line\'s hold when a Vendor is picked instead, so it can still be paid', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2);
        $first = pickedSource($order, $this->mirpur->warehouse);
        $offer = supplierTestOffer(Supplier::factory()->create(['status' => SupplierStatus::Approved]), $this->tejgaon->product, supplierRate: '300.00');
        $offer->stock()->update(['quantity' => 10]);
        supplierTestOfferPriceVersion($offer);

        app(AllocateOrderLineSource::class)->handle($order->items()->sole(), AllocationSourceType::SupplierOffer, $offer->public_id, $this->staff, 'The Vendor has it ready.', replacingAllocationId: $first->public_id);

        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'reserved' => 2])
            ->and(wholesaleOpsPayOnline($order->refresh())->status)->toBe(OrderStatus::Paid);
    });

    it('takes a part of a line from the warehouse picked, and leaves the line\'s own hold alone', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 4);
        pickedSource($order, $this->mirpur->warehouse, quantity: 1);

        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 46, 'reserved' => 4])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 9, 'reserved' => 1])
            ->and(wholesaleOpsPayOnline($order->refresh())->status)->toBe(OrderStatus::Paid)
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 46, 'processing' => 4]);
    });

    it('keeps its stock while the order is held for a look', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2);
        pickedSource($order, $this->mirpur->warehouse);
        app(OrderHolds::class)->hold($order->refresh(), OrderStatus::PaymentPending, $this->staff, 'Looks unusual.');

        expect(OrderLineReservation::current($order->items()->sole())->expires_at->greaterThan(now()->addMonths(6)))->toBeTrue();
    });
});

describe('after the order is paid', function () {
    it('moves the units being worked on to the warehouse picked', function () {
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->tejgaon, 2));
        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 48, 'processing' => 2]);

        $first = pickedSource($order, $this->mirpur->warehouse);

        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'processing' => 2]);

        // And back again.
        pickedSource($order, $this->tejgaon->warehouse, replacing: $first);

        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 48, 'processing' => 2])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);

        $this->actingAs($this->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'The business changed its mind.'])->assertSessionHasNoErrors();
        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);
    });

    it('counts a parcel the courier brings back where its units left from', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2);
        pickedSource($order, $this->mirpur->warehouse);
        $order = wholesaleOpsPayOnline($order->refresh());
        $shipment = shipmentLabelManual($order, cod: null);

        foreach (['start_processing', 'mark_packed', 'dispatch'] as $step) {
            $this->actingAs($this->staff)->post(route('admin.orders.steps.advance', [$order->public_id, $step]))->assertSessionHasNoErrors();
        }

        foreach ([OrderCourierStatus::PickupRequested, OrderCourierStatus::PickedUp, OrderCourierStatus::InTransit, OrderCourierStatus::FailedDelivery, OrderCourierStatus::ReturnedToOrigin] as $status) {
            if ($shipment->refresh()->canTransitionTo($status)) {
                app(RecordManualCourierStatusUpdate::class)->handle($shipment, $status, $this->staff, 'Nobody was there to take it.');
            }
        }

        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]]);

        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);

        // Back already: not given back a second time, whoever asks.
        expect(fn () => app(AllocateOrderLineSource::class)->handle(
            $order->items()->sole(), AllocationSourceType::Warehouse, $this->tejgaon->warehouse->public_id, $this->staff, 'Sent from Tejgaon after all.',
            override: true, replacingAllocationId: OrderItemAllocation::query()->sole()->public_id,
        ))->toThrow(AllocationRefused::class, 'came back')
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);
    });
});

describe('a purchase kept at Banij Warehouse', function () {
    it('is the Partner\'s where Banij\'s stock left, and can no longer be picked from elsewhere', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2, ['wholesale_destination' => WholesaleDestination::Warehouse]);
        pickedSource($order, $this->mirpur->warehouse);
        $order = wholesaleOpsPayOnline($order->refresh());

        expect($order->status)->toBe(OrderStatus::Stored)
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'sold' => 2])
            ->and(PartnerStockCostLot::query()->sole()->warehouse_id)->toBe($this->mirpur->warehouse_id)
            ->and(fn () => pickedSource($order, $this->tejgaon->warehouse, replacing: OrderItemAllocation::query()->sole()))
            ->toThrow(AllocationRefused::class, 'use Partner stock');

        $this->actingAs($this->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'The business changed its mind.'])->assertSessionHasNoErrors();
        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);
    });

    it('names the warehouse Banij\'s stock left, not a part picked elsewhere', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 4, ['wholesale_destination' => WholesaleDestination::Warehouse]);
        pickedSource($order, $this->mirpur->warehouse, quantity: 1);
        wholesaleOpsPayOnline($order->refresh());

        expect(PartnerStockCostLot::query()->sole()->warehouse_id)->toBe($this->tejgaon->warehouse_id)
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 46, 'sold' => 4]);
    });
});

describe('once a courier is booked', function () {
    it('names where its units are, and moves them only by the override, with one hold', function () {
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->tejgaon, 2));
        shipmentLabelManual($order, cod: null);
        expect(fn () => pickedSource($order->refresh(), $this->mirpur->warehouse))->toThrow(AllocationRefused::class, 'can no longer be reallocated')
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);

        // Picked where they are already: recorded, and nothing is held again.
        $there = pickedSource($order, $this->tejgaon->warehouse);
        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 48, 'processing' => 2])
            ->and(pickedSourceHolds())->toBe([0, 0]);

        $moved = app(AllocateOrderLineSource::class)->handle(
            $order->items()->sole(), AllocationSourceType::Warehouse, $this->mirpur->warehouse->public_id, $this->staff, 'It was packed in Mirpur after all.',
            override: true, replacingAllocationId: $there->public_id,
        );

        expect($moved->override_by)->toBe($this->staff->id)
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'processing' => 2]);
    });
});

describe('a line nothing is held for', function () {
    it('is held by the pick for as long as its paid order needs it', function () {
        // Placed and paid while stock did not block orders.
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2);
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Given back by hand.');
        app(StockEnforcement::class)->switchTo(false, $this->staff, 'Partners must always be able to order.');
        $order = wholesaleOpsPayOnline($order->refresh());
        expect($order->status)->toBe(OrderStatus::Paid);

        pickedSource($order, $this->mirpur->warehouse);

        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'processing' => 2])
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50]);

        $this->actingAs($this->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'The business changed its mind.'])->assertSessionHasNoErrors();
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);
    });

    it('lets a paid order held for its stock go on with what was picked', function () {
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2);
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Given back by hand.');
        $order = wholesaleOpsPayOnline($order->refresh());
        expect($order->status)->toBe(OrderStatus::OnHold);

        // All that Mirpur has, so a second hold for the same line would find nothing.
        app(StockLedger::class)->move($this->mirpur, StockBucket::Available, null, 8, StockMovementType::Adjustment);
        pickedSource($order, $this->mirpur->warehouse);
        expect(OrderLineReservation::current($order->items()->sole())->expires_at->greaterThan(now()->addMonths(6)))->toBeTrue();

        $this->actingAs($this->staff)->post(route('admin.orders.hold.release', $order->public_id))->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(pickedSourceShelf($this->mirpur))->toBe(['processing' => 2])
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50]);
    });

    it('gives a pick\'s units back when a Vendor takes the whole line, and no longer reads as held', function () {
        $order = wholesaleOpsPayOnline(pickedSourceUnheld());
        $first = pickedSource($order, $this->mirpur->warehouse);
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'processing' => 2]);

        pickedSourceVendor($order, $first);

        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10])
            ->and(OrderLineReservation::current($order->items()->sole()))->toBeNull();
    });

    it('keeps holding the whole line when only a part is picked elsewhere', function () {
        $order = wholesaleOpsPayOnline(pickedSourceUnheld(4));
        $first = pickedSource($order, $this->mirpur->warehouse);

        $part = pickedSource($order, $this->mirpur->warehouse, quantity: 3, replacing: $first);
        expect(pickedSourceShelf($this->mirpur))->toMatchArray(['processing' => 4]);

        pickedSourceVendor($order, $part, quantity: 2);
        expect(pickedSourceShelf($this->mirpur))->toMatchArray(['processing' => 4]);
    });

    it('gives the units back once Vendors take the whole line, after only a part was picked elsewhere', function (bool $inParts) {
        $order = wholesaleOpsPayOnline(pickedSourceUnheld(4));
        $first = pickedSource($order, $this->mirpur->warehouse);
        $part = pickedSource($order, $this->tejgaon->warehouse, quantity: 3, replacing: $first);
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 6, 'processing' => 4]);

        if ($inParts) {
            pickedSourceVendor($order, $part, quantity: 3);
            // One unit is still Banij's to send.
            expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 6, 'processing' => 4]);
            pickedSourceVendor($order);
        } else {
            pickedSourceVendor($order, $part);
        }

        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10])
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(OrderLineReservation::current($order->items()->sole()))->toBeNull();
    })->with(['one Vendor' => false, 'two Vendors, a part each' => true]);

    it('leaves units that may have left where they are, unless staff say otherwise by the override', function (bool $override) {
        $order = wholesaleOpsPayOnline(pickedSourceUnheld(4));
        $first = pickedSource($order, $this->mirpur->warehouse);
        pickedSourceVendor($order, $first, quantity: 3);
        $pdo = DB::connection()->getPdo();
        $pdo->exec('ALTER TABLE orders DISABLE TRIGGER USER');
        DB::table('orders')->where('id', $order->id)->update(['delivery_status' => OrderDeliveryStatus::Shipped->value]);
        $pdo->exec('ALTER TABLE orders ENABLE TRIGGER USER');

        // The last unit is put down to a Vendor only after the order went out.
        $last = pickedSourceVendor($order->refresh(), override: $override);

        expect(pickedSourceShelf($this->mirpur))->toBe($override ? ['available' => 10] : ['available' => 6, 'processing' => 4])
            ->and($last->override_by)->toBe($override ? $this->staff->id : null);
    })->with(['without it' => false, 'with it' => true]);

    it('adds nothing for a line a Vendor took over while its parcel was on the way back', function () {
        $order = wholesaleOpsPayOnline(pickedSourceUnheld());
        $first = pickedSource($order, $this->mirpur->warehouse);
        pickedSourceComingBack($order);
        $return = CourierReturn::query()->sole();
        pickedSourceVendor($order->refresh(), $first, override: true);
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);

        $received = $this->actingAs($this->staff)
            ->post(route('admin.cases.courier-returns.receipt', $return->public_id), ['lines' => [['id' => $return->items()->sole()->public_id, 'restock' => 1, 'damaged' => 1]]])
            ->assertSessionHasNoErrors();

        // The order can be sent again, so its parcel is received and not closed as cancelled.
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10])
            ->and($return->refresh()->status)->toBe(CourierReturnStatus::Received)
            ->and($return->items()->sole()->only(['restocked_quantity', 'damaged_quantity']))->toBe(['restocked_quantity' => 0, 'damaged_quantity' => 0]);
        $received->assertInertiaFlash('toast.message', __('cases.flash.courier_return_received_rest'));
    });

    it('holds a part picked for a paid order as long as it needs it, and gives it back when cancelled', function () {
        $order = wholesaleOpsPayOnline(pickedSourceUnheld(4));
        pickedSource($order, $this->mirpur->warehouse, quantity: 3);
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'processing' => 3]);

        // Long past any payment window: nothing lapses.
        $this->travel(3)->days();
        app(ReleaseExpiredReservations::class)->handle();
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'processing' => 3]);

        $this->actingAs($this->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'The business changed its mind.'])->assertSessionHasNoErrors();
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);
    });

    it('counts a part held for a paid line back in when its parcel returns, and out again when it is sent again', function () {
        $order = wholesaleOpsPayOnline(pickedSourceUnheld(4));
        pickedSource($order, $this->mirpur->warehouse, quantity: 3);
        pickedSourceComingBack($order);

        // Only the part held for it is expected back: the rest was never counted out.
        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        expect($return->items()->sole()->quantity_sent)->toBe(3);

        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 3, 'damaged' => 0]]);
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);

        // Counted back in already: no part of the line is picked or moved again.
        expect(fn () => pickedSource($order->refresh(), $this->tejgaon->warehouse, quantity: 1))->toThrow(AllocationRefused::class, 'came back')
            ->and(fn () => app(AllocateOrderLineSource::class)->handle(
                $order->items()->sole(), AllocationSourceType::Warehouse, $this->tejgaon->warehouse->public_id, $this->staff, 'From Tejgaon after all.',
                override: true, replacingAllocationId: OrderItemAllocation::query()->sole()->public_id,
            ))->toThrow(AllocationRefused::class, 'came back');

        $this->travel(1)->hours();
        app(ResendUndeliveredOrder::class)->handle($this->staff, $order->refresh(), Money::zero(Currency::BDT), null, [], 'The business asked for it again.');

        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'processing' => 3]);
    });

    it('holds a part picked before payment while the customer may pay, and commits it when they do', function () {
        $order = pickedSourceUnheld(4);
        $payBy = $order->payment->expires_at;
        $part = pickedSource($order, $this->mirpur->warehouse, quantity: 3);

        // As long as the payment may come, and never a year.
        expect($part->reservation->expires_at->equalTo($payBy))->toBeTrue();
        $this->travel(16)->minutes();
        app(ReleaseExpiredReservations::class)->handle();
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'reserved' => 3]);

        wholesaleOpsPayOnline($order->refresh());

        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'processing' => 3]);
        $this->travel(3)->days();
        app(ReleaseExpiredReservations::class)->handle();
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'processing' => 3]);
    });

    // Found 2026-12-27: an unpaid order on hold kept its own stock, not what staff picked for it.
    it('holds what was picked for as long as the unpaid order is on hold, then while its buyer may pay', function (bool $before, ?int $quantity) {
        $order = pickedSourceUnheld(4);
        $pick = fn () => pickedSource($order->refresh(), $this->mirpur->warehouse, quantity: $quantity);

        if ($before) {
            $pick();
        }

        app(HoldOrder::class)->handle($order, $this->staff, 'The business asked us to wait.');
        $this->travel(1)->hour();

        if (! $before) {
            $pick();
        }

        $this->travel(3)->days();
        app(ReleaseExpiredReservations::class)->handle();
        $picked = $quantity ?? 4;
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10 - $picked, 'reserved' => $picked]);

        app(ReleaseOrderHold::class)->handle($order, $this->staff);
        $payBy = $order->refresh()->payment->expires_at;

        expect($payBy->isFuture())->toBeTrue()
            ->and(OrderItemAllocation::query()->sole()->reservation->expires_at->equalTo($payBy->addMinute()))->toBeTrue();

        wholesaleOpsPayOnline($order);

        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 10 - $picked, 'processing' => $picked]);
    })->with([
        'a part, picked before the hold' => [true, 3],
        'a part, picked while on hold' => [false, 3],
        'the whole line, picked while on hold' => [false, null],
    ]);

    it('lets a part picked before payment go when the whole line is set aside again on letting the order go on', function () {
        // Stock blocks orders here: the line's own hold ran out before payment, so payment holds the order.
        $order = wholesaleOpsOrder($this->account, $this->tejgaon, 4);
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Ran out.');
        pickedSource($order->refresh(), $this->mirpur->warehouse, quantity: 3);
        expect(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'reserved' => 3]);

        $order = wholesaleOpsPayOnline($order->refresh());
        expect($order->status)->toBe(OrderStatus::OnHold);

        $this->actingAs($this->staff)->post(route('admin.orders.hold.release', $order->public_id))->assertSessionHasNoErrors();

        // Set aside once, for the whole line: the part's units are on sale again, and
        // the parcel leaves from where the line is held, not from the part's warehouse.
        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 46, 'processing' => 4])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10])
            ->and(OrderItemAllocation::query()->sole()->status)->toBe(AllocationStatus::Released)
            ->and(app(ResolveShipmentWarehouse::class)->handle($order)->quantities)->toBe([$this->tejgaon->warehouse_id => 4]);
    });

    it('keeps the part of an order that is not wholesale to its own window: only a wholesale payment commits it', function () {
        $order = pickedSourceUnheld(4);
        $pdo = DB::connection()->getPdo();
        $pdo->exec('ALTER TABLE orders DISABLE TRIGGER USER');
        DB::table('orders')->where('id', $order->id)->update(['source' => OrderSource::ManualEntry->value]);
        $pdo->exec('ALTER TABLE orders ENABLE TRIGGER USER');

        $part = pickedSource($order->refresh(), $this->mirpur->warehouse, quantity: 3);

        expect($part->reservation->expires_at->lessThan($order->payment->expires_at))->toBeTrue();
    });

    it('sells a part picked before payment to the Partner when the purchase is kept at Banij Warehouse', function () {
        $order = pickedSourceUnheld(4, ['wholesale_destination' => WholesaleDestination::Warehouse]);
        pickedSource($order, $this->mirpur->warehouse, quantity: 3);

        $order = wholesaleOpsPayOnline($order->refresh());

        // The Partner's now: sold, never on sale again, and no part of the line moves.
        expect($order->status)->toBe(OrderStatus::Stored)
            ->and(app(WholesaleOrderTracking::class)->detail($order)['stock']['state'])->toBe('committed')
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'sold' => 3])
            ->and(fn () => pickedSource($order->refresh(), $this->tejgaon->warehouse, quantity: 1))->toThrow(AllocationRefused::class, 'use Partner stock')
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'sold' => 3]);
    });

    it('sells only what still stands when a purchase is kept at Banij Warehouse, not a hold whose units went back', function () {
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->tejgaon, 4));
        // The line's own units went back on sale (Vendors took it, and later staff picked a part here).
        app(GiveBackOrderStock::class)->giveBack($order->items()->sole()->stockReservation, $order, 'Given back by the test.');
        pickedSource($order->refresh(), $this->mirpur->warehouse, quantity: 3);
        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'processing' => 3]);

        app(StoreWholesalePurchase::class)->markStored($order->refresh(), StatusChange::bySystem('Kept by the test.'), OrderStatusChangeSource::Staff);

        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 50])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'sold' => 3]);
    });

    it('lets a paid order held for its stock go on with parts that hold the whole line', function () {
        $order = pickedSourceUnheld(4);
        app(StockEnforcement::class)->switchTo(true, $this->staff, 'Stock blocks orders again.');
        pickedSource($order, $this->mirpur->warehouse, quantity: 3);
        pickedSource($order->refresh(), $this->tejgaon->warehouse, quantity: 1);
        $order = wholesaleOpsPayOnline($order->refresh());
        expect($order->status)->toBe(OrderStatus::OnHold);

        $this->actingAs($this->staff)->post(route('admin.orders.hold.release', $order->public_id))->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 7, 'processing' => 3])
            ->and(pickedSourceShelf($this->tejgaon))->toBe(['available' => 49, 'processing' => 1]);
    });

    it('takes no second hold for a part of a line its own hold still covers', function () {
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->tejgaon, 4));
        pickedSource($order, $this->mirpur->warehouse, quantity: 3);
        $this->travel(1)->hours();
        app(ReleaseExpiredReservations::class)->handle();

        expect(pickedSourceShelf($this->tejgaon))->toBe(['available' => 46, 'processing' => 4])
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10]);
    });

    it('never puts units the Partner owns back on sale', function () {
        $order = pickedSourceUnheld(2, ['wholesale_destination' => WholesaleDestination::Warehouse]);
        $first = pickedSource($order, $this->mirpur->warehouse);
        $order = wholesaleOpsPayOnline($order->refresh());
        expect($order->status)->toBe(OrderStatus::Stored)
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'sold' => 2])
            ->and(fn () => pickedSourceVendor($order, $first))->toThrow(AllocationRefused::class, 'use Partner stock')
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 8, 'sold' => 2])
            ->and((int) PartnerStockCostLot::query()->sum('remaining_quantity'))->toBe(2);
    });

    it('is not held for an undelivered order that was refunded', function () {
        $order = wholesaleOpsPayOnline(pickedSourceUnheld());
        $pdo = DB::connection()->getPdo();
        $pdo->exec('ALTER TABLE orders DISABLE TRIGGER USER');
        DB::table('orders')->where('id', $order->id)->update(['delivery_status' => OrderDeliveryStatus::Refunded->value]);
        $pdo->exec('ALTER TABLE orders ENABLE TRIGGER USER');

        pickedSource($order->refresh(), $this->mirpur->warehouse);

        expect(pickedSourceShelf($this->mirpur))->not->toHaveKey('processing');
    });

    // A parcel the courier cancelled can never be booked again, so its order cannot go on either.
    it('is not held again for an order that has ended, and no source is taken for it', function (bool $byCourier) {
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->tejgaon, 2));

        if ($byCourier) {
            app(RecordManualCourierStatusUpdate::class)->handle(shipmentLabelManual($order, cod: null), OrderCourierStatus::Cancelled, $this->staff, 'The courier lost the booking.');
        } else {
            $this->actingAs($this->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'The business changed its mind.'])->assertSessionHasNoErrors();
        }

        expect(fn () => pickedSource($order->refresh(), $this->mirpur->warehouse))->toThrow(AllocationRefused::class, 'This order has ended')
            ->and(fn () => pickedSourceVendor($order->refresh(), override: true))->toThrow(AllocationRefused::class, 'This order has ended')
            ->and(pickedSourceShelf($this->mirpur))->toBe(['available' => 10])
            ->and(OrderHoldReservation::query()->count())->toBe(0);
    })->with(['staff cancelled it' => false, 'the courier cancelled its parcel' => true]);
});

it('sends a parcel from where the line is held, when its picked source fell through', function () {
    $order = wholesaleOpsOrder($this->account, $this->tejgaon, 2);
    $allocation = pickedSource($order, $this->mirpur->warehouse);
    $order = wholesaleOpsPayOnline($order->refresh());
    $allocation->forceFill(['status' => AllocationStatus::Released, 'released_at' => now(), 'release_reason' => 'The source fell through.'])->save();

    expect(app(ResolveShipmentWarehouse::class)->handle($order->refresh())->quantities)->toBe([$this->mirpur->warehouse_id => 2]);
});
