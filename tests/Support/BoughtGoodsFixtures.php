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
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Testing\TestResponse;

/*
 * Fixtures for what becomes of goods Banij bought from a vendor for an order line (D131)
 * once their parcel leaves: delivered, partly kept, brought back, sent again or cancelled.
 *
 * Here rather than in one test file because Pest loads every test into one global
 * namespace. They stand on the order of {@see heldVendorWorld()}: ten panjabis from
 * Banij's own stock, and four scarves checkout gave a vendor.
 */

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

    boughtGoodsPacked($order);
    boughtGoodsMoved($order, OrderDeliveryStatus::CourierAssigned, ...($collected ? [OrderDeliveryStatus::Shipped] : []));

    return $order->refresh();
}

/** The order is packed, so its parcel may be handed over. */
function boughtGoodsPacked(Order $order): void
{
    $steps = [
        OrderFulfillmentStatus::PendingReview, OrderFulfillmentStatus::SourceAllocationPending, OrderFulfillmentStatus::Processing,
        OrderFulfillmentStatus::Picking, OrderFulfillmentStatus::Packing, OrderFulfillmentStatus::ReadyForDispatch,
    ];

    foreach (array_slice($steps, (int) array_search($order->refresh()->fulfillment_status, $steps, true) + 1) as $step) {
        $order->moveFulfilmentTo($step, new StatusChange(reason: 'Packed by the test.'), OrderStatusChangeSource::Staff);
    }
}

/** Staff record these steps of its delivery. */
function boughtGoodsMoved(Order $order, OrderDeliveryStatus ...$steps): void
{
    foreach ($steps as $step) {
        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), $step, test()->staff);
    }
}

/** The parcel reaches the customer, who keeps all of it. */
function boughtGoodsDelivered(Order $order): void
{
    boughtGoodsMoved($order, OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered);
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
    boughtGoodsMoved($order, OrderDeliveryStatus::Shipped);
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

/** A vendor staff chose supplies this many of the panjabis, and Banij approves them, all unless said. */
function boughtGoodsPanjabis(int $units, ?int $approved = null): SupplierOffer
{
    $offer = heldVendorOffer(test()->supplier, test()->panjabi);
    heldVendorPick(test()->panjabi, $offer, $units);
    heldVendorCheck(heldVendorCollected(SupplierFulfilmentCommitment::query()->whereNotNull('order_item_allocation_id')->sole()), $approved);

    return $offer;
}
