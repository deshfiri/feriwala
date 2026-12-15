<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\PartnerStockMovement;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The two reports My Products decisions 3 and 4 asked for before anything is
 * put right (approved 2026-12-14): purchases from before the store-or-deliver
 * choice that are still in a Partner's stock, and credited Storefront profits
 * that were charged the cost of the Partner's own units. Both read only.
 */

beforeEach(function () {
    waiveWalletCoverCheck();
    $this->travelTo(CarbonImmutable::parse('2026-11-01 08:00:00'));
    $this->seed(RolesAndPermissionsSeeder::class);
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    websiteTestFee(FeeType::WebsiteDelivery, 0);

    $this->product = websiteTestProduct();
    $this->warehouse = Warehouse::create(['code' => 'RPT-'.Str::upper(Str::random(4)), 'name' => 'Tejgaon', 'is_active' => true, 'is_default' => true]);
    $stock = StockItem::create(['warehouse_id' => $this->warehouse->id, 'product_id' => $this->product->id]);
    app(StockLedger::class)->move($stock, null, StockBucket::Available, 50, StockMovementType::Adjustment);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::DropshippingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['sms_verification_enabled' => false]);

    WebsiteProduct::create([
        'website_id' => $this->website->id, 'business_account_id' => $this->account->id, 'product_id' => $this->product->id,
        'status' => WebsiteProductStatus::Published, 'sync_status' => WebsiteSyncStatus::Pending, 'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT), 'published_at' => now(),
    ]);
});

/**
 * A paid wholesale purchase, reserved and paid through the real actions.
 * Without a destination it is one from before the checkout asked: credited to
 * the Partner's stock the way every purchase then was, and due to ship too.
 */
function cleanupReportBuy(int $units, string $unitPrice, ?WholesaleDestination $destination = null): Order
{
    $order = Order::factory()->create(['business_account_id' => test()->account->id, 'source' => OrderSource::ErpWholesale, 'wholesale_destination' => $destination]);
    $unit = Money::fromDecimal($unitPrice, Currency::BDT);

    $reservation = app(StockReservations::class)->reserve(
        test()->product, null, $units, ReservationKind::OnlinePayment, $order->reference.'-L1', test()->account,
    );

    $line = $order->items()->create([
        'line_number' => 1, 'product_id' => test()->product->id, 'sku' => test()->product->sku,
        'product_name' => test()->product->name, 'quantity' => $units, 'currency_code' => 'BDT',
        'unit_price' => $unit, 'line_subtotal' => $unit->multipliedBy($units), 'line_total' => $unit->multipliedBy($units),
        'stock_reservation_id' => $reservation->id,
    ]);

    $payment = $order->payment;
    $payment->transitionTo(PaymentStatus::Initiated)->save();
    $payment->transitionTo(PaymentStatus::Paid);
    $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'rpt-'.Str::random(8)])->save();

    app(ConfirmOrderPayment::class)->handle($payment->refresh());

    if ($destination === null) {
        app(PartnerStock::class)->receive(test()->account, test()->product->id, null, $units, new MovementContext(
            reason: 'Wholesale purchase, before the store-or-deliver choice',
            sourceType: 'order_item',
            sourceId: $line->id,
            idempotencyKey: ReversePartnerPurchase::creditKey($line),
        ));
    }

    return $order->refresh();
}

/**
 * Move an order's delivery along the courier's steps to `$to`.
 */
function cleanupReportShip(Order $order, OrderDeliveryStatus $to): void
{
    $steps = [OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered];

    foreach ($steps as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);

        if ($step === $to) {
            return;
        }
    }
}

/**
 * A Storefront customer buys `$quantity` of the Partner's own units, cash on
 * delivery; it is delivered, the cash confirmed, and the profit credited.
 */
function cleanupReportSellAndCredit(int $quantity): PartnerStorefrontProfit
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    $total = $money('2600.00')->multipliedBy($quantity);

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website, new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-RPT-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => test()->product->sku, 'quantity' => $quantity]],
        claimedUnitPrices: [$money('2600.00')],
        claimedTotals: ['subtotal' => $total, 'discount' => $money('0.00'), 'shipping' => $money('0.00'), 'tax' => $money('0.00'), 'grand_total' => $total],
        paymentMethod: 'cod',
    ));

    $delivered = CarbonImmutable::parse('2026-11-01 12:00:00');
    test()->travelTo($delivered);
    cleanupReportShip($order, OrderDeliveryStatus::Delivered);

    $settle = app(SettleStorefrontProfit::class);
    $settle->sync($order->refresh());
    $settle->confirmCodCollection(testPlatformStaff(PlatformRole::OrderManager), $order->refresh(), $order->total);

    test()->travelTo($delivered->addHours(25));
    app(ReleaseDueStorefrontProfits::class)->handle($delivered->addHours(25));

    $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole();

    expect($profit->status)->toBe(StorefrontProfitStatus::Released);

    return $profit;
}

describe('purchases still in a Partner\'s stock from before the store-or-deliver choice', function () {
    it('says which were delivered to the Partner, never shipped, or on the way, and changes nothing', function () {
        $delivered = cleanupReportBuy(2, '1500.00');
        cleanupReportShip($delivered, OrderDeliveryStatus::Delivered);
        $kept = cleanupReportBuy(3, '1400.00');
        $travelling = cleanupReportBuy(1, '1450.00');
        cleanupReportShip($travelling, OrderDeliveryStatus::Shipped);
        $stored = cleanupReportBuy(4, '1300.00', WholesaleDestination::Warehouse);

        $before = PartnerStockItem::query()->sole()->buckets();
        $movements = PartnerStockMovement::query()->count();

        expect(Artisan::call('partner-stock:delivered-purchases'))->toBe(0);
        $output = Artisan::output();

        // One row per purchase line, each with what became of it and the plan.
        expect($output)
            ->toMatch('/'.$delivered->reference.' .*Delivered to the Partner .*\\| 2 +\\| 2 +\\| 0 +\\| Remove unused units/')
            ->toMatch('/'.$kept->reference.' .*Never shipped .*\\| 3 +\\| 3 +\\| 0 +\\| Keep as stored/')
            ->toMatch('/'.$travelling->reference.' .*On the way .*\\| 1 +\\| 1 +\\| 0 +\\| Needs a decision/')
            ->toContain('Delivered to the Partner: 1 line(s), 2 unit(s) given, 2 still unused, 0 already used.')
            ->toContain('Never shipped: 1 line(s), 3 unit(s) given, 3 still unused, 0 already used.')
            ->toContain('On the way: 1 line(s), 1 unit(s) given, 1 still unused, 0 already used.')
            ->toContain('2 unused unit(s) of purchases delivered to the Partner are still counted')
            // Paid, but its fulfilment never stopped: it may still ship.
            ->toContain('may yet ship: '.$kept->reference)
            ->toContain('3 line(s) listed. Nothing was changed.')
            // Kept at Banij Warehouse by choice: not in question.
            ->not->toContain($stored->reference);

        expect(PartnerStockItem::query()->sole()->buckets())->toBe($before)
            ->and(PartnerStockMovement::query()->count())->toBe($movements);
    });

    it('says so when there is nothing to look at', function () {
        cleanupReportBuy(4, '1300.00', WholesaleDestination::Warehouse);

        $this->artisan('partner-stock:delivered-purchases')
            ->expectsOutputToContain('No purchase from before the store-or-deliver choice is still in a Partner\'s own stock.')
            ->assertSuccessful();
    });
});

describe('credited profits charged the cost of the Partner\'s own units', function () {
    it('owes back what units kept at Banij were charged, not what units delivered to the Partner were', function () {
        // The oldest units go first: two from the delivered purchase, then two
        // from the one never shipped.
        $delivered = cleanupReportBuy(2, '1500.00');
        cleanupReportShip($delivered, OrderDeliveryStatus::Delivered);
        cleanupReportBuy(3, '1400.00');

        $profit = cleanupReportSellAndCredit(4);

        // As if credited before formula 4, when the cost was taken from the sale.
        DB::table('partner_storefront_profits')->where('id', $profit->id)->update(['formula_version' => 3]);
        $wallet = DB::table('ledger_entries')->count();

        $this->artisan('storefront-profit:own-stock-back-pay')
            ->expectsOutputToContain($profit->order->reference)
            ->expectsOutputToContain('Owed back: ৳2,800.00 to 1 business(es). Not owed: ৳3,000.00. Needs a decision: ৳0.00.')
            ->expectsOutputToContain('Nothing was credited or changed.')
            ->assertSuccessful();

        expect(DB::table('ledger_entries')->count())->toBe($wallet);
    });

    it('lists, separately, sales since formula 4 from units delivered to the Partner, which were charged nothing', function () {
        $delivered = cleanupReportBuy(2, '1500.00');
        cleanupReportShip($delivered, OrderDeliveryStatus::Delivered);
        cleanupReportBuy(3, '1400.00');

        $profit = cleanupReportSellAndCredit(4);

        $this->artisan('storefront-profit:own-stock-back-pay')
            ->expectsOutputToContain('No credited Storefront profit was charged the cost of the Partner\'s own units.')
            ->expectsOutputToContain($profit->order->reference)
            ->expectsOutputToContain('so charged nothing: ৳3,000.00.')
            ->assertSuccessful();
    });

    it('leaves a sale it cannot trace to a purchase for a person to decide', function () {
        cleanupReportBuy(3, '1400.00');
        $profit = cleanupReportSellAndCredit(2);

        DB::table('partner_storefront_profits')->where('id', $profit->id)->update(['formula_version' => 3]);
        DB::table('partner_storefront_profit_lines')->where('partner_storefront_profit_id', $profit->id)->update(['cost_basis' => 'finance_correction']);

        $this->artisan('storefront-profit:own-stock-back-pay')
            ->expectsOutputToContain('Owed back: ৳0.00 to 0 business(es). Not owed: ৳0.00. Needs a decision: ৳2,800.00.')
            ->assertSuccessful();
    });
});

describe('keeping a never-shipped purchase from before the choice as stored', function () {
    it('ends it as Stored with its units still the Partner\'s, records them as sold to the Partner, and does it once', function () {
        $order = cleanupReportBuy(3, '1400.00');
        $central = StockItem::query()->where('product_id', $this->product->id)->sole();
        $centralBefore = $central->buckets();
        $partnerBefore = PartnerStockItem::query()->sole()->buckets();

        $this->artisan('partner-stock:keep-as-stored', ['order' => $order->reference])
            ->expectsOutputToContain('It can be kept as stored')
            ->assertSuccessful();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid);

        $this->artisan('partner-stock:keep-as-stored', ['order' => $order->reference, '--apply' => true])
            ->expectsOutputToContain('is now Stored at Banij Warehouse')
            ->assertSuccessful();

        $central->refresh();

        expect($order->refresh()->status)->toBe(OrderStatus::Stored)
            ->and(OrderStage::of($order))->toBe(OrderStage::Stored)
            ->and(PartnerStockItem::query()->sole()->buckets())->toBe($partnerBefore)
            ->and([$central->processing, $central->sold])->toBe([$centralBefore['processing'] - 3, $centralBefore['sold'] + 3])
            ->and(AuditLog::query()->where('action', 'orders.legacy_purchase_kept_stored')->count())->toBe(1);

        $this->artisan('partner-stock:keep-as-stored', ['order' => $order->reference, '--apply' => true])
            ->expectsOutputToContain('was already Stored. Nothing was changed.')
            ->assertSuccessful();

        expect($central->refresh()->sold)->toBe($centralBefore['sold'] + 3)
            ->and(AuditLog::query()->where('action', 'orders.legacy_purchase_kept_stored')->count())->toBe(1);

        // The report still lists it, as never shipped, but no longer as one that may ship.
        Artisan::call('partner-stock:delivered-purchases');
        expect(Artisan::output())->toContain($order->reference)->not->toContain('may yet ship');
    });

    it('refuses a purchase that has already gone to a courier, and changes nothing', function () {
        $order = cleanupReportBuy(3, '1400.00');
        cleanupReportShip($order, OrderDeliveryStatus::CourierAssigned);

        $this->artisan('partner-stock:keep-as-stored', ['order' => $order->reference, '--apply' => true])
            ->expectsOutputToContain('It has been booked with a courier or shipped.')
            ->assertFailed();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid);
    });

    it('refuses a purchase made with the store-or-deliver choice', function () {
        $order = cleanupReportBuy(2, '1400.00', WholesaleDestination::Address);

        $this->artisan('partner-stock:keep-as-stored', ['order' => $order->reference])
            ->expectsOutputToContain('placed with the store-or-deliver choice')
            ->assertFailed();
    });
});
