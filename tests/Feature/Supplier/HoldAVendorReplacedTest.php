<?php

use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\StockAllocations;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\RestoreReturnedStock;
use App\Domain\Order\Data\ReturnedLine;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnDisposition;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\OrderReturnItem;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Support\Facades\DB;

/*
 * Banij's own units set aside for a line, where a vendor's went to the customer instead
 * (D131). Banij bought those from the vendor, so its own never leave the shelf: they are on
 * sale again once the parcel has left, and only once, whatever becomes of it after that.
 *
 * The line is ten panjabis: 100 were on the shelf, and ten of them are set aside for it.
 */
beforeEach(fn () => heldVendorWorld());

/** The order is paid, and a vendor staff chose supplies this many of its ten panjabis. */
function replacedHoldOrder(int $units, ?int $approved = null): Order
{
    $order = vendorOrderPaid();
    heldVendorCheck(heldVendorCollected());
    boughtGoodsPanjabis($units, $approved);

    return $order;
}

/** How many of the vendor's units Banij approved, what the shelf shows with the parcel out, and with it back. */
dataset('replaced holds', [
    'the vendor supplied the whole line' => [10, null, ['available' => 100], ['available' => 110]],
    'the vendor supplied part of it' => [4, null, ['available' => 94, 'processing' => 6], ['available' => 104]],
    'Banij approved part of what the vendor sent' => [10, 8, ['available' => 98, 'processing' => 2], ['available' => 108]],
]);

it('puts them back on sale when the parcel leaves, and not again when it is delivered', function (int $units, ?int $approved, array $out) {
    $order = replacedHoldOrder($units, $approved);
    boughtGoodsSent($order, collected: false);
    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 90, 'processing' => 10]);

    boughtGoodsMoved($order, OrderDeliveryStatus::Shipped);
    expect(heldVendorShelf($this->panjabi))->toBe($out);

    boughtGoodsDelivered($order);
    expect(heldVendorShelf($this->panjabi))->toBe($out);
})->with('replaced holds');

it('puts them back on sale on delivery where the parcel was already out when this began', function () {
    $order = replacedHoldOrder(10);
    boughtGoodsPacked($order);

    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Before units a vendor replaced went back on sale.'), OrderStatusChangeSource::Staff);
    }

    boughtGoodsMoved($order, OrderDeliveryStatus::Delivered);

    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 100]);
});

it('puts them back on sale where a partly delivered parcel brings none of the line back', function (int $units, ?int $approved, array $out) {
    $return = boughtGoodsPartlyKept(boughtGoodsSent(replacedHoldOrder($units, $approved)), panjabis: 10, scarves: 1);
    expect($return->items()->sole()->order_item_id)->toBe(heldVendorLine($this->scarf)->id)
        ->and(heldVendorShelf($this->panjabi))->toBe($out);

    boughtGoodsReceived($return);

    expect(heldVendorShelf($this->panjabi))->toBe($out);
})->with('replaced holds');

it('adds only what came back of the line to them after a partial delivery', function (int $units, array $back) {
    boughtGoodsReceived(boughtGoodsPartlyKept(boughtGoodsSent(replacedHoldOrder($units)), panjabis: 5, scarves: 4));

    expect(heldVendorShelf($this->panjabi))->toBe($back);
})->with([
    'the vendor supplied the whole line' => [10, ['available' => 105]],
    'the vendor supplied part of it' => [4, ['available' => 99, 'processing' => 5]],
]);

it('never puts them back twice when the delivery fails and the order is sent again', function (int $units, ?int $approved, array $out, array $back) {
    $order = replacedHoldOrder($units, $approved);

    $return = boughtGoodsFailed(boughtGoodsSent($order));
    expect(heldVendorShelf($this->panjabi))->toBe($out);

    boughtGoodsReceived($return);
    expect(heldVendorShelf($this->panjabi))->toBe($back);

    boughtGoodsSentAgain($order);
    expect(heldVendorShelf($this->panjabi))->toBe($out);

    boughtGoodsComeBack($order);
    expect(heldVendorShelf($this->panjabi))->toBe($back);

    boughtGoodsSentAgain($order);
    boughtGoodsDelivered($order);
    expect(heldVendorShelf($this->panjabi))->toBe($out);
})->with('replaced holds');

it('never puts them back twice when the order is sent again before its parcel is back', function (int $units, ?int $approved, array $out) {
    $order = replacedHoldOrder($units, $approved);
    boughtGoodsFailed(boughtGoodsSent($order));

    boughtGoodsSentAgain($order);
    boughtGoodsDelivered($order);

    expect(heldVendorShelf($this->panjabi))->toBe($out);
})->with('replaced holds');

it('gives back once what a cancelled order holds, wherever its parcel is', function (Closure $until, int $units, ?int $approved, array $out, array $back) {
    $order = replacedHoldOrder($units, $approved);
    $until($order);

    boughtGoodsGivenBack($order);
    boughtGoodsGivenBack($order);

    expect(heldVendorShelf($this->panjabi))->toBe($back);
})->with([
    'before it leaves' => [fn (Order $order) => null],
    'on its first trip' => [fn (Order $order) => boughtGoodsSent($order)],
    'after it came back' => [fn (Order $order) => boughtGoodsComeBack(boughtGoodsSent($order))],
    'on its second trip' => [function (Order $order) {
        boughtGoodsComeBack(boughtGoodsSent($order));
        boughtGoodsSentAgain($order);
    }],
])->with('replaced holds');

it('counts everything in once where staff cancel the order while a courier that cancelled the parcel has it', function (int $units, ?int $approved, array $out, array $back) {
    $order = replacedHoldOrder($units, $approved);
    boughtGoodsSent($order, collected: false)->shipments()->sole()->forceFill(['status' => OrderCourierStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => 'The courier cancelled the parcel.'])->save();
    app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::Cancelled, $this->staff, 'The courier cancelled the parcel.');

    boughtGoodsCancel($order->refresh())->assertSessionHasNoErrors();
    boughtGoodsReceived(CourierReturn::query()->sole());

    expect($order->refresh()->cancelled_at)->not->toBeNull()
        ->and(heldVendorShelf($this->panjabi))->toBe($back);
})->with('replaced holds');

it('adds only the units a customer returns to them', function () {
    $order = replacedHoldOrder(10);
    boughtGoodsDelivered(boughtGoodsSent($order));
    $case = OrderReturn::create([
        'order_id' => $order->id, 'business_account_id' => $order->business_account_id, 'source' => 'staff', 'status' => 'under_inspection',
        'reason' => 'damaged', 'requested_at' => now(), 'received_at' => now(),
    ]);
    $item = OrderReturnItem::create(['order_return_id' => $case->id, 'order_item_id' => heldVendorLine($this->panjabi)->id, 'quantity' => 2, 'approved_quantity' => 2]);

    DB::transaction(fn () => app(RestoreReturnedStock::class)->handle($item, new ReturnedLine($item->public_id, 2, ReturnDisposition::Restock), $this->warehouse, $this->staff));

    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 102]);
});

it('gives them back to what was set aside for the business, where they came from it', function () {
    $stock = StockItem::query()->where('product_id', $this->panjabi->id)->sole();
    $setAside = app(StockAllocations::class)->allocate($stock, $this->account, 10);
    $order = replacedHoldOrder(4);
    expect($setAside->refresh()->quantity)->toBe(0)
        ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 90, 'processing' => 10]);

    boughtGoodsSent($order);
    expect($setAside->refresh()->quantity)->toBe(4)
        ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 90, 'processing' => 6, 'allocated' => 4]);

    // The four bought from the vendor are nobody's yet; the six go back where they came from.
    boughtGoodsGivenBack($order);
    expect($setAside->refresh()->quantity)->toBe(10)
        ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 94, 'allocated' => 10]);
});

it('lets the parcel go on its way where the warehouse no longer has the units on record', function () {
    $order = replacedHoldOrder(10);
    StockItem::query()->where('product_id', $this->panjabi->id)->sole()->forceFill([StockBucket::Processing->value => 0])->save();

    boughtGoodsSent($order);

    expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Shipped)
        ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 90]);
});
