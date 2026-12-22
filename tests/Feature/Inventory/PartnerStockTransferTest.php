<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Courier\Queries\ResolveShipmentWarehouse;
use App\Domain\Inventory\Actions\AssignPartnerLotWarehouses;
use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\PartnerStockMovement;
use App\Domain\Inventory\Models\PartnerStockTransfer;
use App\Domain\Inventory\Models\StockAllocation;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\Queries\MyProductsOverview;
use App\Domain\Inventory\StockAllocations;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/PartnerStockLotFixtures.php';

/*
 * Moving a Partner's stored units between Banij warehouses, and the stock check
 * beside them (My Products plan, step 6).
 *
 * The units move; nothing the Partner owns does. Their figures, their history
 * and what their stock cost all stay exactly as they were, and only staff with
 * inventory permission ever see a warehouse.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    websiteTestFee(FeeType::WebsiteDelivery, 0);

    $this->manager = testPlatformStaff(PlatformRole::InventoryManager);
    $this->product = websiteTestProduct();
    $this->tejgaon = Warehouse::create(['code' => 'TRF-T-'.Str::upper(Str::random(4)), 'name' => 'Tejgaon', 'is_active' => true, 'is_default' => true]);
    $this->mirpur = Warehouse::create(['code' => 'TRF-M-'.Str::upper(Str::random(4)), 'name' => 'Mirpur', 'is_active' => true]);
    $stock = StockItem::create(['warehouse_id' => $this->tejgaon->id, 'product_id' => $this->product->id]);
    app(StockLedger::class)->move($stock, null, StockBucket::Available, 50, StockMovementType::Adjustment);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['sms_verification_enabled' => false]);

    WebsiteProduct::create([
        'website_id' => $this->website->id, 'business_account_id' => $this->account->id, 'product_id' => $this->product->id,
        'status' => WebsiteProductStatus::Published, 'sync_status' => WebsiteSyncStatus::Pending, 'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT), 'published_at' => now(),
    ]);
});

/**
 * The Partner buys `$units` wholesale to keep at Banij Warehouse, reserved and
 * paid through the real actions: the lot lands in Tejgaon, which filled it.
 */
function partnerTransferBuy(int $units, string $unitPrice = '1500.00', ?Closure $beforePayment = null): Order
{
    $order = Order::factory()->create(['business_account_id' => test()->account->id, 'source' => OrderSource::ErpWholesale, 'wholesale_destination' => WholesaleDestination::Warehouse]);
    $unit = Money::fromDecimal($unitPrice, Currency::BDT);

    $reservation = app(StockReservations::class)->reserve(
        test()->product, null, $units, ReservationKind::OnlinePayment, $order->reference.'-L1', test()->account,
    );

    $order->items()->create([
        'line_number' => 1, 'product_id' => test()->product->id, 'sku' => test()->product->sku,
        'product_name' => test()->product->name, 'quantity' => $units, 'currency_code' => 'BDT',
        'unit_price' => $unit, 'line_subtotal' => $unit->multipliedBy($units), 'line_total' => $unit->multipliedBy($units),
        'stock_reservation_id' => $reservation->id,
    ]);

    if ($beforePayment !== null) {
        $beforePayment($order);
    }

    $payment = $order->payment;
    $payment->transitionTo(PaymentStatus::Initiated)->save();
    $payment->transitionTo(PaymentStatus::Paid);
    $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'transfer-'.Str::random(8)])->save();

    app(ConfirmOrderPayment::class)->handle($payment->refresh());

    return $order->refresh();
}

/** A Storefront customer orders `$quantity` of the Partner's own units. */
function partnerTransferSell(int $quantity): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    $total = bcmul('2600.00', (string) $quantity, 2);

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website, new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-TRF-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => test()->product->sku, 'quantity' => $quantity]],
        claimedUnitPrices: [$money('2600.00')],
        claimedTotals: ['subtotal' => $money($total), 'discount' => $money('0.00'), 'shipping' => $money('0.00'), 'tax' => $money('0.00'), 'grand_total' => $money($total)],
        paymentMethod: 'cod',
    ));

    return $order->refresh();
}

function partnerTransferRow(): PartnerStockItem
{
    return PartnerStockItem::query()->where('business_account_id', test()->account->id)->sole();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function partnerTransferPost(array $overrides = [], ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? test()->manager)->post(
        route('admin.inventory.partner-stock.transfers.store', partnerTransferRow()->public_id),
        [
            'from' => test()->tejgaon->public_id,
            'to' => test()->mirpur->public_id,
            'quantity' => 1,
            'reason' => 'Tejgaon shelf space is being cleared',
            ...$overrides,
        ],
    );
}

/**
 * @return array<string, int>
 */
function partnerTransferBuckets(): array
{
    return partnerTransferRow()->refresh()->buckets();
}

describe('moving units', function () {
    it('moves free units oldest lot first into lots of their own, at exactly what they cost, and leaves the Partner untouched', function () {
        $older = partnerTransferBuy(4, '1500.00');
        $this->travel(1)->hours();
        partnerTransferBuy(6, '1400.00');

        $buckets = partnerTransferBuckets();
        $movements = PartnerStockMovement::query()->count();
        $pricePaid = app(MyProductsOverview::class)->cards($this->account, [$this->product->id])[$this->product->id]['price_paid'];

        partnerTransferPost(['quantity' => 5])->assertSessionHasNoErrors();

        $first = PartnerStockCostLot::query()->where('source_order_item_id', $older->items()->sole()->id)->sole();
        $second = PartnerStockCostLot::query()->where('provenance', 'purchase')->whereKeyNot($first->id)->sole();
        $moved = PartnerStockCostLot::query()->where('provenance', 'transfer')->orderBy('id')->get();
        $transfer = PartnerStockTransfer::query()->sole();

        // The Partner: same figures, nothing in their history, the same price paid.
        expect(partnerTransferBuckets())->toBe($buckets)
            ->and(PartnerStockMovement::query()->count())->toBe($movements)
            ->and(app(MyProductsOverview::class)->cards($this->account, [$this->product->id])[$this->product->id]['price_paid'])->toBe($pricePaid);

        // The older lot empties first, then one unit of the newer.
        expect([$first->remaining_quantity, $second->remaining_quantity])->toBe([0, 5])
            ->and($moved)->toHaveCount(2)
            ->and($moved->map(fn (PartnerStockCostLot $lot) => [
                $lot->warehouse_id, $lot->warehouse_evidence, $lot->transferred_from_lot_id, $lot->origin_lot_id,
                $lot->purchased_quantity, $lot->remaining_quantity, $lot->net_cost?->toDecimal(), $lot->unit_cost?->toDecimal(),
            ])->all())->toBe([
                [$this->mirpur->id, 'stock_transfer', $first->id, $first->id, 4, 4, '6000.00', '1500.00'],
                [$this->mirpur->id, 'stock_transfer', $second->id, $second->id, 1, 1, '1400.00', '1400.00'],
            ])
            // Still in line where they were bought, for the next sale.
            ->and($moved[0]->purchased_at->equalTo($first->purchased_at))->toBeTrue()
            ->and($moved[1]->purchased_at->equalTo($second->purchased_at))->toBeTrue();

        // Every slice is recorded out of one lot and into the other, naming the move.
        expect(DB::table('partner_stock_lot_movements')->where('partner_stock_transfer_id', $transfer->id)->orderBy('id')->get(['type', 'quantity', 'cost', 'partner_stock_movement_id'])->map(fn ($row) => (array) $row)->all())->toBe([
            ['type' => 'moved_out', 'quantity' => -4, 'cost' => '6000.00', 'partner_stock_movement_id' => null],
            ['type' => 'moved_in', 'quantity' => 4, 'cost' => '6000.00', 'partner_stock_movement_id' => null],
            ['type' => 'moved_out', 'quantity' => -1, 'cost' => '1400.00', 'partner_stock_movement_id' => null],
            ['type' => 'moved_in', 'quantity' => 1, 'cost' => '1400.00', 'partner_stock_movement_id' => null],
        ])
            ->and([$transfer->from_warehouse_id, $transfer->to_warehouse_id, $transfer->quantity, $transfer->actor_id])
            ->toBe([$this->tejgaon->id, $this->mirpur->id, 5, $this->manager->id])
            ->and(AuditLog::query()->where('action', 'inventory.partner_stock_transferred')->where('reason', 'Tejgaon shelf space is being cleared')->exists())->toBeTrue();
    });

    it('fills a later Storefront order from the warehouse the units were moved to', function () {
        partnerTransferBuy(10);

        partnerTransferPost(['quantity' => 10])->assertSessionHasNoErrors();

        $order = partnerTransferSell(2);
        $moved = PartnerStockCostLot::query()->where('provenance', 'transfer')->sole();

        expect(app(ResolveShipmentWarehouse::class)->handle($order)->single())->toBe($this->mirpur->id)
            ->and($moved->refresh()->remaining_quantity)->toBe(8);
    });

    it('lets units leave a switched-off warehouse, but never arrive in one', function () {
        partnerTransferBuy(3);

        $this->mirpur->forceFill(['is_active' => false])->save();
        partnerTransferPost()->assertSessionHasErrors('to');

        $this->mirpur->forceFill(['is_active' => true])->save();
        partnerTransferPost(['quantity' => 3])->assertSessionHasNoErrors();

        // Mirpur is being closed: its units go back to Tejgaon.
        $this->mirpur->forceFill(['is_active' => false])->save();
        partnerTransferPost(['from' => $this->mirpur->public_id, 'to' => $this->tejgaon->public_id, 'quantity' => 3])->assertSessionHasNoErrors();

        expect((int) PartnerStockCostLot::query()->where('warehouse_id', $this->mirpur->id)->sum('remaining_quantity'))->toBe(0)
            ->and((int) PartnerStockCostLot::query()->where('warehouse_id', $this->tejgaon->id)->sum('remaining_quantity'))->toBe(3)
            // A lot moved twice still names the purchase lot its units began in.
            ->and(PartnerStockCostLot::query()->where('provenance', 'transfer')->pluck('origin_lot_id')->unique()->all())
            ->toBe([PartnerStockCostLot::query()->where('provenance', 'purchase')->sole()->id]);
    });

    it('refuses more than the warehouse holds free, and moves nothing', function () {
        partnerTransferBuy(3);
        partnerTransferSell(2);

        // Two of the three are held for the order; one is free.
        partnerTransferPost(['quantity' => 2])->assertSessionHasErrors('quantity');

        expect(PartnerStockTransfer::query()->count())->toBe(0)
            ->and(PartnerStockCostLot::query()->where('provenance', 'transfer')->count())->toBe(0)
            ->and(PartnerStockCostLot::query()->where('provenance', 'purchase')->sole()->remaining_quantity)->toBe(1);
    });

    it('refuses moving units to the warehouse they are in', function () {
        partnerTransferBuy(3);

        partnerTransferPost(['to' => $this->tejgaon->public_id])->assertSessionHasErrors('to');

        expect(PartnerStockTransfer::query()->count())->toBe(0);
    });

    it('cannot be rewritten or removed once recorded', function () {
        partnerTransferBuy(3);
        partnerTransferPost()->assertSessionHasNoErrors();

        $transfer = PartnerStockTransfer::query()->sole();

        // Each inside its own savepoint, so one refusal cannot hide the next.
        expect(fn () => DB::transaction(fn () => DB::table('partner_stock_transfers')->where('id', $transfer->id)->update(['quantity' => 2])))->toThrow(QueryException::class)
            ->and(fn () => DB::transaction(fn () => DB::table('partner_stock_transfers')->where('id', $transfer->id)->delete()))->toThrow(QueryException::class)
            ->and(fn () => DB::transaction(fn () => DB::table('partner_stock_cost_lots')->where('provenance', 'transfer')->update(['transferred_from_lot_id' => $transfer->id + 999])))->toThrow(QueryException::class);
    });
});

describe('a stored purchase whose units were moved', function () {
    it('can still be taken back while none of its units are used, from every lot they are in', function () {
        $purchase = partnerTransferBuy(5);
        partnerTransferPost(['quantity' => 3])->assertSessionHasNoErrors();

        expect(app(ReversePartnerPurchase::class)->lines($purchase)[0]['unused'])->toBe(5)
            ->and(app(ReversePartnerPurchase::class)->handle($purchase, null, 'The business cancelled.'))->toBe(5)
            ->and(partnerTransferBuckets()['available'])->toBe(0)
            ->and((int) PartnerStockCostLot::query()->sum('remaining_quantity'))->toBe(0);
    });

    it('can be taken back when it is from before lots existed, also from where its units were moved to', function () {
        $purchase = partnerTransferBuy(5);
        partnerStockFromBeforeLots();
        app(AssignPartnerLotWarehouses::class)->handle(true);
        partnerTransferPost(['quantity' => 3])->assertSessionHasNoErrors();
        $later = partnerTransferBuy(2);

        expect(app(ReversePartnerPurchase::class)->lines($purchase)[0]['unused'])->toBe(5)
            ->and(app(ReversePartnerPurchase::class)->handle($purchase, null, 'The business cancelled.'))->toBe(5)
            ->and(partnerTransferBuckets()['available'])->toBe(2)
            ->and(PartnerStockCostLot::query()->where('remaining_quantity', '>', 0)->sole()->source_order_id)->toBe($later->id);
    });

    it('cannot be taken back once a sale has used a moved unit', function () {
        $purchase = partnerTransferBuy(5);
        partnerTransferPost(['quantity' => 5])->assertSessionHasNoErrors();
        partnerTransferSell(1);

        expect(fn () => app(ReversePartnerPurchase::class)->handle($purchase, null, 'The business cancelled.'))
            ->toThrow(InventoryRefused::class);
    });
});

/** Central stock of the product in one warehouse: what is for sale, set aside and sold. */
function partnerTransferCentral(Warehouse $warehouse): ?array
{
    $row = StockItem::query()->where('warehouse_id', $warehouse->id)->where('product_id', test()->product->id)->first();

    return $row === null ? null : ['available' => $row->available, 'allocated' => $row->allocated, 'processing' => $row->processing, 'sold' => $row->sold];
}

function partnerTransferCancel(Order $order): bool
{
    return app(CancelPaidWholesaleOrder::class)->handleByStaff($order->refresh(), test()->manager, 'The business changed its mind.')[1];
}

describe('a cancelled purchase whose units were moved', function () {
    beforeEach(fn () => websiteTestWallet($this->account, '0.00'));

    it('goes back on sale where its units are, once', function () {
        $purchase = partnerTransferBuy(5);
        expect($purchase->status)->toBe(OrderStatus::Stored)
            ->and(partnerTransferCentral($this->tejgaon))->toBe(['available' => 45, 'allocated' => 0, 'processing' => 0, 'sold' => 5]);
        partnerTransferPost(['quantity' => 3])->assertSessionHasNoErrors();

        expect(partnerTransferCancel($purchase))->toBeTrue()
            ->and(partnerTransferCentral($this->tejgaon))->toBe(['available' => 47, 'allocated' => 0, 'processing' => 0, 'sold' => 0])
            ->and(partnerTransferCentral($this->mirpur))->toBe(['available' => 3, 'allocated' => 0, 'processing' => 0, 'sold' => 0])
            ->and(partnerTransferBuckets()['available'])->toBe(0);

        // Each warehouse's own record says why.
        $in = StockMovement::query()->where('warehouse_id', $this->mirpur->id)->sole();
        expect($in->from_bucket)->toBeNull()
            ->and($in->to_bucket)->toBe(StockBucket::Available)
            ->and($in->actor_id)->toBe($this->manager->id)
            ->and($in->reason)->toContain($purchase->reference)->toContain('Moved here earlier from Tejgaon.');

        expect(partnerTransferCancel($purchase))->toBeFalse()
            ->and(partnerTransferCentral($this->tejgaon)['available'])->toBe(47)
            ->and(partnerTransferCentral($this->mirpur)['available'])->toBe(3);
    });

    it('goes back to the first warehouse when the units were moved back there', function () {
        $purchase = partnerTransferBuy(5);
        partnerTransferPost(['quantity' => 3])->assertSessionHasNoErrors();
        partnerTransferPost(['quantity' => 3, 'from' => $this->mirpur->public_id, 'to' => $this->tejgaon->public_id])->assertSessionHasNoErrors();

        partnerTransferCancel($purchase);

        expect(partnerTransferCentral($this->tejgaon))->toBe(['available' => 50, 'allocated' => 0, 'processing' => 0, 'sold' => 0])
            ->and(partnerTransferCentral($this->mirpur))->toBeNull();
    });

    it('takes only its own units, and adds them to what the other warehouse already has', function () {
        $mirpur = StockItem::create(['warehouse_id' => $this->mirpur->id, 'product_id' => $this->product->id]);
        app(StockLedger::class)->move($mirpur, null, StockBucket::Available, 10, StockMovementType::Adjustment);
        $first = partnerTransferBuy(2);
        $this->travel(1)->hours();
        $second = partnerTransferBuy(4);
        // The oldest move first: both of the first purchase's, and one of the second's.
        partnerTransferPost(['quantity' => 3])->assertSessionHasNoErrors();

        partnerTransferCancel($second);
        expect(partnerTransferCentral($this->tejgaon))->toBe(['available' => 47, 'allocated' => 0, 'processing' => 0, 'sold' => 2])
            ->and(partnerTransferCentral($this->mirpur)['available'])->toBe(11);

        partnerTransferCancel($first);
        expect(partnerTransferCentral($this->tejgaon))->toBe(['available' => 47, 'allocated' => 0, 'processing' => 0, 'sold' => 0])
            ->and(partnerTransferCentral($this->mirpur)['available'])->toBe(13);
    });

    it('stays set aside for the business where its units are, when it was bought from what was set aside', function () {
        $central = StockItem::query()->where('warehouse_id', $this->tejgaon->id)->sole();
        app(StockAllocations::class)->allocate($central, $this->account, 10);
        $purchase = partnerTransferBuy(4);
        expect(partnerTransferCentral($this->tejgaon))->toBe(['available' => 40, 'allocated' => 6, 'processing' => 0, 'sold' => 4]);
        partnerTransferPost(['quantity' => 3])->assertSessionHasNoErrors();

        partnerTransferCancel($purchase);

        expect(partnerTransferCentral($this->tejgaon))->toBe(['available' => 40, 'allocated' => 7, 'processing' => 0, 'sold' => 0])
            ->and(partnerTransferCentral($this->mirpur))->toBe(['available' => 0, 'allocated' => 3, 'processing' => 0, 'sold' => 0])
            ->and(StockAllocation::query()->where('business_account_id', $this->account->id)->orderBy('id')->pluck('quantity')->all())->toBe([7, 3]);
    });

    it('is counted in a warehouse switched off since, which sells nothing', function () {
        $purchase = partnerTransferBuy(5);
        partnerTransferPost(['quantity' => 5])->assertSessionHasNoErrors();
        $this->mirpur->forceFill(['is_active' => false])->save();

        partnerTransferCancel($purchase);

        expect(partnerTransferCentral($this->tejgaon)['available'])->toBe(45)
            ->and(partnerTransferCentral($this->mirpur)['available'])->toBe(5)
            ->and(app(StockReservations::class)->canReserve($this->product, null, 46))->toBeFalse();
    });

    it('goes back where its units are when staff picked its source first, and moved them after', function () {
        $mirpur = StockItem::create(['warehouse_id' => $this->mirpur->id, 'product_id' => $this->product->id]);
        app(StockLedger::class)->move($mirpur, null, StockBucket::Available, 10, StockMovementType::Adjustment);
        $purchase = partnerTransferBuy(5, beforePayment: fn (Order $order) => app(AllocateOrderLineSource::class)->handle(
            $order->items()->sole(), AllocationSourceType::Warehouse, test()->mirpur->public_id, testPlatformStaff(PlatformRole::SuperAdmin), 'Mirpur has more of these.',
        ));

        // Banij's count and the Partner's units name one warehouse.
        expect(PartnerStockCostLot::query()->sole()->warehouse_id)->toBe($this->mirpur->id)
            ->and(partnerTransferCentral($this->tejgaon))->toBe(['available' => 50, 'allocated' => 0, 'processing' => 0, 'sold' => 0])
            ->and(partnerTransferCentral($this->mirpur))->toBe(['available' => 5, 'allocated' => 0, 'processing' => 0, 'sold' => 5]);

        partnerTransferPost(['quantity' => 2, 'from' => $this->mirpur->public_id, 'to' => $this->tejgaon->public_id])->assertSessionHasNoErrors();
        partnerTransferCancel($purchase);

        expect(partnerTransferCentral($this->tejgaon)['available'])->toBe(52)
            ->and(partnerTransferCentral($this->mirpur))->toBe(['available' => 8, 'allocated' => 0, 'processing' => 0, 'sold' => 0]);
    });

    it('stays at the first warehouse when the other one\'s record of the product was deleted', function () {
        $mirpur = StockItem::create(['warehouse_id' => $this->mirpur->id, 'product_id' => $this->product->id]);
        app(StockLedger::class)->move($mirpur, null, StockBucket::Available, 10, StockMovementType::Adjustment);
        $purchase = partnerTransferBuy(5);
        partnerTransferPost(['quantity' => 3])->assertSessionHasNoErrors();
        $mirpur->refresh()->delete();

        partnerTransferCancel($purchase);

        // What staff removed with it is not counted again.
        expect(partnerTransferCentral($this->tejgaon)['available'])->toBe(50)
            ->and($mirpur->refresh()->trashed())->toBeTrue()
            ->and($mirpur->available)->toBe(10);
    });

    it('goes back where its units are when it is from before lots existed too', function () {
        $purchase = partnerTransferBuy(5);
        partnerStockFromBeforeLots();
        app(AssignPartnerLotWarehouses::class)->handle(true);
        partnerTransferPost(['quantity' => 3])->assertSessionHasNoErrors();

        partnerTransferCancel($purchase);

        expect(partnerTransferCentral($this->tejgaon))->toBe(['available' => 47, 'allocated' => 0, 'processing' => 0, 'sold' => 0])
            ->and(partnerTransferCentral($this->mirpur)['available'])->toBe(3);
    });
});

describe('who may see and move Partner stock', function () {
    it('lets staff who may only view see the screens, but not move units', function () {
        partnerTransferBuy(3);
        $viewer = testPlatformStaff(PlatformRole::ProductManager);

        $this->actingAs($viewer)->get(route('admin.inventory.partner-stock.index'))->assertOk();
        $this->actingAs($viewer)->get(route('admin.inventory.partner-stock.show', partnerTransferRow()->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.transfer', false));

        partnerTransferPost(as: $viewer)->assertForbidden();

        expect(PartnerStockTransfer::query()->count())->toBe(0);
    });

    it('never lets a Partner reach them, even their own stock', function () {
        partnerTransferBuy(3);
        $partner = $this->account->owner;

        $this->actingAs($partner)->get(route('admin.inventory.partner-stock.index'))->assertForbidden();
        $this->actingAs($partner)->get(route('admin.inventory.partner-stock.show', partnerTransferRow()->public_id))->assertForbidden();
        partnerTransferPost(as: $partner)->assertForbidden();
    });
});

describe('the screen and the stock check', function () {
    it("shows each warehouse's free and held units, and says the counts agree", function () {
        partnerTransferBuy(10);
        partnerTransferPost(['quantity' => 4])->assertSessionHasNoErrors();
        partnerTransferSell(2);

        $this->actingAs($this->manager)->get(route('admin.inventory.partner-stock.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/inventory/partner-stock')
                ->has('items.data', 1)
                ->where('items.data.0.business.name', $this->account->name)
                ->where('items.data.0.buckets.available', 8)
                ->where('items.data.0.buckets.reserved', 2)
                // The order took the oldest units, still in Tejgaon.
                ->where('items.data.0.warehouses', [
                    ['warehouse' => ['id' => $this->tejgaon->public_id, 'code' => $this->tejgaon->code, 'name' => 'Tejgaon', 'is_active' => true], 'free' => 4, 'held' => 2],
                    ['warehouse' => ['id' => $this->mirpur->public_id, 'code' => $this->mirpur->code, 'name' => 'Mirpur', 'is_active' => true], 'free' => 4, 'held' => 0],
                ])
                ->where('items.data.0.issues', [])
                ->where('summary.rows', 1)
                ->where('summary.needing_attention', 0));

        $this->actingAs($this->manager)->get(route('admin.inventory.partner-stock.show', partnerTransferRow()->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/inventory/partner-stock-item')
                ->has('lots', 2)
                ->where('lots.1.provenance', 'transfer')
                ->has('transfers', 1)
                ->where('transfers.0.quantity', 4)
                ->where('can.transfer', true));
    });

    it('flags units in no known warehouse and figures that disagree, and filters to them', function () {
        partnerTransferBuy(3);

        $other = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);
        $otherRow = PartnerStockItem::create(['business_account_id' => $other->id, 'product_id' => $this->product->id]);

        // Two units nobody can place, and a held figure no hold explains.
        PartnerStockCostLot::create([
            'business_account_id' => $other->id, 'partner_stock_item_id' => $otherRow->id, 'product_id' => $this->product->id,
            'provenance' => PartnerStockCostLot::PROVENANCE_ADJUSTMENT, 'purchased_quantity' => 2, 'remaining_quantity' => 2,
            'currency_code' => 'BDT', 'cost_is_known' => false, 'purchased_at' => now(),
        ]);
        DB::table('partner_stock_items')->where('id', $otherRow->id)->update(['reserved' => 1]);

        $this->actingAs($this->manager)->get(route('admin.inventory.partner-stock.index', ['check' => 'attention']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 1)
                ->where('items.data.0.id', $otherRow->public_id)
                ->where('items.data.0.issues.0.code', 'free_units')
                ->where('items.data.0.issues.1.code', 'unknown_warehouse')
                ->where('items.data.0.issues.2.code', 'held_units')
                ->where('items.data.0.warehouses.0.warehouse', null)
                ->where('summary.rows', 2)
                ->where('summary.needing_attention', 1)
                ->where('summary.unknown_warehouse_units', 2));

        $this->actingAs($this->manager)->get(route('admin.inventory.partner-stock.index', ['warehouse' => $this->tejgaon->public_id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 1)
                ->where('items.data.0.id', partnerTransferRow()->public_id));
    });

    it('finds a partner\'s stock by the last six digits of their ID, and the product by its BPC without its dashes', function () {
        partnerTransferBuy(3);
        $other = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);
        $otherRow = PartnerStockItem::create(['business_account_id' => $other->id, 'product_id' => $this->product->id]);
        $serial = substr((string) DB::table('business_accounts')->where('id', $other->id)->value('partner_number'), -6);

        $this->actingAs($this->manager)->get(route('admin.inventory.partner-stock.index', ['search' => $serial]))
            ->assertInertia(fn (Assert $page) => $page->has('items.data', 1)->where('items.data.0.id', $otherRow->public_id));

        $this->actingAs($this->manager)->get(route('admin.inventory.partner-stock.index', ['search' => str_replace('-', '', strtolower($this->product->sku))]))
            ->assertInertia(fn (Assert $page) => $page->has('items.data', 2));
    });
});

it('prices what a Partner still owns at what it cost, after a hold is given back', function () {
    partnerTransferBuy(10, '1500.00');
    $order = partnerTransferSell(3);

    app(StockReservations::class)->release(StockReservation::query()->findOrFail($order->items()->sole()->stock_reservation_id), 'Customer cancelled.');

    expect(app(MyProductsOverview::class)->cards($this->account, [$this->product->id])[$this->product->id]['price_paid']['amount'])->toBe('1500.00');
});
