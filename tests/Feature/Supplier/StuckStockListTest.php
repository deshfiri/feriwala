<?php

use App\Domain\Inventory\Actions\AdjustStock;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockAdjustmentKind;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\StockAllocations;
use App\Domain\Inventory\StockLedger;
use App\Domain\Order\Actions\ReleaseUnitsVendorReplaced;
use App\Domain\Order\Actions\RestoreReturnedStock;
use App\Domain\Order\Data\ReturnedLine;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\ReturnDisposition;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\OrderReturnItem;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierStockMovement;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * `vendor-orders:stuck-stock`: Banij's own units still set aside for a line a vendor supplied,
 * on orders that were over before 2026-12-30, when they began to go back on sale as the parcel
 * leaves (D131). The orders here take the real steps with that switched off, as until then.
 *
 * The line is ten panjabis: 100 were on the shelf, and ten of them are set aside for it.
 */
beforeEach(function () {
    heldVendorWorld();
    app()->instance(ReleaseUnitsVendorReplaced::class, new class extends ReleaseUnitsVendorReplaced
    {
        public function __construct() {}

        public function handle(Order $order, ?User $actor): void {}
    });
});

/** From here on units a vendor replaced go back on sale, as they do now. */
function stuckStockFixed(): void
{
    app()->forgetInstance(ReleaseUnitsVendorReplaced::class);
}

/** The order is paid, and a vendor staff chose supplies this many of its ten panjabis. */
function stuckStockOrder(int $units = 10, ?int $approved = null): Order
{
    $order = vendorOrderPaid();
    heldVendorCheck(heldVendorCollected());
    boughtGoodsPanjabis($units, $approved);

    return $order;
}

function stuckStockDelivered(int $units = 10, ?int $approved = null): Order
{
    $order = stuckStockOrder($units, $approved);
    boughtGoodsDelivered(boughtGoodsSent($order));

    return $order->refresh();
}

/** The list as printed, having changed nothing. */
function stuckStockList(): string
{
    $figures = fn (): array => [StockMovement::query()->count(), SupplierStockMovement::query()->count(), StockItem::query()->orderBy('id')->get()->toArray()];
    $before = $figures();

    expect(Artisan::call('vendor-orders:stuck-stock'))->toBe(0);
    $printed = Artisan::output();
    expect($figures())->toBe($before);

    return $printed;
}

/**
 * The cells of the one row that names this.
 *
 * @return list<string>
 */
function stuckStockRow(string $named): array
{
    $rows = array_values(array_filter(explode("\n", stuckStockList()), fn (string $line) => str_starts_with($line, '| '.$named.' ')));
    expect($rows)->toHaveCount(1);

    return array_map(trim(...), explode('|', trim($rows[0], '| ')));
}

/** How many units the list says are stuck for the order. */
function stuckStockUnits(Order $order): int
{
    return (int) stuckStockRow($order->reference)[6];
}

/** Counted in as good before 2026-12-29, all unless some were lost: every unit was taken for one of Banij's own. */
function stuckStockReceivedAsOwn(CourierReturn $return, int $lost = 0): void
{
    $line = $return->items()->where('order_item_id', heldVendorLine(test()->panjabi)->id)->sole();
    $return->forceFill(['status' => CourierReturnStatus::Received, 'received_at' => now(), 'received_by' => test()->staff->id])->save();
    $line->forceFill(['restocked_quantity' => $line->quantity_sent - $lost])->save();
    app(StockLedger::class)->move(stuckStockShelf(), StockBucket::Processing, StockBucket::Available, $line->quantity_sent - $lost, StockMovementType::Adjustment, new MovementContext(
        reason: 'Back from the courier.', idempotencyKey: 'courier-return-item:'.$line->public_id.':available',
    ));
}

function stuckStockShelf(): StockItem
{
    return StockItem::query()->where('product_id', test()->panjabi->id)->sole();
}

it('lists a delivered order whose own units never went back on sale', function (int $units, ?int $approved, int $stuck) {
    $order = stuckStockDelivered($units, $approved);
    $vendorOrder = SupplierFulfilmentCommitment::query()->whereNotNull('order_item_allocation_id')->sole();

    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 90, 'processing' => 10])
        ->and(stuckStockRow($order->reference))->toBe([
            $order->reference, now()->toDateString(), OrderDeliveryStatus::Delivered->label(), $this->panjabi->sku, $vendorOrder->reference,
            '10', (string) $stuck, 'on sale',
        ])
        ->and(stuckStockRow($this->panjabi->sku))->toBe([
            $this->panjabi->sku, $this->warehouse->code, '90', '10', (string) $stuck, (string) (90 + $stuck), '0',
        ]);
})->with([
    'the vendor supplied the whole line' => [10, null, 10],
    'the vendor supplied part of it' => [4, null, 4],
    'Banij approved part of what the vendor sent' => [10, 8, 8],
]);

it('still lists all of them after the customer returned some', function () {
    $order = stuckStockDelivered();
    $case = OrderReturn::create([
        'order_id' => $order->id, 'business_account_id' => $order->business_account_id, 'source' => 'staff', 'status' => 'under_inspection',
        'reason' => 'damaged', 'requested_at' => now(), 'received_at' => now(),
    ]);
    $item = OrderReturnItem::create(['order_return_id' => $case->id, 'order_item_id' => heldVendorLine($this->panjabi)->id, 'quantity' => 2, 'approved_quantity' => 2]);
    DB::transaction(fn () => app(RestoreReturnedStock::class)->handle($item, new ReturnedLine($item->public_id, 2, ReturnDisposition::Restock), $this->warehouse, $this->staff));

    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 92, 'processing' => 10])
        ->and(stuckStockUnits($order))->toBe(10);
});

it('lists a partly delivered order whose customer kept the whole line', function () {
    $order = stuckStockOrder();
    boughtGoodsPartlyKept(boughtGoodsSent($order), panjabis: 10, scarves: 1);

    expect(stuckStockUnits($order))->toBe(10);
});

it('says where they go back to when they were set aside for the business', function () {
    app(StockAllocations::class)->allocate(stuckStockShelf(), $this->account, 10);
    $order = stuckStockDelivered();

    expect(stuckStockRow($order->reference)[7])->toBe('set aside for the business')
        // On sale does not change: they are the business's.
        ->and(stuckStockRow($this->panjabi->sku)[5])->toBe('90');
});

it('leaves to the courier returns list what that one counts', function (int $units, int $elsewhere, int $stuck) {
    $order = stuckStockOrder($units);
    stuckStockReceivedAsOwn(boughtGoodsPartlyKept(boughtGoodsSent($order), panjabis: 5, scarves: 4));

    Artisan::call('courier-returns:bought-goods');
    expect(Artisan::output())->toMatch('/Units missing from Banij\'s stock \.+ '.$elsewhere.'\b/');

    $stuck === 0
        ? expect(stuckStockList())->toContain('No units of Banij\'s own are stuck')
        : expect(stuckStockUnits($order))->toBe($stuck);
})->with([
    // Either way the two lists together say how many of the vendor's units went.
    'the vendor supplied the whole line' => [10, 5, 5],
    'the vendor supplied part of it' => [4, 4, 0],
]);

it('lists as many as the courier lost of a parcel counted as Banij\'s own, wherever the order went from there', function (Closure $next) {
    $order = stuckStockOrder();
    stuckStockReceivedAsOwn(boughtGoodsFailed(boughtGoodsSent($order)), lost: 2);
    stuckStockFixed();
    $next($order);

    Artisan::call('courier-returns:bought-goods');
    expect(Artisan::output())->toMatch('/Units missing from Banij\'s stock \.+ 8\b/')
        ->and(stuckStockUnits($order))->toBe(2);
})->with([
    'nowhere yet' => [fn () => null],
    'sent again and delivered' => [function (Order $order) {
        boughtGoodsSentAgain($order);
        boughtGoodsDelivered($order);
    }],
]);

it('leaves out an order sent again after all of it came back and was counted as Banij\'s own', function () {
    $order = stuckStockOrder();
    stuckStockReceivedAsOwn(boughtGoodsFailed(boughtGoodsSent($order)));
    boughtGoodsSentAgain($order);
    boughtGoodsDelivered($order);

    expect(heldVendorShelf($this->panjabi))->toBe(['available' => 90, 'processing' => 10])
        ->and(stuckStockList())->toContain('No units of Banij\'s own are stuck');
});

it('leaves out an order whose units went back on sale', function (Closure $happened) {
    $happened();

    expect(stuckStockList())->toContain('No units of Banij\'s own are stuck')->not->toContain('go back by themselves');
})->with([
    'as the parcel left' => [function () {
        stuckStockFixed();
        stuckStockDelivered();
    }],
    'as it was delivered, having left before' => [function () {
        $order = boughtGoodsSent(stuckStockOrder());
        stuckStockFixed();
        boughtGoodsDelivered($order);
    }],
    'as the parcel came back, and it was sent again and delivered' => [function () {
        $order = stuckStockOrder();
        boughtGoodsComeBack(boughtGoodsSent($order));
        boughtGoodsSentAgain($order);
        boughtGoodsDelivered($order);
    }],
    'as it was cancelled' => [fn () => boughtGoodsGivenBack(boughtGoodsSent(stuckStockOrder()))],
]);

it('leaves out an order that has not left, and one no vendor supplied from Banij\'s stock', function (Closure $happened) {
    $happened();

    expect(stuckStockList())->toContain('No units of Banij\'s own are stuck')->not->toContain('go back by themselves');
})->with([
    'with Banij' => [fn () => stuckStockOrder()],
    'waiting for the courier' => [fn () => boughtGoodsSent(stuckStockOrder(), collected: false)],
    'only Banij\'s own went' => [function () {
        $order = vendorOrderPaid();
        heldVendorCheck(heldVendorCollected());
        boughtGoodsDelivered(boughtGoodsSent($order));
    }],
    'nothing of Banij\'s was set aside' => [function () {
        $order = boughtGoodsNothingHeld();
        boughtGoodsPanjabis(10);
        boughtGoodsMoved(boughtGoodsSent($order), OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered);
    }],
]);

it('only counts those that go back by themselves', function (Closure $happened) {
    $happened();

    expect(stuckStockList())->toContain('No units of Banij\'s own are stuck')->toMatch('/Units that go back by themselves[^\n]* 10\b/');
})->with([
    'on their way' => [fn () => boughtGoodsSent(stuckStockOrder())],
    'not delivered' => [fn () => boughtGoodsFailed(boughtGoodsSent(stuckStockOrder()))],
    'partly delivered, and the rest of the line still expected' => [fn () => boughtGoodsPartlyKept(boughtGoodsSent(stuckStockOrder()), panjabis: 5, scarves: 4)],
]);

it('really does put those back by itself', function (Closure $before, Closure $after, array $shelf) {
    $order = stuckStockOrder();
    $before($order);
    stuckStockFixed();
    $after($order);

    expect(heldVendorShelf($this->panjabi))->toBe($shelf)
        ->and(stuckStockList())->toContain('No units of Banij\'s own are stuck')->not->toContain('go back by themselves');
})->with([
    'delivered next' => [fn (Order $order) => boughtGoodsSent($order), fn (Order $order) => boughtGoodsDelivered($order), ['available' => 100]],
    'counted in next' => [fn (Order $order) => boughtGoodsFailed(boughtGoodsSent($order)), fn () => boughtGoodsReceived(CourierReturn::query()->sole()), ['available' => 110]],
    'the rest of the line counted in next' => [fn (Order $order) => boughtGoodsPartlyKept(boughtGoodsSent($order), panjabis: 5, scarves: 4), fn () => boughtGoodsReceived(CourierReturn::query()->sole()), ['available' => 105]],
]);

it('says how many units staff added by hand since, as they may have made up for these', function () {
    app(AdjustStock::class)->handle($this->staff, stuckStockShelf(), StockAdjustmentKind::Receive, 3, 'Delivered by the factory.');
    $this->travel(1)->hours();
    $order = stuckStockDelivered();
    $this->travel(1)->hours();
    app(AdjustStock::class)->handle($this->staff, stuckStockShelf(), StockAdjustmentKind::Receive, 7, 'Found on the shelf at the count.');

    expect(stuckStockUnits($order))->toBe(10)
        ->and(array_slice(stuckStockRow($this->panjabi->sku), 2))->toBe(['100', '10', '10', '110', '7']);
});

it('says so where the warehouse no longer has as many on record', function () {
    stuckStockDelivered();
    stuckStockShelf()->forceFill([StockBucket::Processing->value => 6])->save();

    expect(stuckStockList())->toContain('Fewer in processing than the units listed: '.$this->panjabi->sku);
});
