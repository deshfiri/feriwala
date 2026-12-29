<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Actions\KeepApprovedGoods;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierStockMovement;
use App\Domain\Supplier\SupplierStockLedger;
use Illuminate\Support\Facades\Artisan;

/*
 * `courier-returns:bought-goods`: goods Banij bought from a vendor that came back from a
 * courier before 2026-12-29 and did not go into its stock (D131, amended then). The returns
 * are recorded here as they were until then. The order is ten panjabis of Banij's and four
 * scarves of a vendor's.
 */
beforeEach(fn () => heldVendorWorld());

/** The list as printed, having changed nothing. */
function oldReturnsList(): string
{
    $before = [StockMovement::query()->count(), SupplierStockMovement::query()->count(), CourierReturn::query()->get()->toArray()];

    expect(Artisan::call('courier-returns:bought-goods'))->toBe(0);
    $printed = Artisan::output();
    expect([StockMovement::query()->count(), SupplierStockMovement::query()->count(), CourierReturn::query()->get()->toArray()])->toBe($before);

    return $printed;
}

/** The cells of the one row listed, without the order it is for. */
function oldReturnsRow(Order $order): array
{
    $rows = array_values(array_filter(explode("\n", oldReturnsList()), fn (string $line) => str_contains($line, $order->reference.' ')));
    expect($rows)->toHaveCount(1);

    return array_slice(array_map(trim(...), explode('|', trim($rows[0], '| '))), 1);
}

/** Counted in as good before the fix. A vendor's units went back to it, where checkout chose it. */
function oldReturnsReceived(CourierReturn $return, bool $toVendor): CourierReturnItem
{
    $product = $toVendor ? test()->scarf : test()->panjabi;
    $line = $return->items()->where('order_item_id', heldVendorLine($product)->id)->sole();
    $return->forceFill(['status' => CourierReturnStatus::Received, 'received_at' => now(), 'received_by' => test()->staff->id])->save();
    $line->forceFill(['restocked_quantity' => $line->quantity_sent])->save();

    if ($toVendor) {
        $stock = test()->offer->stock->refresh();
        app(SupplierStockLedger::class)->move($stock, $stock->buckets()['processing'] > 0 ? StockBucket::Processing : StockBucket::Sold, StockBucket::Available, $line->quantity_sent, 'return_received',
            idempotencyKey: 'courier-return-item:'.$line->public_id.':available', reason: 'Back from the courier.');
    }

    return $line;
}

/** Only this product was on the return: the others are not what is tested. */
function oldReturnsOnly(CourierReturn $return, Product $product): CourierReturn
{
    $return->items()->where('order_item_id', '!=', heldVendorLine($product)->id)->delete();

    return $return;
}

function oldReturnsScarves(): Order
{
    $order = vendorOrderPaid();
    heldVendorCheck(heldVendorCollected());

    return boughtGoodsSent($order);
}

it('lists what went into the stock of checkout\'s vendor', function () {
    $order = oldReturnsScarves();
    $return = boughtGoodsFailed($order);
    oldReturnsReceived($return, toVendor: true);

    expect(oldReturnsRow($order))->toBe([
        $return->reference, now()->toDateString(), $this->scarf->sku, SupplierFulfilmentCommitment::query()->sole()->reference,
        '4 good, 0 damaged', '4', '4', OrderDeliveryStatus::FailedDelivery->label(), 'put in the vendor\'s stock',
    ]);
});

it('lists only the vendor\'s figure where the goods went into Banij\'s stock when the order ended', function () {
    $order = oldReturnsScarves();
    oldReturnsReceived(boughtGoodsFailed($order), toVendor: true);
    app(KeepApprovedGoods::class)->handle(SupplierFulfilmentCommitment::query()->sole(), 4, $this->staff);

    expect(array_slice(oldReturnsRow($order), 5, 2))->toBe(['4', '0']);
});

it('leaves out units sent again from the vendor\'s stock', function () {
    $order = oldReturnsScarves();
    $line = oldReturnsReceived(boughtGoodsFailed($order), toVendor: true);
    app(SupplierStockLedger::class)->move($this->offer->stock->refresh(), StockBucket::Available, StockBucket::Processing, 4, 'reservation_committed',
        idempotencyKey: 'redelivery:'.$order->public_id.':2:'.$line->public_id, reason: 'Sent again.');

    expect(oldReturnsList())->toContain('No goods Banij bought are missing');
});

it('lists what a vendor staff chose supplied and nobody counted', function () {
    $order = vendorOrderPaid();
    boughtGoodsPanjabis(10);
    $return = oldReturnsOnly(boughtGoodsFailed(boughtGoodsSent($order)), $this->panjabi);
    oldReturnsReceived($return, toVendor: false);

    $row = oldReturnsRow($order);
    expect($row[0])->toBe($return->reference)
        ->and($row[2])->toBe($this->panjabi->sku)
        ->and(array_slice($row, 5, 2))->toBe(['0', '10'])
        ->and($row[8])->toBe('counted nowhere');
});

it('lists what no return was ever opened for', function () {
    $order = boughtGoodsNothingHeld();
    boughtGoodsPanjabis(10);
    $return = boughtGoodsFailed(boughtGoodsSent($order));
    expect(oldReturnsList())->toContain('No goods Banij bought are missing');

    $return->items()->delete();
    $return->delete();

    $row = oldReturnsRow($order);
    expect($row[0])->toBe('—')
        ->and(array_slice($row, 5, 2))->toBe(['0', '10'])
        ->and($row[8])->toStartWith('never expected back');
});

it('leaves out everything received since the fix, and everything customers kept', function (Closure $happened) {
    $happened();

    expect(oldReturnsList())->toContain('No goods Banij bought are missing');
})->with([
    'came back' => [fn () => boughtGoodsComeBack(oldReturnsScarves())],
    'came back, sent again and came back' => [function () {
        $order = oldReturnsScarves();
        boughtGoodsComeBack($order);
        boughtGoodsSentAgain($order);
        boughtGoodsComeBack($order);
    }],
    'staff\'s vendor, came back' => [function () {
        $order = vendorOrderPaid();
        boughtGoodsPanjabis(10);
        boughtGoodsComeBack(boughtGoodsSent($order));
    }],
    'delivered' => [fn () => boughtGoodsDelivered(oldReturnsScarves())],
    'partly delivered, all of the vendor\'s kept' => [fn () => boughtGoodsPartlyKept(oldReturnsScarves(), panjabis: 5, scarves: 4)],
    'still with the courier' => [fn () => boughtGoodsFailed(oldReturnsScarves())],
]);
