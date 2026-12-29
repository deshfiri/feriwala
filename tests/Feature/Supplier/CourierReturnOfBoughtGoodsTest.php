<?php

use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\StockEnforcement;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\GiveBackOrderStock;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\ResendUndeliveredOrder;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A courier brings back a parcel with goods Banij bought from a vendor (D131): Banij's
 * check approved them, so the vendor is paid for them. They are Banij's, and go into its
 * own warehouse. The vendor keeps its pay, and gets nothing back into its stock.
 *
 * The order is ten panjabis from Banij's own stock and four scarves checkout gave a vendor
 * at ৳200, so ৳800 to the vendor.
 */
beforeEach(fn () => heldVendorWorld());

/** The order's parcel leaves with a courier. */
function boughtGoodsSent(Order $order, bool $collected = true): Order
{
    Shipment::create([
        'order_id' => $order->id,
        'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->firstOrFail()->id,
        'warehouse_id' => test()->warehouse->id,
        'status' => OrderCourierStatus::Assigned,
        'tracking_number' => 'RTO-BOUGHT',
        'currency_code' => 'BDT',
        'delivery_charge' => Money::fromDecimal('80.00', Currency::BDT),
        'cod_amount' => Money::zero(Currency::BDT),
    ]);

    foreach ($collected ? [OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped] : [OrderDeliveryStatus::CourierAssigned] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
    }

    return $order->refresh();
}

/** Nobody took it, so its parcel is expected back. */
function boughtGoodsFailed(Order $order): CourierReturn
{
    app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::FailedDelivery, test()->staff, 'Customer was not at home.');

    return CourierReturn::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
}

/**
 * Staff count the parcel in: every unit as good, unless said otherwise for a product.
 *
 * @param  array<int, array{restock: int, damaged: int}>  $counts  by product id
 */
function boughtGoodsReceived(CourierReturn $return, array $counts = [], ?ChargeParty $damagedBy = null, ?string $note = null): CourierReturn
{
    return app(ReceiveCourierReturn::class)->handle(test()->staff, $return, $return->items()->with('orderItem')->get()
        ->mapWithKeys(fn (CourierReturnItem $line): array => [$line->public_id => $counts[$line->orderItem->product_id] ?? ['restock' => $line->quantity_sent, 'damaged' => 0]])
        ->all(), $note, $damagedBy);
}

/** Nobody took it, the courier brings it back, and staff count every unit in as good. */
function boughtGoodsComeBack(Order $order): CourierReturn
{
    return boughtGoodsReceived(boughtGoodsFailed($order));
}

function boughtGoodsSentAgain(Order $order): void
{
    test()->travel(1)->hours();
    app(ResendUndeliveredOrder::class)->handle(test()->staff, $order->refresh(), Money::zero(Currency::BDT), null, [], 'The customer asked for it again.');
    test()->travel(1)->hours();
    $order->refresh()->moveDeliveryTo(OrderDeliveryStatus::Shipped, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
}

/** The customer kept this many of each product, and the rest is expected back. */
function boughtGoodsPartlyKept(Order $order, int $panjabis, int $scarves): CourierReturn
{
    app(RecordDeliveryOutcome::class)->handle(test()->staff, $order->refresh(), new DeliveryOutcomeSubmission(
        outcome: DeliveryOutcome::PartiallyDelivered,
        returnStatus: ReturnProgress::Pending,
        responsibility: ChargeResponsibility::Banij,
        keptQuantities: [heldVendorLine(test()->panjabi)->public_id => $panjabis, heldVendorLine(test()->scarf)->public_id => $scarves],
    ));

    return CourierReturn::query()->where('order_id', $order->id)->sole();
}

/** What the order still holds goes back, as when it ends. */
function boughtGoodsGivenBack(Order $order): void
{
    app(GiveBackOrderStock::class)->handle($order->refresh(), test()->staff, 'The business asked us to cancel it.');
}

/** Staff cancel the order from its page, and say the courier still has the goods. */
function boughtGoodsCancel(Order $order): TestResponse
{
    return test()->actingAs(test()->staff)->post(route('admin.orders.cancellation.store', $order->public_id), [
        'reason' => 'The business asked us to cancel it.', 'parcel_cancelled' => true, 'goods_with_courier' => true,
    ]);
}

/** Paid while nothing of Banij's is held for the panjabis, and stock does not block orders. */
function boughtGoodsNothingHeld(): Order
{
    app(StockEnforcement::class)->switchTo(false, test()->staff, 'Partners must always be able to order.');
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();
    app(StockReservations::class)->release(heldVendorLine(test()->panjabi)->stockReservation, 'Released by hand');
    wholesaleFeeNotify($order->payment);

    return $order->refresh();
}

/** A vendor staff chose supplies this many of the panjabis, and Banij approves them. */
function boughtGoodsPanjabis(int $units): SupplierOffer
{
    $offer = heldVendorOffer(test()->supplier, test()->panjabi);
    heldVendorPick(test()->panjabi, $offer, $units);
    heldVendorCheck(heldVendorCollected(SupplierFulfilmentCommitment::query()->whereNotNull('order_item_allocation_id')->sole()));

    return $offer;
}

it('puts what checkout\'s vendor supplied into Banij\'s warehouse, never into the vendor\'s stock', function () {
    $order = vendorOrderPaid();
    heldVendorCheck(heldVendorCollected());
    $vendorHas = heldVendorStock();
    $shelf = heldVendorShelf($this->scarf)['available'] ?? 0;

    boughtGoodsComeBack(boughtGoodsSent($order));

    expect(heldVendorStock())->toBe($vendorHas)
        ->and(heldVendorShelf($this->scarf)['available'] ?? 0)->toBe($shelf + 4)
        ->and(SupplierPayable::query()->sole()->netAmount()->toDecimal())->toBe('800.00');
});

it('counts what a vendor staff chose supplied, beside Banij\'s own units the line never took', function () {
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();
    $shelf = array_sum(heldVendorShelf($this->panjabi));
    wholesaleFeeNotify($order->payment);
    $offer = heldVendorOffer($this->supplier, $this->panjabi);
    heldVendorPick($this->panjabi, $offer);
    heldVendorCheck(heldVendorCollected(SupplierFulfilmentCommitment::query()->where('order_item_id', heldVendorLine($this->panjabi)->id)->sole()));
    $vendorHas = heldVendorStock($offer);

    boughtGoodsComeBack(boughtGoodsSent($order));

    expect(heldVendorStock($offer))->toBe($vendorHas)
        ->and(heldVendorShelf($this->panjabi)['available'] ?? 0)->toBe($shelf + 10);
});

it('expects the parcel back where a vendor has the whole line and nothing of Banij\'s was held for it', function () {
    $order = boughtGoodsNothingHeld();
    $offer = boughtGoodsPanjabis(10);
    $vendorHas = heldVendorStock($offer);
    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 100]);

    $return = boughtGoodsFailed(boughtGoodsSent($order));
    expect($return->items()->where('order_item_id', heldVendorLine($this->panjabi)->id)->sole()->quantity_sent)->toBe(10);

    boughtGoodsReceived($return);

    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 110])
        ->and(heldVendorStock($offer))->toBe($vendorHas);
});

it('counts damaged units as Banij\'s damaged stock, and charges them as any other', function () {
    $order = vendorOrderPaid();
    heldVendorCheck(heldVendorCollected());
    $vendorHas = heldVendorStock();
    $shelf = heldVendorShelf($this->scarf)['available'];

    $return = boughtGoodsFailed(boughtGoodsSent($order));
    boughtGoodsReceived($return, [$this->scarf->id => ['restock' => 1, 'damaged' => 2]], ChargeParty::Banij, 'One scarf was lost.');

    expect(heldVendorShelf($this->scarf))->toBe(['available' => $shelf + 1, 'damaged' => 2])
        ->and(heldVendorStock())->toBe($vendorHas)
        ->and(SupplierPayable::query()->sole()->netAmount()->toDecimal())->toBe('800.00')
        ->and(OrderDeliveryCharge::query()->where('kind', DeliveryChargeKind::ReturnDamage->value)->sole()->amount->toDecimal())->toBe('600.00');
});

it('splits a line that came partly from a vendor and partly from a warehouse', function () {
    $order = boughtGoodsNothingHeld();
    $offer = boughtGoodsPanjabis(4);
    heldVendorPick($this->panjabi, $this->warehouse, 6);
    $vendorHas = heldVendorStock($offer);
    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 94, 'processing' => 6]);

    $return = boughtGoodsFailed(boughtGoodsSent($order));
    boughtGoodsReceived($return, [$this->panjabi->id => ['restock' => 7, 'damaged' => 2]], ChargeParty::Banij, 'One was lost.');

    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 101, 'damaged' => 2])
        ->and(heldVendorStock($offer))->toBe($vendorHas);
});

it('sends them again from Banij\'s warehouse, and takes them back there once more', function (Closure $bought, string $product, array $sent, array $back) {
    $order = $bought();
    boughtGoodsComeBack(boughtGoodsSent($order));
    expect(heldVendorShelf($this->{$product}))->toBe($back);

    boughtGoodsSentAgain($order);
    expect(heldVendorShelf($this->{$product}))->toBe($sent);

    boughtGoodsComeBack($order);
    expect(heldVendorShelf($this->{$product}))->toBe($back);

    // Ended after that: they are in stock already, and are not counted in again.
    boughtGoodsGivenBack($order);
    expect(heldVendorShelf($this->{$product}))->toBe($back);
})->with([
    'checkout\'s vendor' => [function () {
        $order = vendorOrderPaid();
        heldVendorCheck(heldVendorCollected());

        return $order;
    }, 'scarf', ['available' => 100], ['available' => 104]],
    'a vendor staff chose, beside Banij\'s own units' => [function () {
        $order = vendorOrderPaid();
        heldVendorCheck(heldVendorCollected());
        boughtGoodsPanjabis(10);

        return $order;
    }, 'panjabi', ['available' => 100, 'processing' => 10], ['available' => 110]],
    'a vendor staff chose, with nothing of Banij\'s held' => [function () {
        $order = boughtGoodsNothingHeld();
        heldVendorCheck(heldVendorCollected());
        boughtGoodsPanjabis(10);

        return $order;
    }, 'panjabi', ['available' => 100], ['available' => 110]],
]);

it('puts them back once when the order ends on its second trip', function (Closure $bought, string $product, int $back) {
    $order = $bought();
    boughtGoodsComeBack(boughtGoodsSent($order));
    boughtGoodsSentAgain($order);

    boughtGoodsGivenBack($order);
    boughtGoodsGivenBack($order);

    expect(heldVendorShelf($this->{$product}))->toBe(['available' => $back]);
})->with([
    'checkout\'s vendor' => [function () {
        $order = vendorOrderPaid();
        heldVendorCheck(heldVendorCollected());

        return $order;
    }, 'scarf', 104],
    'a vendor staff chose, beside Banij\'s own units' => [function () {
        $order = vendorOrderPaid();
        heldVendorCheck(heldVendorCollected());
        boughtGoodsPanjabis(10);

        return $order;
    }, 'panjabi', 110],
]);

it('takes them in once when the order was cancelled while the courier had them', function () {
    $order = vendorOrderPaid();
    heldVendorCheck(heldVendorCollected(SupplierFulfilmentCommitment::query()->sole()));
    boughtGoodsPanjabis(10);
    $vendorHas = heldVendorStock();
    boughtGoodsSent($order, collected: false)->shipments()->sole()->forceFill(['status' => OrderCourierStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => 'The courier cancelled the parcel.'])->save();
    app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::Cancelled, $this->staff, 'The courier cancelled the parcel.');
    $return = CourierReturn::query()->sole();

    boughtGoodsCancel($order->refresh())->assertSessionHasNoErrors();
    expect($order->refresh()->cancelled_at)->not->toBeNull()
        ->and(heldVendorShelf($this->scarf))->toBe(['available' => 100]);

    boughtGoodsReceived($return->refresh());
    boughtGoodsReceived($return->refresh());

    expect(heldVendorShelf($this->scarf))->toBe(['available' => 104])
        ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 110])
        ->and(heldVendorStock())->toBe($vendorHas);
});

it('takes them in though Banij\'s own units for the line went back on sale before the parcel came', function () {
    $order = vendorOrderPaid();
    boughtGoodsPanjabis(10);
    boughtGoodsSent($order);
    app(GiveBackOrderStock::class)->handle($order->refresh(), $this->staff, 'The business asked us to cancel it.', withCourier: true);
    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 100]);

    $return = boughtGoodsComeBack($order);

    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 110])
        ->and(ReceiveCourierReturn::leavesOut($return->refresh()))->toBeFalse();
});

it('gives units back to the vendor as before where delivery pays it (the rule before D131)', function () {
    $order = vendorOrderPaid();
    supplierTestOldEarningRule(heldVendorLine($this->scarf));
    expect(heldVendorStock())->toBe(['available' => 6, 'processing' => 4]);

    boughtGoodsComeBack(boughtGoodsSent($order));

    expect(heldVendorStock())->toBe(['available' => 10])
        ->and(heldVendorShelf($this->scarf))->toBe(['available' => 100]);
});

it('says on the return that they go to the warehouse', function () {
    $order = vendorOrderPaid();
    heldVendorCheck(heldVendorCollected());
    $return = boughtGoodsFailed(boughtGoodsSent($order));

    $this->actingAs($this->staff)->get(route('admin.cases.courier-returns.show', $return->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('courier_return.lines', fn ($lines) => collect($lines)->pluck('source')->unique()->values()->all() === ['warehouse']));
});

it('takes in only what the customer did not keep of a partly delivered parcel', function () {
    $order = vendorOrderPaid();
    heldVendorCheck(heldVendorCollected());
    $vendorHas = heldVendorStock();

    $return = boughtGoodsPartlyKept(boughtGoodsSent($order), panjabis: 10, scarves: 1);
    expect($return->items()->sole()->quantity_sent)->toBe(3);
    boughtGoodsReceived($return);

    expect(heldVendorShelf($this->scarf))->toBe(['available' => 103])
        ->and(heldVendorStock())->toBe($vendorHas)
        ->and(SupplierPayable::query()->sole()->netAmount()->toDecimal())->toBe('800.00');
});

it('takes in what came back of a partly delivered line that a vendor and a warehouse supplied', function () {
    $order = boughtGoodsNothingHeld();
    $offer = boughtGoodsPanjabis(4);
    heldVendorPick($this->panjabi, $this->warehouse, 6);
    $vendorHas = heldVendorStock($offer);

    // Five came back: 94 on the shelf and those five, whichever of them the customer kept.
    boughtGoodsReceived(boughtGoodsPartlyKept(boughtGoodsSent($order), panjabis: 5, scarves: 4));

    expect(heldVendorShelf($this->panjabi)['available'])->toBe(99)
        ->and(heldVendorStock($offer))->toBe($vendorHas);
});

it('puts every unit Banij set aside back on sale when a vendor\'s parcel was partly delivered', function () {
    $order = vendorOrderPaid();
    boughtGoodsPanjabis(10);
    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 90, 'processing' => 10]);

    // Seven of the vendor's came back, and none of Banij's own ten ever left.
    boughtGoodsReceived(boughtGoodsPartlyKept(boughtGoodsSent($order), panjabis: 3, scarves: 4));

    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 107]);
});
