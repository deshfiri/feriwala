<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\VerificationCodes;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\DeliveryChargeRule;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLog;
use App\Domain\Billing\PaymentLinkTokens;
use App\Domain\Cases\Queries\CaseEstimate;
use App\Domain\Cases\Queries\CaseFinancials;
use App\Domain\Cases\Queries\ExchangePaymentPanel;
use App\Domain\Courier\Actions\CreateShipmentFromAllocations;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Exceptions\CourierBookingRefused;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Actions\ReceivePartnerPurchase;
use App\Domain\Inventory\Enums\PartnerStockMovementType;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\StockReservations;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\CancelExchangeOrder;
use App\Domain\Order\Actions\ChangeExchangeDeliveryBearer;
use App\Domain\Order\Actions\ChangeReturnResponsibility;
use App\Domain\Order\Actions\ConfirmCodOrder;
use App\Domain\Order\Actions\CorrectExchangeProfits;
use App\Domain\Order\Actions\DecideOrderReturn;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\FinalizeReturnInspection;
use App\Domain\Order\Actions\InitiateOrderPayment;
use App\Domain\Order\Actions\MarkExchangePaid;
use App\Domain\Order\Actions\MarkPartnerStockSold;
use App\Domain\Order\Actions\OpenExchangePayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReceiveReturnParcel;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\RecordExchangeCollection;
use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Order\Actions\RefundOrderReturn;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\RequestOrderReturn;
use App\Domain\Order\Actions\SendCodConfirmationCode;
use App\Domain\Order\Actions\SendOrderPaymentLink;
use App\Domain\Order\Actions\SettleExchangeShare;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Actions\StartReturnInspection;
use App\Domain\Order\Actions\StartReturnSettlement;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\ReturnedLine;
use App\Domain\Order\Data\ReturnSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\ExchangeDeliveryBearer;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnCaseType;
use App\Domain\Order\Enums\ReturnChargeKind;
use App\Domain\Order\Enums\ReturnChargeStatus;
use App\Domain\Order\Enums\ReturnDisposition;
use App\Domain\Order\Enums\ReturnInitiator;
use App\Domain\Order\Enums\ReturnParty;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Enums\ReturnReason;
use App\Domain\Order\Enums\ReturnRefundState;
use App\Domain\Order\Enums\ReturnStatus;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\ExchangePayments;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitLine;
use App\Domain\Order\Models\PartnerStorefrontProfitReversal;
use App\Domain\Order\Models\PartnerStorefrontProfitTopUp;
use App\Domain\Order\Models\ReturnCharge;
use App\Domain\Order\Queries\ExchangeProfitReview;
use App\Domain\Order\Queries\OrderDeliveryPanel;
use App\Domain\Order\Queries\PaidBeforeCount;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Queries\BanijRevenueMetrics;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Website\Actions\DeleteProductFromWebsite;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteDomain;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\WebsiteAddresses;
use App\Models\User;
use App\Notifications\Billing\PaymentReceived;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Exchanges (D35): one return case for the old goods, one replacement order for
 * the new, linked to each other and to the original — and never a second sale.
 *
 * The goods of one order — three panjabis at ৳2,600, ৳80 delivery — are the
 * vehicle, exactly as for a return. An exchange of two of them is asked for and
 * taken through every stage, and the figures are read back: the original ৳80
 * collected once and never again, the ৳40 return charge, the one new ৳80
 * delivery, and so ৳120 of new liability.
 */
beforeEach(function () {
    waiveWalletCoverCheck();
    $this->seed(RolesAndPermissionsSeeder::class);

    $settings = app(SettingsRepository::class);
    $settings->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);

    $this->warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);

    $this->website = Website::factory()->forAccount($this->account)->active()->create(['name' => 'Ayesha Fashion']);
    websiteTestFee(FeeType::WebsiteDelivery, 8000);

    // What a delivery costs Banij to send: ৳80, for any weight, anywhere.
    DeliveryChargeRule::create([
        'weight_from_grams' => 0,
        'currency_code' => 'BDT',
        'base_charge' => Money::fromDecimal('80.00', Currency::BDT),
        'priority' => 0,
        'effective_from' => CarbonImmutable::now()->subDay(),
        'is_active' => true,
    ]);

    $this->selection = WebsiteProduct::create([
        'website_id' => $this->website->id,
        'business_account_id' => $this->account->id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00'),
        'published_at' => now(),
    ]);

    $this->stock = websiteTestOwnsSelection($this->selection, 20);

    $this->manager = testPlatformStaff(PlatformRole::OrderManager);
    $this->finance = testPlatformStaff(PlatformRole::FinanceManager);
});

function exDeliveredOrder(): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website, new WebsiteOrderSubmission(

        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-EX-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => test()->selection->product->sku, 'quantity' => 3]],
        claimedUnitPrices: [$money('2600.00')],
        claimedTotals: [
            'subtotal' => $money('7800.00'),
            'discount' => $money('0.00'),
            'shipping' => $money('80.00'),
            'tax' => $money('0.00'),
            'grand_total' => $money('7880.00'),
        ],
        paymentMethod: 'cod',
    ));

    $code = app(VerificationCodes::class)->issue(SendCodConfirmationCode::PURPOSE, $order->public_id);
    app(ConfirmCodOrder::class)->handle($order, $code);

    $order->refresh();

    foreach ($order->items()->with('stockReservation')->get() as $line) {
        app(StockReservations::class)->commit($line->stockReservation);
    }

    foreach ([
        OrderStatus::ReadyForFulfillment, OrderStatus::Picking, OrderStatus::Packing,
        OrderStatus::ReadyForPickup, OrderStatus::CourierAssigned, OrderStatus::Shipped, OrderStatus::Delivered,
    ] as $status) {
        $order->moveTo($status, new StatusChange(reason: 'Moved by the test, as fulfilment will.'), OrderStatusChangeSource::System);
    }

    app(PartnerStock::class)->move(test()->stock, StockBucket::Processing, StockBucket::Sold, 3, PartnerStockMovementType::Adjustment);

    return $order->refresh();
}

/**
 * Ask for an exchange of `$quantity` panjabis, as the Partner does from their panel.
 *
 * @param  array<string, mixed>  $options
 */
function exAsk(Order $order, int $quantity = 2, array $options = []): OrderReturn
{
    $item = $order->items()->sole();

    [$case] = app(RequestOrderReturn::class)->handle($order, new ReturnSubmission(
        reason: ReturnReason::NotAsDescribed,
        lines: [['sku' => $item->sku, 'quantity' => $quantity]],
        customerNote: 'The size is wrong.',
        idempotencyKey: $options['key'] ?? null,
        caseType: ReturnCaseType::Exchange,
        initiator: $options['initiator'] ?? null,
        onBehalfOf: $options['on_behalf_of'] ?? null,
        responsibleParty: $options['responsible'] ?? null,
        replacements: $options['replacements'] ?? [],
        exchangePaymentMethod: $options['payment'] ?? null,
        exchangeDeliveryBearer: $options['bearer'] ?? null,
    ), $options['source'] ?? OrderStatusChangeSource::Account, $options['actor'] ?? null);

    return $case;
}

function exLine(OrderReturn $case, ReturnDisposition $disposition = ReturnDisposition::Restock): ReturnedLine
{
    $line = $case->items()->sole();

    return new ReturnedLine($line->public_id, (int) $line->approved_quantity, $disposition);
}

function exAdvance(OrderReturn $case, ReturnStatus $to): OrderReturn
{
    $staff = test()->manager;

    // What to do next from each stage, so a case already part-way is carried on, not restarted.
    $next = [
        ReturnStatus::Requested->value => fn () => app(DecideOrderReturn::class)->approve($staff, $case, [], 'The goods are as described.'),
        ReturnStatus::WaitingForParcel->value => fn () => app(ReceiveReturnParcel::class)->handle($staff, $case),
        ReturnStatus::ParcelReceived->value => fn () => app(StartReturnInspection::class)->handle($staff, $case),
        ReturnStatus::UnderInspection->value => fn () => app(FinalizeReturnInspection::class)->approve($staff, $case, [exLine($case)], test()->warehouse, 'Fit to sell.'),
    ];

    while ($case->refresh()->status !== $to && isset($next[$case->status->value])) {
        $next[$case->status->value]();
    }

    return $case->refresh();
}

/**
 * A second product the shop sells, at `$price`, with `$units` of it bought by the Partner.
 */
function exOtherProduct(string $price, int $units = 10): WebsiteProduct
{
    $selection = WebsiteProduct::create([
        'website_id' => test()->website->id,
        'business_account_id' => test()->account->id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal($price),
        'published_at' => now(),
    ]);

    if ($units > 0) {
        test()->otherStock = websiteTestOwnsSelection($selection, $units);
    }

    return $selection;
}

describe('asking for an exchange', function () {
    it('makes one return case and one replacement order, linked to the original and to each other', function () {
        $order = exDeliveredOrder();
        $itemBefore = $order->items()->sole()->only(['sku', 'quantity', 'unit_price', 'line_total']);

        $case = exAsk($order);
        $exchange = $case->exchangeOrder;

        expect($case->case_type)->toBe(ReturnCaseType::Exchange)
            ->and($case->status)->toBe(ReturnStatus::Requested)
            ->and($case->exchange_sequence)->toBe(1)
            ->and($case->exchange_number)->toBe('EX-'.$order->reference)
            ->and($case->original_order_id)->toBe($order->id)
            ->and($case->previous_exchange_id)->toBeNull()
            ->and($exchange)->not->toBeNull()
            ->and($exchange->reference)->toBe('EX-'.$order->reference)
            ->and($exchange->source)->toBe(OrderSource::Exchange)
            ->and($exchange->original_order_id)->toBe($order->id)
            ->and($exchange->exchange_return_id)->toBe($case->id)
            ->and($exchange->status)->toBe(OrderStatus::PendingConfirmation)
            // Not a sale: no payment of its own, and worth nothing to the customer.
            ->and($exchange->payment_id)->toBeNull()
            ->and($exchange->total->toDecimal())->toBe('0.00')
            ->and(OrderReturn::query()->where('order_id', $order->id)->count())->toBe(1)
            ->and(Order::query()->where('source', OrderSource::Exchange)->count())->toBe(1);

        // The replacement line points back at the line it replaces and shares nothing with it.
        $line = $exchange->items()->sole();

        expect($line->replaces_order_item_id)->toBe($order->items()->sole()->id)
            ->and($line->quantity)->toBe(2)
            ->and($line->unit_price->toDecimal())->toBe('2600.00')
            ->and($line->defersProductCost())->toBeFalse()
            ->and($line->stock_reservation_id)->toBeNull();

        // The original order and its line are exactly as they were.
        expect($order->refresh()->items()->sole()->only(['sku', 'quantity', 'unit_price', 'line_total']))->toEqual($itemBefore)
            ->and($order->status)->toBe(OrderStatus::Delivered);
    });

    it('is offered for a product deleted from the website since it was sold', function () {
        $order = exDeliveredOrder();
        app(DeleteProductFromWebsite::class)->handle($this->selection, $this->account->owner);

        $exchange = exAsk($order)->exchangeOrder;

        expect($exchange->items()->sole()->website_product_id)->toBe($this->selection->id);
    });

    it('moves no stock and posts no money until the goods are approved', function () {
        $order = exDeliveredOrder();
        $before = $this->stock->refresh()->buckets();

        $case = exAsk($order);

        expect($this->stock->refresh()->buckets())->toBe($before)
            ->and(ReturnCharge::query()->count())->toBe(0)
            ->and($case->exchangeOrder->items()->sole()->stock_reservation_id)->toBeNull();
    });

    it('snapshots the original delivery, half of it as the return charge, and the new delivery', function () {
        $case = exAsk(exDeliveredOrder());

        expect($case->original_delivery_charge->toDecimal())->toBe('80.00')
            ->and($case->return_charge->toDecimal())->toBe('40.00')
            ->and($case->exchange_delivery_charge->toDecimal())->toBe('80.00')
            ->and($case->exchange_difference_state)->toBe('not_applicable')
            ->and($case->exchange_additional_due->toDecimal())->toBe('0.00')
            ->and($case->exchange_refund_due->toDecimal())->toBe('0.00');
    });

    it('is one case and one order however many times the same request arrives', function () {
        $order = exDeliveredOrder();

        $first = exAsk($order, options: ['key' => 'same-exchange']);
        $second = exAsk($order, options: ['key' => 'same-exchange']);

        expect($second->id)->toBe($first->id)
            ->and(OrderReturn::query()->where('order_id', $order->id)->count())->toBe(1)
            ->and(Order::query()->where('source', OrderSource::Exchange)->count())->toBe(1);
    });

    it('cannot ask for more units than are left to exchange', function () {
        $order = exDeliveredOrder();

        exAsk($order, 2);

        expect(fn () => exAsk($order, 2))->toThrow(ReturnRefused::class)
            ->and(OrderReturn::query()->count())->toBe(1)
            ->and(Order::query()->where('source', OrderSource::Exchange)->count())->toBe(1);
    });

    it('is only for an order that has been delivered', function () {
        $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
        $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];

        [$order] = app(PlaceWebsiteOrder::class)->handle($this->website, new WebsiteOrderSubmission(

            deliveryLocation: deliveryTestLocation(),
            reference: 'SF-EX-NOT-DELIVERED',
            idempotencyKey: (string) Str::uuid(),
            customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+8801712345678'),
            shippingAddress: $address,
            billingAddress: $address,
            items: [['sku' => $this->selection->product->sku, 'quantity' => 1]],
            claimedUnitPrices: [$money('2600.00')],
            claimedTotals: [
                'subtotal' => $money('2600.00'), 'discount' => $money('0.00'), 'shipping' => $money('80.00'),
                'tax' => $money('0.00'), 'grand_total' => $money('2680.00'),
            ],
            paymentMethod: 'cod',
        ));

        expect(fn () => exAsk($order, 1))->toThrow(ReturnRefused::class)
            ->and(Order::query()->where('source', OrderSource::Exchange)->count())->toBe(0);
    });

    it('never lets a Partner declare Banij responsible', function () {
        expect(fn () => exAsk(exDeliveredOrder(), options: ['responsible' => ReturnParty::Banij]))->toThrow(ReturnRefused::class)
            ->and(Order::query()->where('source', OrderSource::Exchange)->count())->toBe(0);
    });
});

describe('the display number', function () {
    it('is EX-ORIGINAL for the first, then -2 and -3, never reused', function () {
        $order = exDeliveredOrder();

        $first = exAsk($order, 1);
        $second = exAsk($order, 1);
        $third = exAsk($order, 1);

        expect($first->exchange_number)->toBe('EX-'.$order->reference)
            ->and($second->exchange_number)->toBe('EX-'.$order->reference.'-2')
            ->and($third->exchange_number)->toBe('EX-'.$order->reference.'-3')
            ->and([$first->exchange_sequence, $second->exchange_sequence, $third->exchange_sequence])->toBe([1, 2, 3])
            ->and($second->exchangeOrder->reference)->toBe('EX-'.$order->reference.'-2');
    });

    it('is not given again when an earlier exchange was refused', function () {
        $order = exDeliveredOrder();

        $first = exAsk($order, 1);
        app(DecideOrderReturn::class)->reject($this->manager, $first, 'The photos show ordinary wear.');

        $second = exAsk($order, 1);

        expect($second->exchange_number)->toBe('EX-'.$order->reference.'-2');
    });

    it('is unique in the database, whatever the application does', function () {
        $order = exDeliveredOrder();
        $first = exAsk($order, 1);

        $second = exAsk($order, 1);

        // A savepoint each, so one refusal does not abort the test's own transaction.
        $refused = fn (Closure $change): bool => (function () use ($change) {
            try {
                DB::transaction($change);
            } catch (QueryException) {
                return true;
            }

            return false;
        })();

        expect($refused(fn () => DB::table('order_returns')->where('id', $first->id)->update(['exchange_number' => 'EX-CHANGED'])))->toBeTrue()
            // Two cases cannot share a place in an original order's sequence.
            ->and($refused(fn () => DB::table('order_returns')->where('id', $second->id)->update(['exchange_sequence' => 1])))->toBeTrue()
            // Nor can two orders share a reference.
            ->and($refused(fn () => DB::table('orders')->where('id', $second->exchange_order_id)->update(['reference' => $first->exchange_number])))->toBeTrue();
    });

    it('continues the original\'s sequence when the replacement is itself exchanged, and remembers the one before', function () {
        $order = exDeliveredOrder();
        $first = exAsk($order, 2);

        // Take the first exchange all the way through, then deliver its replacement.
        exAdvance($first, ReturnStatus::InspectionApproved);
        $replacement = $first->refresh()->exchangeOrder->refresh();

        foreach ([
            OrderStatus::ReadyForFulfillment, OrderStatus::Picking, OrderStatus::Packing,
            OrderStatus::ReadyForPickup, OrderStatus::CourierAssigned, OrderStatus::Shipped, OrderStatus::Delivered,
        ] as $status) {
            $replacement->moveTo($status, new StatusChange(reason: 'Moved by the test.'), OrderStatusChangeSource::System);
        }

        $second = exAsk($replacement->refresh(), 1);

        expect($second->exchange_number)->toBe('EX-'.$order->reference.'-2')
            ->and($second->original_order_id)->toBe($order->id)
            ->and($second->order_id)->toBe($replacement->id)
            ->and($second->previous_exchange_id)->toBe($first->id)
            ->and($second->exchangeOrder->original_order_id)->toBe($order->id);
    });
});

describe('releasing the replacement', function () {
    it('reserves and commits the replacement only once the returned goods are approved', function () {
        $case = exAsk(exDeliveredOrder());
        $replacement = $case->exchangeOrder;

        exAdvance($case, ReturnStatus::UnderInspection);

        expect($replacement->refresh()->status)->toBe(OrderStatus::PendingConfirmation)
            ->and($replacement->items()->sole()->stock_reservation_id)->toBeNull();

        $available = $this->stock->refresh()->available;

        exAdvance($case, ReturnStatus::InspectionApproved);

        // The two returned units went back on the shelf, and two were taken for the replacement.
        expect($replacement->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($replacement->items()->sole()->stock_reservation_id)->not->toBeNull()
            ->and($this->stock->refresh()->available)->toBe($available)
            ->and($this->stock->processing)->toBe(2);
    });

    it('consumes the replacement\'s units when it is delivered, exactly once', function () {
        $case = exAsk(exDeliveredOrder());
        exAdvance($case, ReturnStatus::InspectionApproved);
        $replacement = $case->refresh()->exchangeOrder->refresh();

        app(MarkPartnerStockSold::class)->handle($replacement);
        app(MarkPartnerStockSold::class)->handle($replacement);

        expect($this->stock->refresh()->sold)->toBe(3)
            ->and($this->stock->processing)->toBe(0);
    });

    it('refuses to approve the goods over a replacement nobody can send, and changes nothing', function () {
        $other = exOtherProduct('2600.00', units: 10);
        $otherStock = test()->otherStock;
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $other->product->sku]]);

        exAdvance($case, ReturnStatus::UnderInspection);

        // Someone else takes every unit of it while the returned goods are being looked at.
        app(PartnerStock::class)->move($otherStock, StockBucket::Available, StockBucket::Sold, 10, PartnerStockMovementType::Adjustment);
        $sold = $this->stock->refresh()->sold;

        expect(fn () => app(FinalizeReturnInspection::class)->approve($this->manager, $case, [exLine($case)], $this->warehouse))
            ->toThrow(ReturnRefused::class);

        expect($case->refresh()->status)->toBe(ReturnStatus::UnderInspection)
            ->and($this->stock->refresh()->sold)->toBe($sold)
            ->and($case->exchangeOrder->refresh()->status)->toBe(OrderStatus::PendingConfirmation);
    });

    it('cancels the replacement when the request is refused', function () {
        $case = exAsk(exDeliveredOrder());

        app(DecideOrderReturn::class)->reject($this->manager, $case, 'The photos show ordinary wear.');

        expect($case->exchangeOrder->refresh()->status)->toBe(OrderStatus::Cancelled);
    });

    it('withdraws what a vendor was given for the replacement when the request is refused', function () {
        $case = exAsk(exDeliveredOrder());
        $line = $case->exchangeOrder->items()->sole();
        $offer = supplierTestOffer(Supplier::factory()->create(['status' => SupplierStatus::Approved]), $line->product);
        supplierTestOfferPriceVersion($offer);
        $given = app(AllocateOrderLineSource::class)->handle($line, AllocationSourceType::SupplierOffer, $offer->public_id, $this->manager, 'From the vendor.');

        app(DecideOrderReturn::class)->reject($this->manager, $case, 'The photos show ordinary wear.');

        expect($given->fulfilmentCommitment?->refresh()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and($given->payable?->refresh()->status)->toBe(PayableStatus::Cancelled)
            ->and(array_filter($offer->stock->refresh()->buckets()))->toBe(['available' => 10]);
    });

    it('cancels the replacement, and sends nothing, when the goods fail inspection', function () {
        $case = exAsk(exDeliveredOrder());
        exAdvance($case, ReturnStatus::UnderInspection);

        app(FinalizeReturnInspection::class)->reject($this->manager, $case, 'The items were worn and washed.');

        expect($case->refresh()->status)->toBe(ReturnStatus::InspectionRejected)
            ->and($case->exchangeOrder->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($this->stock->refresh()->processing)->toBe(0);
    });
});

describe('the exchange line\'s stock hold, at the database', function () {
    /**
     * Whether the database refuses `$change`, inside its own savepoint.
     */
    function exDatabaseRefuses(Closure $change): bool
    {
        try {
            DB::transaction($change);
        } catch (QueryException) {
            return true;
        }

        return false;
    }

    it('cannot be changed, cleared or swapped once it is set', function () {
        $case = exAsk(exDeliveredOrder());
        exAdvance($case, ReturnStatus::InspectionApproved);

        $line = $case->refresh()->exchangeOrder->items()->sole();
        $original = $line->stock_reservation_id;
        $spare = DB::table('stock_reservations')->where('id', '<>', $original)->value('id');

        expect($original)->not->toBeNull()
            ->and(exDatabaseRefuses(fn () => DB::table('order_items')->where('id', $line->id)->update(['stock_reservation_id' => null])))->toBeTrue()
            ->and(exDatabaseRefuses(fn () => DB::table('order_items')->where('id', $line->id)->update(['stock_reservation_id' => $spare])))->toBeTrue()
            ->and(DB::table('order_items')->where('id', $line->id)->value('stock_reservation_id'))->toBe($original);
    });

    it('cannot be filled with a reservation made for another line, quantity or order', function () {
        $first = exAsk(exDeliveredOrder(), 1);
        $second = exAsk($first->order, 1);
        exAdvance($first, ReturnStatus::InspectionApproved);

        $firstLine = $first->refresh()->exchangeOrder->items()->sole();
        $secondLine = $second->refresh()->exchangeOrder->items()->sole();

        // The first line's reservation belongs to the first line alone.
        expect(exDatabaseRefuses(fn () => DB::table('order_items')->where('id', $secondLine->id)->update(['stock_reservation_id' => $firstLine->stock_reservation_id])))->toBeTrue();

        // A reservation for a different quantity is not this line's.
        $wrongSize = DB::table('stock_reservations')->where('id', $firstLine->stock_reservation_id)->first();
        $foreign = DB::table('stock_reservations')->insertGetId([
            'public_id' => (string) Str::ulid(), 'partner_stock_item_id' => $wrongSize->partner_stock_item_id,
            'stock_item_id' => $wrongSize->stock_item_id, 'quantity' => 7, 'kind' => 'cod', 'status' => 'active',
            'reference' => $secondLine->order->reference.'-L'.$secondLine->line_number,
            'expires_at' => now()->addDay(), 'business_account_id' => $wrongSize->business_account_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        expect(exDatabaseRefuses(fn () => DB::table('order_items')->where('id', $secondLine->id)->update(['stock_reservation_id' => $foreign])))->toBeTrue()
            ->and(DB::table('order_items')->where('id', $secondLine->id)->value('stock_reservation_id'))->toBeNull();
    });

    it('is never available to an ordinary order\'s line', function () {
        $order = exDeliveredOrder();
        $line = $order->items()->sole();
        $spare = DB::table('stock_reservations')->where('id', '<>', $line->stock_reservation_id)->value('id');

        expect(exDatabaseRefuses(fn () => DB::table('order_items')->where('id', $line->id)->update(['stock_reservation_id' => $spare])))->toBeTrue()
            ->and(exDatabaseRefuses(fn () => DB::table('order_items')->where('id', $line->id)->update(['stock_reservation_id' => null])))->toBeTrue()
            ->and(exDatabaseRefuses(fn () => DB::table('order_items')->where('id', $line->id)->update(['quantity' => 1])))->toBeTrue();
    });
});

describe('what an exchange costs', function () {
    it('charges Banij the return charge and the new delivery, once each, when Banij is responsible', function () {
        $wallet = websiteTestWallet($this->account, '500.00');
        $case = exAsk(exDeliveredOrder(), options: [
            'source' => OrderStatusChangeSource::Staff, 'initiator' => ReturnInitiator::Staff,
            'responsible' => ReturnParty::Banij, 'actor' => $this->manager,
        ]);

        exAdvance($case, ReturnStatus::InspectionApproved);
        app(StartReturnSettlement::class)->handle($this->finance, $case);

        $return = ReturnCharge::query()->where('order_return_id', $case->id)->where('kind', 'return_charge')->sole();
        $delivery = ReturnCharge::query()->where('order_return_id', $case->id)->where('kind', 'exchange_delivery')->sole();

        expect($return->bearer)->toBe(ReturnParty::Banij)
            ->and($return->status)->toBe(ReturnChargeStatus::Recorded)
            ->and($return->amount->toDecimal())->toBe('40.00')
            ->and($delivery->bearer)->toBe(ReturnParty::Banij)
            ->and($delivery->status)->toBe(ReturnChargeStatus::Recorded)
            ->and($delivery->amount->toDecimal())->toBe('80.00')
            ->and($wallet->refresh()->total->toDecimal())->toBe('500.00');
    });

    it('charges the Partner ৳120, not ৳200: the original ৳80 is not charged again', function () {
        $wallet = websiteTestWallet($this->account, '500.00');
        $case = exAsk(exDeliveredOrder());

        exAdvance($case, ReturnStatus::InspectionApproved);
        app(StartReturnSettlement::class)->handle($this->finance, $case);

        $charges = ReturnCharge::query()->where('order_return_id', $case->id)->get();

        expect($charges)->toHaveCount(2)
            ->and($charges->every(fn (ReturnCharge $charge) => $charge->bearer === ReturnParty::Partner && $charge->status === ReturnChargeStatus::Posted))->toBeTrue()
            ->and($charges->sum(fn (ReturnCharge $charge) => (float) $charge->amount->toDecimal()))->toBe(120.0)
            ->and($wallet->refresh()->total->toDecimal())->toBe('380.00')
            ->and(LedgerEntry::query()->where('type', LedgerTransactionType::ReturnChargeDebit->value)->count())->toBe(1)
            ->and(LedgerEntry::query()->where('type', LedgerTransactionType::ExchangeDeliveryDebit->value)->count())->toBe(1);
    });

    it('posts each charge once however many times settlement is asked for', function () {
        websiteTestWallet($this->account, '500.00');
        $case = exAsk(exDeliveredOrder());
        exAdvance($case, ReturnStatus::InspectionApproved);

        app(StartReturnSettlement::class)->handle($this->finance, $case);
        app(StartReturnSettlement::class)->handle($this->finance, $case);

        expect($case->charges()->count())->toBe(2)
            ->and(LedgerEntry::query()->whereIn('type', [LedgerTransactionType::ReturnChargeDebit->value, LedgerTransactionType::ExchangeDeliveryDebit->value])->count())->toBe(2);
    });

    it('moves both charges to the new party, as one compensating pair each, when responsibility changes', function () {
        $wallet = websiteTestWallet($this->account, '500.00');
        $case = exAsk(exDeliveredOrder());
        exAdvance($case, ReturnStatus::InspectionApproved);
        app(StartReturnSettlement::class)->handle($this->finance, $case);

        app(ChangeReturnResponsibility::class)->handle($this->manager, $case, ReturnParty::Banij, 'Sent the wrong size: the fault is ours.');

        expect($wallet->refresh()->total->toDecimal())->toBe('500.00')
            ->and($case->charges()->where('entry_type', 'reversal')->count())->toBe(2)
            ->and($case->charges()->where('entry_type', 'charge')->where('bearer', 'banij')->count())->toBe(2)
            ->and($case->charges()->count())->toBe(6);
    });

    it('does not create a second sale: nothing defers, no payable, no payment', function () {
        $case = exAsk(exDeliveredOrder());
        exAdvance($case, ReturnStatus::InspectionApproved);

        $replacement = $case->refresh()->exchangeOrder;

        expect($replacement->payment_id)->toBeNull()
            ->and($replacement->items()->get()->every(fn ($line) => ! $line->defersProductCost() && $line->supplier_offer_id === null))->toBeTrue()
            ->and(DB::table('order_proceeds_settlements')->count())->toBe(0);
    });
});

describe('paying for an exchange (D35, amended 2027-01-16)', function () {
    it('adds the delivery to what the customer pays when it is theirs, and charges the Partner only the return charge', function () {
        $wallet = websiteTestWallet($this->account, '500.00');
        $dearer = exOtherProduct('3000.00');
        $case = exAsk(exDeliveredOrder(), options: [
            'replacements' => [test()->selection->product->sku => $dearer->product->sku],
            'bearer' => ExchangeDeliveryBearer::Customer,
        ]);

        // ৳800 dearer, plus the ৳80 delivery that is the customer's; by cash on delivery unless asked otherwise.
        expect($case->exchange_customer_due->toDecimal())->toBe('880.00')
            ->and($case->exchange_payment_method)->toBe(ExchangePaymentMethod::Cod)
            ->and($case->exchange_delivery_bearer)->toBe(ExchangeDeliveryBearer::Customer)
            ->and($case->exchange_difference_state)->toBe('collection_pending');

        exAdvance($case, ReturnStatus::InspectionApproved);
        app(StartReturnSettlement::class)->handle($this->finance, $case);

        expect($case->charges()->pluck('kind')->map(fn ($kind) => $kind->value)->all())->toBe([ReturnChargeKind::ReturnCharge->value])
            ->and($wallet->refresh()->total->toDecimal())->toBe('460.00');
    });

    it('takes a customer\'s delivery off what they are owed back first', function () {
        $cheaper = exOtherProduct('2500.00');
        $case = exAsk(exDeliveredOrder(), options: [
            'replacements' => [test()->selection->product->sku => $cheaper->product->sku],
            'bearer' => ExchangeDeliveryBearer::Customer,
        ]);

        // ৳200 owed back for two cheaper units, less the ৳80 delivery: ৳120 back, nothing to pay.
        expect($case->exchange_refund_due->toDecimal())->toBe('120.00')
            ->and($case->exchange_customer_due->toDecimal())->toBe('0.00')
            ->and($case->exchange_payment_method)->toBeNull()
            ->and($case->exchange_difference_state)->toBe('refund_due');
    });

    it('charges the delivery to Banij when Banij pays it, and the return charge still to the Partner', function () {
        websiteTestWallet($this->account, '500.00');
        $case = exAsk(exDeliveredOrder(), options: ['bearer' => ExchangeDeliveryBearer::Banij]);

        exAdvance($case, ReturnStatus::InspectionApproved);
        app(StartReturnSettlement::class)->handle($this->finance, $case);

        $bearers = $case->charges()->get()->mapWithKeys(fn (ReturnCharge $charge) => [$charge->kind->value => $charge->bearer->value])->all();

        expect($bearers)->toBe([
            ReturnChargeKind::ReturnCharge->value => 'partner',
            ReturnChargeKind::ExchangeDelivery->value => 'banij',
        ]);
    });

    it('lets staff change who pays the delivery at review, working what the customer pays out again, until it is charged', function () {
        websiteTestWallet($this->account, '500.00');
        $dearer = exOtherProduct('3000.00');
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $dearer->product->sku]]);
        $change = app(ChangeExchangeDeliveryBearer::class);

        expect($case->exchange_customer_due->toDecimal())->toBe('800.00');

        $change->handle($this->manager, $case, ExchangeDeliveryBearer::Customer, 'The customer asked for the bigger size.');
        expect($case->refresh()->exchange_customer_due->toDecimal())->toBe('880.00');

        $change->handle($this->manager, $case, ExchangeDeliveryBearer::Partner, 'Agreed with the Partner after all.');
        expect($case->refresh()->exchange_customer_due->toDecimal())->toBe('800.00')
            ->and($case->exchange_delivery_bearer)->toBe(ExchangeDeliveryBearer::Partner);

        exAdvance($case, ReturnStatus::InspectionApproved);
        app(StartReturnSettlement::class)->handle($this->finance, $case);

        expect(fn () => $change->handle($this->manager, $case->refresh(), ExchangeDeliveryBearer::Banij, 'Too late to change it here.'))
            ->toThrow(ReturnRefused::class);
    });

    it('holds a replacement paid for online until the payment arrives, and lets cash on delivery go', function () {
        $dearer = exOtherProduct('3000.00');
        $online = exAsk(exDeliveredOrder(), options: [
            'replacements' => [test()->selection->product->sku => $dearer->product->sku],
            'payment' => ExchangePaymentMethod::Online,
        ]);
        exAdvance($online, ReturnStatus::InspectionApproved);
        $gate = app(DispatchGate::class);
        $replacement = $online->refresh()->exchangeOrder;

        expect($gate->awaitsExchangePayment($replacement))->toBeTrue()
            ->and($gate->mayBook($replacement))->toBeFalse()
            ->and($gate->refusal($replacement))->toBe(__('orders.admin.refused.exchange_payment_first'));

        $online->forceFill(['exchange_difference_state' => 'collected'])->save();

        expect($gate->awaitsExchangePayment($replacement->refresh()))->toBeFalse();

        $cod = exAsk(exDeliveredOrder(), options: [
            'replacements' => [test()->selection->product->sku => $dearer->product->sku],
            'payment' => ExchangePaymentMethod::Cod,
        ]);
        exAdvance($cod, ReturnStatus::InspectionApproved);

        expect($gate->awaitsExchangePayment($cod->refresh()->exchangeOrder))->toBeFalse();
    });
});

/** A Banij gateway that can take a payment: SSLCOMMERZ, sandbox. */
function exGatewayOn(): void
{
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
}

/** A dearer exchange the customer pays for online, approved and waiting. */
function exOnlineCase(): OrderReturn
{
    $dearer = exOtherProduct('3000.00');
    $case = exAsk(exDeliveredOrder(), options: [
        'replacements' => [test()->selection->product->sku => $dearer->product->sku],
        'payment' => ExchangePaymentMethod::Online,
    ]);
    exAdvance($case, ReturnStatus::InspectionApproved);

    return $case->refresh();
}

describe('the exchange payment, online (D35, amended 2027-01-16)', function () {
    it('is read back by the shop the customer returns to, and by no other shop', function () {
        exGatewayOn();
        $case = exOnlineCase();
        [$order, $payment] = app(OpenExchangePayment::class)->handle($case);

        [$credential, $secret] = storefrontCredential($this->website, [CredentialScope::OrdersRead]);

        storefrontCall($credential, $secret, 'payments/'.$payment->public_id)->assertOk()
            ->assertJsonPath('data.order_id', $order->public_id)
            ->assertJsonPath('data.payment_status', $payment->status->value);

        $other = Website::factory()->forAccount($this->account)->active()->create(['name' => 'Another shop']);
        [$otherCredential, $otherSecret] = storefrontCredential($other, [CredentialScope::OrdersRead]);

        storefrontCall($otherCredential, $otherSecret, 'payments/'.$payment->public_id)->assertNotFound();
    });

    it('opens one payment on the replacement for what the customer owes, and releases it once paid', function () {
        exGatewayOn();
        $case = exOnlineCase();

        [$order, $payment] = app(OpenExchangePayment::class)->handle($case);
        [, $again] = app(OpenExchangePayment::class)->handle($case);

        expect($payment->purpose)->toBe(PaymentPurpose::ExchangeDifference)
            ->and($payment->amount->toDecimal())->toBe('800.00')
            ->and($payment->gateway)->toBe('sslcommerz')
            ->and($again->id)->toBe($payment->id)
            ->and($order->refresh()->payment_id)->toBeNull()
            ->and($order->gatewayPayment()?->id)->toBe($payment->id)
            ->and($order->awaitsPayment())->toBeTrue();

        // Only money that arrived is counted: an unpaid payment collects nothing.
        app(MarkExchangePaid::class)->handle($payment->refresh());
        expect($case->refresh()->exchange_difference_state)->toBe('collection_pending');

        exSettle($payment);
        app(MarkExchangePaid::class)->handle($payment->refresh());

        expect($case->refresh()->exchange_difference_state)->toBe('collected')
            ->and(app(DispatchGate::class)->awaitsExchangePayment($order->refresh()))->toBeFalse()
            ->and($order->awaitsPayment())->toBeFalse();
    });

    it('has no link for an exchange paid by cash on delivery', function () {
        exGatewayOn();
        $dearer = exOtherProduct('3000.00');
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $dearer->product->sku]]);

        expect(fn () => app(OpenExchangePayment::class)->handle($case))->toThrow(ReturnRefused::class);
    });

    it('closes an unpaid link, and shows a paid one as to give back, when the exchange does not go ahead', function () {
        exGatewayOn();
        $unpaid = exOnlineCase();
        [, $open] = app(OpenExchangePayment::class)->handle($unpaid);

        app(CancelExchangeOrder::class)->handle($unpaid, 'The customer changed their mind.', $this->manager);

        expect($open->refresh()->status)->toBe(PaymentStatus::Cancelled);

        $paid = exOnlineCase();
        [, $payment] = app(OpenExchangePayment::class)->handle($paid);
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now()])->save();

        app(CancelExchangeOrder::class)->handle($paid->refresh(), 'The goods came back damaged.', $this->manager);
        // Once: a repeat changes nothing.
        app(CancelExchangeOrder::class)->handle($paid->refresh(), 'The goods came back damaged.', $this->manager);

        expect($paid->refresh()->exchangeOrder->status)->toBe(OrderStatus::Cancelled)
            ->and($payment->refresh()->status)->toBe(PaymentStatus::Paid)
            ->and(app(ExchangePaymentPanel::class)->for($paid, false, '')['give_back'] ?? null)->toBeTrue()
            ->and(AuditLog::query()->where('action', 'exchange_order.paid_refund_needed')->count())->toBe(1);
    });
});

/** The payment's money arrives, as a verified settlement records it. */
function exSettle(Payment $payment): Payment
{
    $payment->refresh();

    if ($payment->status === PaymentStatus::Draft) {
        $payment->transitionTo(PaymentStatus::Initiated)->save();
    }

    $payment->transitionTo(PaymentStatus::Paid);
    $payment->forceFill(['completed_at' => now(), 'settled_amount' => $payment->amount])->save();

    return $payment->refresh();
}

/** The payment handed to the gateway, which answered "pending": money in flight. */
function exInFlight(Payment $payment): Payment
{
    $payment->refresh()->transitionTo(PaymentStatus::Initiated)->save();
    $payment->transitionTo(PaymentStatus::Pending)->save();

    return $payment->refresh();
}

/**
 * SSLCOMMERZ, faked: a session opens (what it was sent is kept in `init`), and
 * every validation answers `$status` for the payment's own reference and amount.
 */
function exSslCommerz(Payment $payment, string $status = 'VALID'): ArrayObject
{
    $sent = new ArrayObject;

    Http::fake(function (ClientRequest $request) use ($sent, $payment, $status) {
        if (str_contains($request->url(), 'gwprocess')) {
            $sent['init'] = $request->data();

            return Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.sslcommerz.com/gwprocess/v4/gw.php?Q=pay&SESSIONKEY=s-1', 'sessionkey' => 's-1']);
        }

        return Http::response([
            'status' => $status,
            'tran_id' => $payment->reference,
            'currency_amount' => $payment->amount->toDecimal(),
            'currency_type' => 'BDT',
            'error' => $status === 'FAILED' ? 'Declined by the bank.' : null,
        ]);
    });

    return $sent;
}

/** An online exchange, asked for and not yet decided. */
function exOnlineRequest(): OrderReturn
{
    $dearer = exOtherProduct('3000.00');

    return exAsk(exDeliveredOrder(), options: [
        'replacements' => [test()->selection->product->sku => $dearer->product->sku],
        'payment' => ExchangePaymentMethod::Online,
    ])->refresh();
}

describe('the exchange payment, kept to what is owed (D35, amended 2027-01-16)', function () {
    it('closes a link made for what the customer owed before when staff change who pays the delivery, so the next is for what they owe now', function () {
        exGatewayOn();
        $case = exOnlineCase();
        $change = app(ChangeExchangeDeliveryBearer::class);
        [, $first] = app(OpenExchangePayment::class)->handle($case);

        // Another bearer that leaves the amount as it is keeps the link.
        $same = $case->exchange_delivery_bearer === ExchangeDeliveryBearer::Banij ? ExchangeDeliveryBearer::Partner : ExchangeDeliveryBearer::Banij;
        $change->handle($this->manager, $case, $same, 'Agreed with the Partner at review.');
        expect($first->refresh()->status)->toBe(PaymentStatus::Draft);

        $change->handle($this->manager, $case, ExchangeDeliveryBearer::Customer, 'The customer asked for the bigger size.');

        expect($case->refresh()->exchange_customer_due->toDecimal())->toBe('880.00')
            ->and($first->refresh()->status)->toBe(PaymentStatus::Cancelled)
            ->and($first->idempotency_key)->toBeNull();

        [$order, $second] = app(OpenExchangePayment::class)->handle($case);

        expect($second->id)->not->toBe($first->id)
            ->and($second->amount->toDecimal())->toBe('880.00')
            ->and($order->gatewayPayment()?->id)->toBe($second->id)
            ->and(app(ExchangePayments::class)->of($case)->whereIn('status', ['draft', 'initiated'])->count())->toBe(1);
    });

    it('opens no checkout for an amount the case no longer owes', function () {
        exGatewayOn();
        $case = exOnlineCase();
        [$order, $payment] = app(OpenExchangePayment::class)->handle($case);
        exSslCommerz($payment);

        // What is owed moved without the payment being closed (here: by hand).
        $case->forceFill(['exchange_customer_due' => Money::fromDecimal('880.00', Currency::BDT)])->save();

        expect(fn () => app(InitiateOrderPayment::class)->handle($order->refresh()))->toThrow(OrderRefused::class)
            ->and($payment->refresh()->status)->toBe(PaymentStatus::Draft);
    });

    it('opens what the customer owes now from a link sent before the amount changed, and nothing while no link is open', function () {
        exGatewayOn();
        $this->website->forceFill(['domain' => 'ayesha-fashion.test'])->save();
        WebsiteDomain::factory()->serving()->create(['website_id' => $this->website->id, 'domain' => 'ayesha-fashion.test']);
        $case = exOnlineCase();
        [$order, $first] = app(OpenExchangePayment::class)->handle($case);
        $old = app(PaymentLinkTokens::class)->issue($order->refresh(), $first, $first->expires_at);

        app(ChangeExchangeDeliveryBearer::class)->handle($this->manager, $case, ExchangeDeliveryBearer::Customer, 'The customer asked for the bigger size.');

        // The link's payment is closed and none is open: back to the shop, nothing to pay.
        $back = $this->get($old['url'])->assertStatus(303);
        expect($back->headers->get('Location'))->toContain('payment=fail')
            ->and($first->refresh()->status)->toBe(PaymentStatus::Cancelled);

        [, $second] = app(OpenExchangePayment::class)->handle($case);
        $sent = exSslCommerz($second);

        $this->get($old['url'])->assertStatus(303)->assertRedirect('https://sandbox.sslcommerz.com/gwprocess/v4/gw.php?Q=pay&SESSIONKEY=s-1');

        expect($sent['init']['total_amount'])->toBe('880.00')
            ->and($sent['init']['tran_id'])->toBe($second->reference)
            ->and($second->refresh()->status)->toBe(PaymentStatus::Initiated)
            ->and($first->refresh()->status)->toBe(PaymentStatus::Cancelled);
    });

    it('refuses to change who pays the delivery, record the shop\'s collection or open another payment while the customer\'s payment is with the gateway', function () {
        exGatewayOn();
        $case = exOnlineCase();
        [, $payment] = app(OpenExchangePayment::class)->handle($case);
        exInFlight($payment);
        $inFlight = __('cases.errors.exchange_payment_in_flight');

        expect(fn () => app(ChangeExchangeDeliveryBearer::class)->handle($this->manager, $case, ExchangeDeliveryBearer::Customer, 'The customer asked for the bigger size.'))
            ->toThrow(ReturnRefused::class, $inFlight)
            ->and(fn () => app(OpenExchangePayment::class)->handle($case))->toThrow(ReturnRefused::class, $inFlight)
            ->and(fn () => app(RecordExchangeCollection::class)->handle($this->finance, $case, 'The customer paid the shop in cash, receipt 4471.'))
            ->toThrow(ReturnRefused::class, $inFlight);

        $panel = app(ExchangePaymentPanel::class)->for($case->refresh(), true, '');

        expect(app(ExchangePayments::class)->of($case)->count())->toBe(1)
            ->and($case->exchange_customer_due->toDecimal())->toBe('800.00')
            ->and($case->exchange_difference_state)->toBe('collection_pending')
            ->and($panel['awaiting'])->toBeFalse()
            ->and($panel['can_share'])->toBeFalse()
            ->and($panel['notice']['kind'])->toBe('in_flight')
            ->and(trans('cases.errors.exchange_payment_in_flight', [], 'bn'))->not->toBe('cases.errors.exchange_payment_in_flight');
    });

    it('closes a link whose time ran out before making a new one, and never leaves two open', function () {
        exGatewayOn();
        $case = exOnlineCase();
        [, $first] = app(OpenExchangePayment::class)->handle($case);
        $first->forceFill(['expires_at' => now()->subMinute()])->save();

        [, $second] = app(OpenExchangePayment::class)->handle($case);

        expect($second->id)->not->toBe($first->id)
            ->and($first->refresh()->status)->toBe(PaymentStatus::Cancelled)
            ->and(app(ExchangePayments::class)->of($case)->whereIn('status', ['draft', 'initiated'])->count())->toBe(1);
    });

    it('marks the case collected only when what arrived covers what is owed, and records a shortfall for Finance once', function () {
        exGatewayOn();
        $case = exOnlineCase();
        [, $payment] = app(OpenExchangePayment::class)->handle($case);
        $case->forceFill(['exchange_customer_due' => Money::fromDecimal('880.00', Currency::BDT)])->save();

        exSettle($payment);
        app(MarkExchangePaid::class)->handle($payment);
        app(MarkExchangePaid::class)->handle($payment);
        app(MarkExchangePaid::class)->catchUp();

        $audit = AuditLog::query()->where('action', 'order_return.exchange_payment_mismatch')->sole();
        $panel = app(ExchangePaymentPanel::class)->for($case->refresh(), true, '');

        expect($case->exchange_difference_state)->toBe('collection_pending')
            ->and(app(DispatchGate::class)->awaitsExchangePayment($case->exchangeOrder))->toBeTrue()
            ->and($audit->after['short'])->toBe('80.00')
            ->and($audit->is_sensitive)->toBeTrue()
            ->and(AuditLog::query()->where('action', 'order_return.exchange_paid_online')->count())->toBe(0)
            ->and($panel['notice']['kind'])->toBe('short')
            ->and($panel['notice']['amount']['amount'])->toBe('800.00')
            ->and($panel['notice']['due']['amount'])->toBe('880.00')
            ->and($panel['can_share'])->toBeFalse();

        // Money has moved: no second payment, and who pays the delivery stays as it is.
        $other = $case->exchange_delivery_bearer === ExchangeDeliveryBearer::Banij ? ExchangeDeliveryBearer::Partner : ExchangeDeliveryBearer::Banij;

        expect(fn () => app(OpenExchangePayment::class)->handle($case))->toThrow(ReturnRefused::class, __('cases.errors.exchange_already_paid'))
            ->and(fn () => app(ChangeExchangeDeliveryBearer::class)->handle($this->manager, $case, $other, 'Changing it after the money came.'))
            ->toThrow(ReturnRefused::class, __('cases.errors.exchange_delivery_bearer_locked'));
    });

    it('collects what more than covers it, and records the excess to give back', function () {
        exGatewayOn();
        $case = exOnlineCase();
        [, $payment] = app(OpenExchangePayment::class)->handle($case);
        $case->forceFill(['exchange_customer_due' => Money::fromDecimal('700.00', Currency::BDT)])->save();

        app(MarkExchangePaid::class)->handle(exSettle($payment));

        $panel = app(ExchangePaymentPanel::class)->for($case->refresh(), true, '');

        expect($case->exchange_difference_state)->toBe('collected')
            ->and($case->exchange_collected_by)->toBe('gateway')
            ->and(AuditLog::query()->where('action', 'order_return.exchange_payment_mismatch')->sole()->after['excess'])->toBe('100.00')
            ->and($panel['status'])->toBe('paid')
            ->and($panel['give_back'])->toBeTrue()
            ->and($panel['notice']['kind'])->toBe('give_back_extra')
            ->and($panel['notice']['amount']['amount'])->toBe('100.00');
    });

    it('records a payment that arrives after the shop collected it by hand as to give back, never twice collected', function () {
        exGatewayOn();
        $case = exOnlineCase();
        [, $payment] = app(OpenExchangePayment::class)->handle($case);
        $payment->transitionTo(PaymentStatus::Initiated)->save();

        app(RecordExchangeCollection::class)->handle($this->finance, $case, 'The customer paid the shop in cash, receipt 4471.');

        // The link still open is closed with it.
        expect($payment->refresh()->status)->toBe(PaymentStatus::Cancelled);

        // A payment confirmed by hand all the same (Admin → Payments) is the customer's to have back.
        $payment->forceFill(['status' => PaymentStatus::Paid, 'completed_at' => now()])->save();
        app(MarkExchangePaid::class)->handle($payment->refresh());

        $panel = app(ExchangePaymentPanel::class)->for($case->refresh(), true, '');

        expect($case->exchange_collected_by)->toBe('shop')
            ->and(AuditLog::query()->where('action', 'exchange_order.paid_refund_needed')->sole()->after['why'])->toBe('already_collected')
            ->and($panel['give_back'])->toBeTrue()
            ->and($panel['notice']['kind'])->toBe('give_back_extra')
            ->and($panel['notice']['amount']['amount'])->toBe('800.00');
    });

    it('offers no link once the exchange is called off, and makes no payment if one is asked for', function () {
        exGatewayOn();
        $case = exOnlineRequest();
        [, $open] = app(OpenExchangePayment::class)->handle($case);

        app(DecideOrderReturn::class)->reject($this->manager, $case, 'The goods are as described.');

        $panel = app(ExchangePaymentPanel::class)->for($case->refresh(), true, '');

        expect($open->refresh()->status)->toBe(PaymentStatus::Cancelled)
            ->and($panel['awaiting'])->toBeFalse()
            ->and($panel['can_share'])->toBeFalse()
            ->and($panel['expires_at'])->toBeNull()
            ->and($panel['give_back'])->toBeFalse()
            ->and(fn () => app(OpenExchangePayment::class)->handle($case))->toThrow(ReturnRefused::class, __('cases.errors.exchange_not_payable_online'))
            ->and(app(ExchangePayments::class)->of($case)->count())->toBe(1);
    });

    it('never marks a called-off exchange collected: a payment confirmed after it was refused is recorded as to give back', function () {
        exGatewayOn();
        $case = exOnlineRequest();
        [, $payment] = app(OpenExchangePayment::class)->handle($case);
        exInFlight($payment);

        app(DecideOrderReturn::class)->reject($this->manager, $case, 'The goods are as described.');

        // With the gateway: it cannot be closed, so it is recorded.
        expect($payment->refresh()->status)->toBe(PaymentStatus::Pending)
            ->and(AuditLog::query()->where('action', 'exchange_order.payment_in_flight')->count())->toBe(1);

        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now()])->save();
        app(MarkExchangePaid::class)->handle($payment->refresh());
        app(MarkExchangePaid::class)->handle($payment->refresh());

        $panel = app(ExchangePaymentPanel::class)->for($case->refresh(), true, '');

        expect($case->exchange_difference_state)->toBe('collection_pending')
            ->and(AuditLog::query()->where('action', 'order_return.exchange_paid_online')->count())->toBe(0)
            ->and(AuditLog::query()->where('action', 'exchange_order.paid_refund_needed')->sole()->after['why'])->toBe('called_off')
            ->and($panel['give_back'])->toBeTrue()
            ->and($panel['notice']['kind'])->toBe('give_back')
            ->and($panel['can_share'])->toBeFalse();
    });

    it('sends the customer back to the shop after paying, and tells the gateway who the customer is, not who runs the shop', function () {
        exGatewayOn();
        $this->website->forceFill(['domain' => 'ayesha-fashion.test'])->save();
        WebsiteDomain::factory()->serving()->create(['website_id' => $this->website->id, 'domain' => 'ayesha-fashion.test']);
        $case = exOnlineCase();
        [$order, $payment] = app(OpenExchangePayment::class)->handle($case);
        $sent = exSslCommerz($payment);

        app(InitiateOrderPayment::class)->handle($order->refresh());

        expect($sent['init']['success_url'])->toBe(route('website-orders.payment.return', $order->public_id))
            ->and($sent['init']['fail_url'])->toBe(route('website-orders.payment.failed', $order->public_id))
            ->and($sent['init']['cancel_url'])->toBe(route('website-orders.payment.cancelled', $order->public_id))
            ->and($sent['init']['cus_name'])->toBe('Ayesha Rahman')
            ->and($sent['init']['cus_phone'])->toBe($order->customer['mobile'])
            ->and($sent['init']['cus_email'])->not->toBe($this->account->owner->email)
            ->and(Order::forGatewayPayment($payment)?->id)->toBe($order->id)
            ->and($payment->refresh()->status)->toBe(PaymentStatus::Initiated);

        // The gateway posts the customer back: on to the shop, never to a signed-in page of Banij's.
        $home = (string) app(WebsiteAddresses::class)->home($this->website->refresh());
        $back = $this->post(route('website-orders.payment.return', $order->public_id))->assertStatus(303);

        expect($back->headers->get('Location'))->toStartWith($home)
            ->toContain('order='.$order->public_id)
            ->toContain('payment=return');
    });

    it('leaves the payment open to pay again after a declined attempt, as a storefront order\'s is', function () {
        exGatewayOn();
        $case = exOnlineCase();
        [$order, $payment] = app(OpenExchangePayment::class)->handle($case);
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        exSslCommerz($payment, 'FAILED');

        app(SettlePayment::class)->handle($payment, 'val-declined');

        expect($payment->refresh()->status)->toBe(PaymentStatus::Initiated)
            ->and($order->refresh()->awaitsPayment())->toBeTrue()
            ->and(app(SendOrderPaymentLink::class)->canSend($order))->toBeTrue();
    });

    it('is the customer\'s money: the shop is not told Banij received a payment of theirs, and it is named on Banij\'s dashboard', function () {
        exGatewayOn();
        Notification::fake();
        $case = exOnlineCase();
        [, $payment] = app(OpenExchangePayment::class)->handle($case);
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        exSslCommerz($payment);

        app(SettlePayment::class)->handle($payment, 'val-'.$payment->id);

        expect($payment->refresh()->status)->toBe(PaymentStatus::Paid)
            ->and($case->refresh()->exchange_difference_state)->toBe('collected')
            ->and(PaymentPurpose::ExchangeDifference->isPaidByAccount())->toBeFalse()
            ->and(PaymentPurpose::ExchangeDifference->isAccountCheckout())->toBeFalse()
            ->and(__('dashboard.admin.purposes.exchange_difference'))->toBe('Exchange payment')
            ->and(trans('dashboard.admin.purposes.exchange_difference', [], 'bn'))->toBe('এক্সচেঞ্জের পেমেন্ট');

        Notification::assertNotSentTo($this->account->owner, PaymentReceived::class);
    });

    it('records a settlement that could not reach its case, and the unpaid-order sweep collects it', function () {
        exGatewayOn();
        $case = exOnlineCase();
        [, $payment] = app(OpenExchangePayment::class)->handle($case);
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        exSslCommerz($payment);

        $this->mock(MarkExchangePaid::class, fn ($mock) => $mock->shouldReceive('handle')->andThrow(new RuntimeException('The case row could not be locked.')));
        app(SettlePayment::class)->handle($payment, 'val-'.$payment->id);
        $this->app->forgetInstance(MarkExchangePaid::class);

        expect($payment->refresh()->status)->toBe(PaymentStatus::Paid)
            ->and($case->refresh()->exchange_difference_state)->toBe('collection_pending')
            ->and(PaymentLog::query()->where('payment_id', $payment->id)->where('outcome', 'exchange_unapplied')->exists())->toBeTrue();

        app(ExpireUnpaidOrders::class)->handle();

        expect($case->refresh()->exchange_difference_state)->toBe('collected')
            ->and($case->exchange_collected_by)->toBe('gateway')
            ->and(app(MarkExchangePaid::class)->catchUp())->toBe(0)
            ->and(AuditLog::query()->where('action', 'order_return.exchange_paid_online')->count())->toBe(1);
    });

    it('says plainly when no gateway can take the payment, from either link button', function () {
        // No Banij gateway is switched on.
        $case = exOnlineCase();
        $refusal = __('cases.errors.exchange_gateway_unavailable');

        $this->actingAs($this->account->owner)->postJson(route('cases.exchange-payment-link', $case->public_id), [])
            ->assertStatus(422)
            ->assertJsonPath('errors.link.0', $refusal);

        $this->actingAs($this->manager)->postJson(route('admin.cases.returns.exchange-payment-link', $case->public_id), [])
            ->assertStatus(422)
            ->assertJsonPath('errors.link.0', $refusal);

        expect(app(ExchangePayments::class)->of($case)->count())->toBe(0)
            ->and(trans('cases.errors.exchange_gateway_unavailable', [], 'bn'))->not->toBe('cases.errors.exchange_gateway_unavailable');
    });

    it('offers the link on the Partner\'s case page only to someone who may make one', function () {
        exGatewayOn();
        $case = exOnlineCase();
        $manager = User::factory()->staffOf($this->account, AccountRole::Manager)->create();

        $this->actingAs($this->account->owner)->get(route('cases.show', $case->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('exchange_payment.can_share', true));

        $this->actingAs($manager)->get(route('cases.show', $case->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('exchange_payment.awaiting', true)
                ->where('exchange_payment.can_share', false));

        $this->actingAs($manager)->postJson(route('cases.exchange-payment-link', $case->public_id), [])->assertForbidden();
    });

    it('keeps a Partner\'s own top-up apart from their customer\'s exchange payment when they come back from the gateway', function () {
        exGatewayOn();
        $topUp = Payment::create([
            'business_account_id' => $this->account->id,
            'purpose' => PaymentPurpose::WalletTopUp,
            'status' => PaymentStatus::Initiated,
            'amount' => Money::fromDecimal('500.00', Currency::BDT),
            'currency_code' => 'BDT',
            'gateway' => 'sslcommerz',
        ]);
        exSettle($topUp);

        // The customer's link is opened after the top-up, and is still open.
        app(OpenExchangePayment::class)->handle(exOnlineCase());

        $this->actingAs($this->account->owner)->get(route('checkout.return'))
            ->assertRedirect(route('wallet.top-up.result', ['payment' => $topUp->public_id, 'outcome' => 'paid']));
    });
});

/**
 * `$units` more of a selection's product, bought by its Partner at `$unitPrice` a
 * unit: a paid purchase, so its cost lot is exactly that.
 */
function exOwnsAt(WebsiteProduct $selection, int $units, string $unitPrice): void
{
    $order = Order::factory()->create(['business_account_id' => test()->account->id, 'wholesale_destination' => WholesaleDestination::Warehouse, 'paid_at' => now()]);
    $unit = Money::fromDecimal($unitPrice, Currency::BDT);

    $order->items()->create([
        'line_number' => 1,
        'product_id' => $selection->product_id,
        'sku' => $selection->product->sku,
        'product_name' => $selection->product->name,
        'quantity' => $units,
        'currency_code' => 'BDT',
        'unit_price' => $unit,
        'line_subtotal' => $unit->multipliedBy($units),
        'line_total' => $unit->multipliedBy($units),
    ]);

    app(ReceivePartnerPurchase::class)->handle($order->refresh());
}

/**
 * The owner's example (D35, amended 2027-01-16): two panjabis (bought at ৳1,500)
 * exchanged for a product the Partner bought at ৳1,600 a unit and sells at
 * ৳3,000 — ৳800 more for the customer, ৳200 more at wholesale — approved.
 *
 * @param  array<string, mixed>  $options
 */
function exDearerCase(array $options = [], string $wholesale = '1600.00'): OrderReturn
{
    $dearer = exOtherProduct('3000.00', units: 0);
    exOwnsAt($dearer, 10, $wholesale);

    $case = exAsk($options['order'] ?? exDeliveredOrder(), options: [
        'replacements' => [test()->selection->product->sku => $dearer->product->sku],
        ...$options,
    ]);
    exAdvance($case, ReturnStatus::InspectionApproved);

    return $case->refresh();
}

/** The replacement booked with a courier to collect `$cod` (null: nothing recorded) and out for delivery. */
function exShip(OrderReturn $case, ?string $cod = null): Order
{
    $replacement = $case->refresh()->exchangeOrder->refresh();

    Shipment::create([
        'order_id' => $replacement->id,
        'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->firstOrFail()->id,
        'warehouse_id' => test()->warehouse->id,
        'status' => OrderCourierStatus::Assigned,
        'tracking_number' => 'EX-'.Str::upper(Str::random(8)),
        'currency_code' => 'BDT',
        'delivery_charge' => Money::fromDecimal('80.00', Currency::BDT),
        'cod_amount' => $cod === null ? null : Money::fromDecimal($cod, Currency::BDT),
    ]);

    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery] as $step) {
        $replacement->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
    }

    return $replacement->refresh();
}

/** The courier hands the replacement over, and staff record what was collected (null: what was due). */
function exHandOver(Order $replacement, ?string $collected = null, ?string $reason = null): void
{
    app(RecordDeliveryOutcome::class)->handle(test()->manager, $replacement->refresh(), new DeliveryOutcomeSubmission(
        outcome: DeliveryOutcome::Delivered,
        collectedCod: $collected === null ? null : Money::fromDecimal($collected, Currency::BDT),
        adjustmentReason: $reason,
    ));
}

/** The original order's own delivery, as the courier records it: delivered. */
function exDeliverOriginal(Order $order): void
{
    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Delivered by the test.'), OrderStatusChangeSource::Staff);
    }
}

/** An order whose own sale has been paid to the Partner, a day after its delivery: its Platform fee is fixed (D140). */
function exPaidOrder(string $codFee = '1.00'): Order
{
    $order = exDeliveredOrder();
    exDeliverOriginal($order);
    app(SettleStorefrontProfit::class)->sync($order->refresh());
    PartnerStorefrontProfit::query()->where('order_id', $order->id)->update(['cod_charge_percent' => $codFee]);
    test()->travelTo(now()->addHours(25));
    app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());

    return $order->refresh();
}

/** The same, paid before there was a Platform fee: under the COD fee it had that day, for good. */
function exPaidBeforePlatformFee(string $codFee = '1.00'): Order
{
    platformFeeNotYet();
    $order = exPaidOrder($codFee);
    platformFeeBegins();

    return $order->refresh();
}

/** Every rate of a cash on delivery sale from now on. */
function exPlatformFeeRate(string $percent): void
{
    app(ChangePlatformFeeRates::class)->handle(testPlatformStaff(PlatformRole::SuperAdmin), ['partner_cod' => ['enabled' => true, 'percent' => $percent]]);
}

/** @return Collection<string, array<string, mixed>> the case's money rows, by key, as staff see them */
function exMoneyRows(OrderReturn $case): Collection
{
    return collect(app(CaseFinancials::class)->forReturn($case->refresh(), test()->finance)['summary'])->keyBy('key');
}

describe('the original sale, on an exchange (D35, amended 2027-01-16)', function () {
    it('stands when an exchange takes its units back: the credited profit is not taken back, and a plain return still is', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $order = exDeliveredOrder();
        exDeliverOriginal($order);

        $settle = app(SettleStorefrontProfit::class);
        $profit = $settle->sync($order->refresh());
        $this->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());

        $profit->refresh();
        $credited = $wallet->refresh()->total->toDecimal();

        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and($credited)->toBe($profit->profit_amount->toDecimal());

        // Two of the three swapped for the same panjabi in another size: the sale stands.
        $exchange = exAsk($order);
        exAdvance($exchange, ReturnStatus::InspectionApproved);
        $settle->sync($order->refresh());

        $line = PartnerStorefrontProfitLine::query()->where('order_item_id', $order->items()->sole()->id)->sole();

        expect($profit->refresh()->profit_amount->toDecimal())->toBe($credited)
            ->and($line->returned_quantity)->toBe(0)
            ->and($profit->reversals()->count())->toBe(0)
            ->and($wallet->refresh()->total->toDecimal())->toBe($credited);

        // The third comes back on a plain return: that unit's profit is taken back.
        $item = $order->items()->sole();
        [$return] = app(RequestOrderReturn::class)->handle($order->refresh(), new ReturnSubmission(
            reason: ReturnReason::NotAsDescribed,
            lines: [['sku' => $item->sku, 'quantity' => 1]],
            customerNote: 'Not as described.',
            caseType: ReturnCaseType::Return,
        ), OrderStatusChangeSource::Account);
        exAdvance($return, ReturnStatus::InspectionApproved);

        expect($line->refresh()->returned_quantity)->toBe(1)
            ->and($profit->refresh()->reversals()->count())->toBe(1)
            ->and($wallet->refresh()->total->lessThan(Money::fromDecimal($credited, Currency::BDT)))->toBeTrue();
    });

    it('takes back nothing of a customer who swapped a size, and shares nothing: there is no difference', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $case = exAsk(exDeliveredOrder());
        exAdvance($case, ReturnStatus::InspectionApproved);

        exHandOver(exShip($case));
        app(SettleExchangeShare::class)->releaseDue(now()->addDays(2)->toImmutable());

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::NONE)
            ->and($case->exchange_partner_share->toDecimal())->toBe('0.00')
            ->and(exMoneyRows($case)->has('exchange_partner_share'))->toBeFalse()
            ->and($wallet->refresh()->total->toDecimal())->toBe('0.00')
            ->and($case->charges()->where('kind', ReturnChargeKind::ExchangeShare->value)->exists())->toBeFalse();
    });
});

/** The customer sends the replacement back on a plain return of `$quantity` units, received and approved. */
function exSendReplacementBack(Order $replacement, int $quantity): OrderReturn
{
    exReplacementArrived($replacement);

    $line = $replacement->refresh()->items()->sole();
    [$return] = app(RequestOrderReturn::class)->handle($replacement, new ReturnSubmission(
        reason: ReturnReason::NotAsDescribed,
        lines: [['sku' => $line->sku, 'quantity' => $quantity]],
        customerNote: 'Not as described either.',
        caseType: ReturnCaseType::Return,
    ), OrderStatusChangeSource::Account);

    return exAdvance($return, ReturnStatus::InspectionApproved);
}

/** The replacement dispatched and delivered from stock, as fulfilment and the courier would record it. */
function exReplacementArrived(Order $replacement): void
{
    foreach ($replacement->refresh()->items()->with('stockReservation')->get() as $sent) {
        if ($sent->stockReservation?->status === StockReservationStatus::Active) {
            app(StockReservations::class)->commit($sent->stockReservation);
        }
    }

    app(MarkPartnerStockSold::class)->handle($replacement->refresh());

    // The replacement's own order moved on to Delivered, as fulfilment would.
    foreach ([
        OrderStatus::ReadyForFulfillment, OrderStatus::Picking, OrderStatus::Packing,
        OrderStatus::ReadyForPickup, OrderStatus::CourierAssigned, OrderStatus::Shipped, OrderStatus::Delivered,
    ] as $status) {
        if ($replacement->refresh()->canTransitionTo($status)) {
            $replacement->moveTo($status, new StatusChange(reason: 'Moved by the test.'), OrderStatusChangeSource::System);
        }
    }
}

describe('the review of exchanges settled before the sale stood (decided 2026-12-14)', function () {
    it('lists what an exchange wrongly took back, changes nothing, and is for staff who see orders', function () {
        websiteTestWallet($this->account, '0.00');
        $order = exDeliveredOrder();
        exDeliverOriginal($order);

        $profit = app(SettleStorefrontProfit::class)->sync($order->refresh());
        $this->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());

        $exchange = exAsk($order);
        exAdvance($exchange, ReturnStatus::InspectionApproved);

        // What the old rule did: the two swapped units' profit was taken back.
        PartnerStorefrontProfitReversal::create([
            'partner_storefront_profit_id' => $profit->id,
            'currency_code' => 'BDT',
            'amount' => Money::fromDecimal('100.00', Currency::BDT),
            'status' => PartnerStorefrontProfitReversal::STATUS_OWED,
            'cause' => 'return',
            'idempotency_key' => 'partner-storefront-profit-reversal:'.$order->public_id.':old-rule',
            'reason' => 'Units of this order came back after its profit was credited.',
        ]);

        $before = PartnerStorefrontProfitReversal::query()->count();
        $rows = app(ExchangeProfitReview::class)->rows();

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['order']['reference'])->toBe($order->reference)
            ->and($rows[0]['exchanges'])->toBe([$exchange->exchange_number])
            ->and($rows[0]['taken_back']['amount'])->toBe('100.00')
            ->and($rows[0]['give_back']['amount'])->toBe('100.00')
            // Read-only: nothing written.
            ->and(PartnerStorefrontProfitReversal::query()->count())->toBe($before);

        $this->actingAs($this->manager)
            ->get(route('admin.storefront-profits.exchange-review'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/storefront-profits/exchange-review')
                ->where('summary.orders', 1)
                ->where('summary.give_back.amount', '100.00'));

        // Found by its order, its exchange or its partner. The figures stay the whole review's: they are what an approval gives back.
        foreach ([[$order->reference, 1], [strtolower($exchange->exchange_number), 1], [$this->account->name, 1], ['zzqxw', 0]] as [$typed, $found]) {
            $this->actingAs($this->manager)
                ->get(route('admin.storefront-profits.exchange-review', ['search' => $typed]))
                ->assertInertia(fn (Assert $page) => $page
                    ->has('rows.data', $found)
                    ->where('rows.total', $found)
                    ->where('summary.orders', 1)
                    ->where('summary.give_back.amount', '100.00'));
        }

        $this->actingAs($this->account->owner)
            ->get(route('admin.storefront-profits.exchange-review'))
            ->assertForbidden();
    });
});

/**
 * An order whose credited profit an exchange took back under the old rule.
 *
 * @return array{0: Order, 1: PartnerStorefrontProfit, 2: PartnerStorefrontProfitReversal}
 */
function exOldRuleTakeBack(string $amount = '100.00', bool $taken = true): array
{
    $order = exDeliveredOrder();
    exDeliverOriginal($order);

    $profit = app(SettleStorefrontProfit::class)->sync($order->refresh());
    test()->travelTo(now()->addHours(25));
    app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());

    exAdvance(exAsk($order), ReturnStatus::InspectionApproved);

    $reversal = PartnerStorefrontProfitReversal::create([
        'partner_storefront_profit_id' => $profit->id,
        'currency_code' => 'BDT',
        'amount' => Money::fromDecimal($amount, Currency::BDT),
        'status' => PartnerStorefrontProfitReversal::STATUS_OWED,
        'cause' => 'return',
        'idempotency_key' => 'partner-storefront-profit-reversal:'.$order->public_id.':old-rule',
        'reason' => 'Units of this order came back after its profit was credited.',
    ]);

    if ($taken) {
        app(SettleStorefrontProfit::class)->recover($reversal);
    }

    return [$order, $profit->refresh(), $reversal->refresh()];
}

describe('giving back what exchanges took, once approved (decided 2026-12-14)', function () {
    it('credits what was taken from the wallet, records it, and finds nothing left to give', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        [$order, $profit, $reversal] = exOldRuleTakeBack();
        $before = $wallet->refresh()->total;

        expect($reversal->status)->toBe(PartnerStorefrontProfitReversal::STATUS_POSTED);

        $done = app(CorrectExchangeProfits::class)->handle(testPlatformStaff(PlatformRole::WalletManager), 'Exchanges took the original profit back before 14 Dec.', '100.00', 1, passwordConfirmed: true, twoFactorEnabled: true);

        expect($done['orders'])->toBe(1)
            ->and($done['given']->toDecimal())->toBe('100.00')
            ->and($wallet->refresh()->total->toDecimal())->toBe($before->plus(Money::fromDecimal('100.00', Currency::BDT))->toDecimal())
            ->and($profit->refresh()->topped_up_amount->toDecimal())->toBe('100.00')
            ->and($profit->status)->toBe(StorefrontProfitStatus::Released)
            // The taking stays on record; it is answered by the credit.
            ->and($reversal->refresh()->status)->toBe(PartnerStorefrontProfitReversal::STATUS_POSTED)
            ->and(AuditLog::query()->where('action', 'storefront_profit.exchange_corrected')->count())->toBe(1)
            // Nothing left to give: the review is empty, and a second approval is refused.
            ->and(app(ExchangeProfitReview::class)->rows())->toBe([]);

        expect(fn () => app(CorrectExchangeProfits::class)->handle(testPlatformStaff(PlatformRole::WalletManager), 'Exchanges took the original profit back before 14 Dec.', '100.00', 1, passwordConfirmed: true, twoFactorEnabled: true))
            ->toThrow(InvalidArgumentException::class);
    });

    it('lets go of what was only owed, crediting nothing for it', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        [, $profit, $reversal] = exOldRuleTakeBack(taken: false);
        $before = $wallet->refresh()->total;

        app(CorrectExchangeProfits::class)->handle(testPlatformStaff(PlatformRole::WalletManager), 'Exchanges took the original profit back before 14 Dec.', '100.00', 1, passwordConfirmed: true, twoFactorEnabled: true);

        expect($reversal->refresh()->status)->toBe(PartnerStorefrontProfitReversal::STATUS_WAIVED)
            ->and($profit->refresh()->topped_up_amount->toDecimal())->toBe('0.00')
            ->and($wallet->refresh()->total->toDecimal())->toBe($before->toDecimal())
            ->and($profit->claimedTotal()->toDecimal())->toBe('0.00');
    });

    it('pays nothing when the figures changed since they were approved', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        exOldRuleTakeBack();
        $before = $wallet->refresh()->total;

        expect(fn () => app(CorrectExchangeProfits::class)->handle(testPlatformStaff(PlatformRole::WalletManager), 'Exchanges took the original profit back before 14 Dec.', '90.00', 1, passwordConfirmed: true, twoFactorEnabled: true))
            ->toThrow(InvalidArgumentException::class)
            ->and($wallet->refresh()->total->toDecimal())->toBe($before->toDecimal());
    });

    it('is approved behind the password, with a reason, by staff who adjust wallets only', function () {
        websiteTestWallet($this->account, '0.00');
        exOldRuleTakeBack();
        $payload = ['reason' => 'Exchanges took the original profit back before 14 Dec.', 'expected_total' => '100.00', 'expected_orders' => 1];

        // The clock was moved on to release the profit: the password is confirmed on it.
        $confirmed = ['auth.password_confirmed_at' => now()->getTimestamp()];

        $this->actingAs($this->manager)->withSession($confirmed)
            ->post(route('admin.storefront-profits.exchange-review.give-back'), $payload)
            ->assertForbidden();

        $wallets = testPlatformStaff(PlatformRole::WalletManager);

        $this->actingAs($wallets)
            ->get(route('admin.storefront-profits.exchange-review'))
            ->assertInertia(fn (Assert $page) => $page->where('can_correct', true)->where('summary.payable_orders', 1));

        $this->actingAs($wallets)->withSession($confirmed)
            ->post(route('admin.storefront-profits.exchange-review.give-back'), [...$payload, 'reason' => 'short'])
            ->assertSessionHasErrors('reason');

        expect(PartnerStorefrontProfitTopUp::query()->count())->toBe(0);
    });
});

describe('a replacement that comes back after its share was credited (decided 2026-12-14)', function () {
    it('is like a normal return: the share is taken back, and the original sale is undone for those units', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $order = exDeliveredOrder();
        exDeliverOriginal($order);

        // The original sale's profit, credited.
        $settle = app(SettleStorefrontProfit::class);
        $profit = $settle->sync($order->refresh());
        $this->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle(CarbonImmutable::now());
        $originalProfit = $wallet->refresh()->total;

        // Two units swapped for a dearer product; its ৳592 share credited 24 hours after delivery.
        $case = exDearerCase(['order' => $order]);
        $replacement = exShip($case, cod: '800.00');
        exHandOver($replacement);
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::CREDITED)
            ->and($wallet->refresh()->total->toDecimal())->toBe($originalProfit->plus(Money::fromDecimal('592.00', Currency::BDT))->toDecimal());

        // Both replacement units come back.
        exSendReplacementBack($replacement, 2);

        $line = PartnerStorefrontProfitLine::query()->where('order_item_id', $order->items()->sole()->id)->sole();
        $takenBack = $case->refresh()->charges()->where('kind', ReturnChargeKind::ExchangeShare->value)->sole();

        expect($takenBack->amount->toDecimal())->toBe('592.00')
            ->and($case->exchange_share_breakdown['taken_back'])->toBe('592.00')
            ->and(exMoneyRows($case)['exchange_share_taken_back']['amount']['amount'])->toBe('592.00')
            // The original sale is undone for the two units: their profit is taken back as for a return.
            ->and($line->refresh()->returned_quantity)->toBe(2)
            ->and($profit->refresh()->reversals()->count())->toBe(1)
            ->and($wallet->refresh()->total->lessThan($originalProfit))->toBeTrue();

        // Once: nothing more is taken when it is looked at again.
        app(SettleExchangeShare::class)->replacementCameBack($case->id);

        expect($case->refresh()->charges()->where('kind', ReturnChargeKind::ExchangeShare->value)->count())->toBe(1);
    });

    it('takes back only what the units that came back earned', function () {
        websiteTestWallet($this->account, '0.00');
        $case = exDearerCase();
        $replacement = exShip($case, cod: '800.00');
        exHandOver($replacement);
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        exSendReplacementBack($replacement, 1);

        // One of two back: ৳592 credited, ৳296 still stands for the unit kept.
        $takenBack = $case->refresh()->charges()->where('kind', ReturnChargeKind::ExchangeShare->value)->sole();

        expect($takenBack->amount->toDecimal())->toBe('296.00')
            ->and($case->exchange_share_breakdown['taken_back'])->toBe('296.00');
    });

    it('gives a share that was charged back once every replacement unit is back', function () {
        $wallet = websiteTestWallet($this->account, '1000.00');
        // Banij pays ৳1,500 more at wholesale than the ৳800 more the customer paid: a ৳700-odd charge.
        $case = exDearerCase(wholesale: '2350.00');
        $replacement = exShip($case, cod: '800.00');
        exHandOver($replacement);
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::CHARGED);
        $afterCharge = $wallet->refresh()->total;

        exSendReplacementBack($replacement, 2);

        expect($case->refresh()->exchange_share_breakdown['given_back'] ?? null)->not->toBeNull()
            ->and($wallet->refresh()->total->greaterThan($afterCharge))->toBeTrue();
    });
});

describe('the Platform fee on an exchange (D140)', function () {
    /** @return list<string> what was taken and given back on the exchange, oldest first */
    function exPlatformFeeEntries(OrderReturn $case): array
    {
        return PlatformFeeEntry::query()->where('track', 'exchange:'.$case->public_id)->orderBy('id')->get()
            ->map(fn (PlatformFeeEntry $entry): string => "{$entry->type} {$entry->cause} {$entry->amount->toDecimal()} on {$entry->base_amount->toDecimal()}")
            ->all();
    }

    /** @return list<string> the exchange's own records on Admin → Finance → Platform fees, as "pending 8.00 at 1% on 800.00" */
    function exReported(OrderReturn $case): array
    {
        $records = feeReportPage(reader: testPlatformStaff(PlatformRole::SuperAdmin))['records']['data'];
        $own = array_filter($records, fn (array $row): bool => $row['id'] === $case->public_id || $row['cause'] === __('platform_fee.report.causes.exchanged'));

        return array_values(array_map(
            fn (array $row): string => $row['type'].' '.($row['given_back'] ? '-' : '').$row['amount']['amount']." at {$row['percent']}% on ".$row['products']['amount'],
            $own,
        ));
    }

    it('takes the difference\'s fee with the share, once, at the rate the first order was paid under', function () {
        websiteTestWallet($this->account, '0.00');
        $order = exPaidOrder();
        exPlatformFeeRate('9');
        $case = exDearerCase(['order' => $order]);
        exHandOver(exShip($case, cod: '800.00'));
        expect(exPlatformFeeEntries($case))->toBe([]);

        $share = app(SettleExchangeShare::class);
        $share->releaseDue(now()->addHours(25)->toImmutable());
        $share->releaseDue(now()->addHours(26)->toImmutable());

        $entry = PlatformFeeEntry::query()->where('track', 'exchange:'.$case->public_id)->sole();
        expect(exPlatformFeeEntries($case))->toBe(['collected exchanged 8.00 on 800.00'])
            ->and($entry->platform_fee_id)->toBe($order->platformFee->id)
            ->and($entry->percent)->toBe('1.00')
            ->and($entry->subject->is($case))->toBeTrue()
            ->and($entry->wallet_transaction_id)->toBe($case->refresh()->exchange_share_wallet_transaction_id);
    });

    it('follows a rate changed while the first order awaits payment, and fixes it for that order when it is settled first', function () {
        websiteTestWallet($this->account, '0.00');
        $order = exDeliveredOrder();
        $case = exDearerCase(['order' => $order]);
        $replacement = exShip($case, cod: '800.00');
        exHandOver($replacement);
        expect($case->refresh()->exchange_share_breakdown['platform_fee'])->toBe('8.00');

        exPlatformFeeRate('9');
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        // 9% of the ৳800 more, and the first order's sale is at 9% whatever is set after.
        exPlatformFeeRate('5');
        $calculator = app(StorefrontProfitCalculator::class);
        $order = Order::query()->findOrFail($order->id);

        expect(exPlatformFeeEntries($case))->toBe(['collected exchanged 72.00 on 800.00'])
            ->and($order->platformFee->percent)->toBe('9.00')
            ->and($calculator->totals($order, $calculator->lines($order))['platform_fee_percent'])->toBe('9.00');

        // And one unit back gives back half of what was taken, not of what is charged now.
        exSendReplacementBack($replacement, 1);
        expect(exPlatformFeeEntries($case))->toBe(['collected exchanged 72.00 on 800.00', 'refunded returned 36.00 on 400.00']);
    });

    it('stays settled the way it was when the first order is still unpaid as the Platform fee begins', function () {
        websiteTestWallet($this->account, '0.00');
        platformFeeNotYet();
        $case = exDearerCase();
        $replacement = exShip($case, cod: '800.00');
        exHandOver($replacement);
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());
        platformFeeBegins();

        // The COD fee's ৳592; one of two units back takes back half of it, and no Platform fee moves.
        exSendReplacementBack($replacement, 1);

        expect($case->refresh()->exchange_share_breakdown['taken_back'])->toBe('296.00')
            ->and(PlatformFeeEntry::query()->count())->toBe(0);
    });

    it('gives back its share when the replacement costs less', function () {
        websiteTestWallet($this->account, '500.00');
        $cheaper = exOtherProduct('2500.00');
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $cheaper->product->sku]]);
        exAdvance($case, ReturnStatus::InspectionApproved);
        exHandOver(exShip($case));
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect(exPlatformFeeEntries($case))->toBe(['refunded exchanged 2.00 on 200.00'])
            ->and(exMoneyRows($case)['exchange_platform_fee']['amount']['amount'])->toBe('2.00')
            ->and(exMoneyRows($case)['exchange_platform_fee']['direction'])->toBe('credit');
    });

    it('is at the first order\'s rate however many exchanges follow it', function () {
        websiteTestWallet($this->account, '0.00');
        $order = exPaidOrder();
        $fee = $order->platformFee;
        exPlatformFeeRate('9');
        $first = exDearerCase(['order' => $order]);
        $replacement = exShip($first, cod: '800.00');
        exHandOver($replacement);
        exReplacementArrived($replacement);
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        // One of those two, exchanged again for a dearer product.
        $dearest = exOtherProduct('3300.00', units: 0);
        exOwnsAt($dearest, 10, '1650.00');
        $second = exAsk($replacement->refresh(), 1, ['replacements' => [$replacement->items()->sole()->sku => $dearest->product->sku]]);
        exAdvance($second, ReturnStatus::InspectionApproved);
        exHandOver(exShip($second, cod: $second->exchange_customer_due->toDecimal()));
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        // 1%, on the first order's own record, though orders paid since are at 9%.
        expect(PlatformFeeEntry::query()->orderBy('id')->get()->map(fn (PlatformFeeEntry $entry): array => [$entry->track, $entry->percent, $entry->platform_fee_id])->all())->toBe([
            ['sale', '1.00', $fee->id],
            ['exchange:'.$first->public_id, '1.00', $fee->id],
            ['exchange:'.$second->public_id, '1.00', $fee->id],
        ]);
    });

    it('goes back with the units that come back, and no further', function (int $units, array $entries) {
        websiteTestWallet($this->account, '0.00');
        $case = exDearerCase();
        $replacement = exShip($case, cod: '800.00');
        exHandOver($replacement);
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        exSendReplacementBack($replacement, $units);
        app(SettleExchangeShare::class)->replacementCameBack($case->id);

        expect(exPlatformFeeEntries($case))->toBe($entries);
    })->with([
        'one of two' => [1, ['collected exchanged 8.00 on 800.00', 'refunded returned 4.00 on 400.00']],
        'both' => [2, ['collected exchanged 8.00 on 800.00', 'refunded returned 8.00 on 800.00']],
    ]);

    it('is still to come in the report at the rate it will be taken at, until the difference is settled', function () {
        websiteTestWallet($this->account, '0.00');
        $order = exDeliveredOrder();
        $case = exDearerCase(['order' => $order]);
        exHandOver(exShip($case, cod: '800.00'));
        $said = fn (): array => exReported($case);

        expect($said())->toBe(['pending 8.00 at 1% on 800.00']);

        // The first order still awaits payment, so its exchange follows a new rate with it.
        exPlatformFeeRate('9');
        expect($said())->toBe(['pending 72.00 at 9% on 800.00']);

        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());
        exPlatformFeeRate('5');

        expect($said())->toBe(['collected 72.00 at 9% on 800.00']);
    });

    it('is still to be given back in the report when the replacement costs less, then refunded', function () {
        websiteTestWallet($this->account, '500.00');
        $cheaper = exOtherProduct('2500.00');
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $cheaper->product->sku]]);
        exAdvance($case, ReturnStatus::InspectionApproved);
        exHandOver(exShip($case));

        expect(exReported($case))->toBe(['pending -2.00 at 1% on 200.00']);

        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect(exReported($case))->toBe(['refunded -2.00 at 1% on 200.00']);
    });

    it('is the first order\'s own COD fee on one paid before it, in Banij\'s revenue as far as the share still stands', function () {
        websiteTestWallet($this->account, '0.00');
        $order = exPaidBeforePlatformFee('2.50');
        $case = exDearerCase(['order' => $order]);
        $replacement = exShip($case, cod: '800.00');
        exHandOver($replacement);

        // Its own part, beside the fee of the first order's sale.
        $ofExchange = function () use ($order): string {
            $revenue = app(BanijRevenueMetrics::class)->pieces(DashboardFilters::fromRequest(HttpRequest::create('/admin')), null, null)['cod_fees'];

            return bcsub($revenue, PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole()->breakdown['cod_charge'], 2);
        };
        expect($ofExchange())->toBe('0.00');

        // 2.5% of the ৳800 the courier collected: ৳800 − ৳200 at wholesale − ৳20.
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());
        expect($case->refresh()->exchange_partner_share->toDecimal())->toBe('580.00')
            ->and($ofExchange())->toBe('20.00');

        exSendReplacementBack($replacement, 1);
        expect($ofExchange())->toBe('10.00');

        exSendReplacementBack($replacement, 1);
        expect($ofExchange())->toBe('0.00');
    });

    it('is part of what the Partner owes when the shop collected the difference itself', function () {
        websiteTestWallet($this->account, '500.00');
        $case = exDearerCase(['bearer' => ExchangeDeliveryBearer::Customer]);
        app(RecordExchangeCollection::class)->handle($this->finance, $case, 'The customer paid the shop in cash, receipt 4471.');
        exHandOver(exShip($case));
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect($case->refresh()->exchange_share_breakdown['banij_part'])->toBe('288.00')
            ->and(exPlatformFeeEntries($case))->toBe(['collected exchanged 8.00 on 800.00']);
    });

    it('is nothing on a swap for the same product, and nothing on an order paid before it', function () {
        websiteTestWallet($this->account, '0.00');
        $same = exAsk(exDeliveredOrder());
        exAdvance($same, ReturnStatus::InspectionApproved);
        exHandOver(exShip($same));

        // Paid before the Platform fee: 1% of the ৳800 the courier collected, as the COD fee.
        $old = exDearerCase(['order' => exPaidBeforePlatformFee()]);
        exHandOver(exShip($old, cod: '800.00'));
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect($old->refresh()->exchange_share_breakdown['cod_charge'])->toBe('8.00')
            ->and($old->exchange_partner_share->toDecimal())->toBe('592.00')
            ->and(exMoneyRows($old)->has('exchange_platform_fee'))->toBeFalse()
            ->and(PlatformFeeEntry::query()->where('track', 'like', 'exchange:%')->count())->toBe(0);
    });
});

describe('the Partner\'s share of an exchange (D35, amended 2027-01-16)', function () {
    it('is the owner\'s example: ৳800 more, ৳200 more at wholesale, all collected — ৳800 − ৳200 − the ৳8 Platform fee, 24 hours on', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $case = exDearerCase();
        $replacement = exShip($case, cod: '800.00');

        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00:00'));
        exHandOver($replacement);

        $case->refresh();
        expect($case->exchange_difference_state)->toBe('collected')
            ->and($case->exchange_collected_by)->toBe('courier')
            ->and($case->exchange_share_status)->toBe(SettleExchangeShare::HOLDING)
            ->and($case->exchange_partner_share->toDecimal())->toBe('592.00')
            ->and($case->exchange_share_breakdown['goods_difference'])->toBe('800.00')
            ->and($case->exchange_share_breakdown['extra_wholesale'])->toBe('200.00')
            ->and($case->exchange_share_breakdown['platform_fee'])->toBe('8.00')
            ->and($case->exchange_share_breakdown['cod_charge'])->toBe('0.00')
            ->and($case->exchange_share_breakdown['cod_shortfall'])->toBe('0.00')
            ->and(exMoneyRows($case)['exchange_partner_share']['note'])->toBe(__('cases.financials.share.holding'))
            ->and(exMoneyRows($case)['exchange_platform_fee']['amount']['amount'])->toBe('8.00')
            ->and(exMoneyRows($case)->has('exchange_cod_charge'))->toBeFalse()
            ->and(exMoneyRows($case)['exchange_extra_wholesale']['amount']['amount'])->toBe('200.00');

        $share = app(SettleExchangeShare::class);

        expect($share->releaseDue(CarbonImmutable::parse('2026-12-21 09:59:00')))->toBe(0)
            ->and($share->releaseDue(CarbonImmutable::parse('2026-12-21 10:00:00')))->toBe(1)
            // Once: the sweep finds nothing left to post.
            ->and($share->releaseDue(CarbonImmutable::parse('2026-12-21 11:00:00')))->toBe(0);

        expect($wallet->refresh()->total->toDecimal())->toBe('592.00')
            ->and($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::CREDITED)
            ->and($case->exchange_share_posted_at)->not->toBeNull()
            ->and(LedgerEntry::query()->where('type', LedgerTransactionType::SalesCredit->value)->count())->toBe(1)
            ->and(exMoneyRows($case)['exchange_partner_share']['note'])->toBe(__('cases.financials.share.credited'));
    });

    it('takes a ৳300 shortfall off the Partner when the courier collected only ৳500', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $replacement = exShip($case = exDearerCase(), cod: '800.00');

        exHandOver($replacement, collected: '500.00', reason: 'The customer paid only part of it at the door.');

        // ৳800 − ৳200 wholesale − 1% of the ৳500 the products came to − the ৳300 not collected.
        expect($case->refresh()->exchange_partner_share->toDecimal())->toBe('295.00')
            ->and($case->exchange_share_breakdown['collected'])->toBe('500.00')
            ->and($case->exchange_share_breakdown['platform_fee'])->toBe('5.00')
            ->and($case->exchange_share_breakdown['cod_shortfall'])->toBe('300.00')
            ->and(exMoneyRows($case)['exchange_cod_shortfall']['amount']['amount'])->toBe('300.00');

        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect($wallet->refresh()->total->toDecimal())->toBe('295.00');
    });

    it('keeps a delivery the customer paid Banij\'s, and takes the Platform fee on the products alone', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $case = exDearerCase(['bearer' => ExchangeDeliveryBearer::Customer]);

        expect($case->exchange_customer_due->toDecimal())->toBe('880.00');

        exHandOver(exShip($case, cod: '880.00'));
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        // ৳800 − ৳200 − 1% of the ৳800; the ৳80 delivery is Banij's and never in the fee.
        expect($case->refresh()->exchange_partner_share->toDecimal())->toBe('592.00')
            ->and($wallet->refresh()->total->toDecimal())->toBe('592.00');
    });

    it('settles a partly delivered replacement on what the customer kept', function () {
        websiteTestWallet($this->account, '0.00');
        $replacement = exShip($case = exDearerCase(), cod: '800.00');
        $line = $replacement->items()->sole();

        app(RecordDeliveryOutcome::class)->handle($this->manager, $replacement->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            returnStatus: ReturnProgress::Pending,
            keptQuantities: [$line->public_id => 1],
        ));

        // One unit kept: ৳400 more, ৳100 more at wholesale, 1% of the ৳400.
        expect($replacement->refresh()->delivery_status)->toBe(OrderDeliveryStatus::PartiallyDelivered)
            ->and($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::HOLDING)
            ->and($case->exchange_share_breakdown['partial'])->toBeTrue()
            ->and($case->exchange_share_breakdown['due'])->toBe('400.00')
            ->and($case->exchange_partner_share->toDecimal())->toBe('296.00');
    });

    it('holds the share of a replacement the courier says was partly kept, until staff record what was (D74)', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $replacement = exShip($case = exDearerCase(), cod: '800.00');

        app(AdvanceOrderDeliveryStatus::class)->handle($replacement->refresh(), OrderDeliveryStatus::PartiallyDelivered, null, 'The courier says so.');

        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::BLOCKED)
            ->and($case->exchange_share_reason)->toBe('kept_not_recorded')
            ->and(exMoneyRows($case)['exchange_partner_share']['note'])->toBe(__('cases.financials.share.blocked.kept_not_recorded'))
            ->and($wallet->refresh()->total->toDecimal())->toBe('0.00');

        app(RecordDeliveryOutcome::class)->handle($this->manager, $replacement->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            returnStatus: ReturnProgress::Pending,
            keptQuantities: [$replacement->items()->sole()->public_id => 1],
        ));

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::HOLDING);

        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect($case->refresh()->exchange_partner_share->toDecimal())->toBe('296.00')
            ->and($wallet->refresh()->total->toDecimal())->toBe('296.00');
    });

    /** As it was until 2026-12-16: credited on the whole replacement, whatever was kept. */
    function exPartlyKept(OrderReturn $case, bool $credited = true): Order
    {
        $replacement = exShip($case, cod: '800.00');
        app(AdvanceOrderDeliveryStatus::class)->handle($replacement->refresh(), OrderDeliveryStatus::PartiallyDelivered, null, 'The courier says so.');

        if ($credited) {
            (fn (OrderReturn $posted) => $this->post($posted))->call(app(SettleExchangeShare::class), OrderReturn::query()->with('businessAccount')->findOrFail($case->id));
        }

        return $replacement->refresh();
    }

    it('takes back what a share was credited before anybody counted the replacement (D74)', function (int $kept, string $left) {
        $wallet = websiteTestWallet($this->account, '0.00');
        $replacement = exPartlyKept($case = exDearerCase());
        expect($wallet->refresh()->total->toDecimal())->toBe('592.00');

        expect(app(PaidBeforeCount::class)->for($replacement->refresh())->toDecimal())->toBe('592.00');

        $count = fn () => app(RecordDeliveryOutcome::class)->handle($this->manager, $replacement->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            deliveryChargeCollected: $kept === 0 ? Money::zero(Currency::BDT) : null,
            returnStatus: ReturnProgress::Pending,
            responsibility: ChargeResponsibility::Banij,
            keptQuantities: [$replacement->items()->sole()->public_id => $kept],
        ));
        $count();
        $count();

        expect($wallet->refresh()->total->toDecimal())->toBe($left)
            ->and(app(PaidBeforeCount::class)->for($replacement->refresh())?->toDecimal() ?? '0.00')->toBe($left)
            ->and(exMoneyRows($case->refresh())['exchange_share_taken_back']['note'])->toBe(__('cases.financials.share.taken_back'));
    })->with(['one kept' => [1, '296.00'], 'none kept' => [0, '0.00']]);

    it('takes nothing from a credited share while the parcel is received and nobody has counted', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $replacement = exPartlyKept(exDearerCase());

        // Saved without what was kept, as its parcel arriving confirms again.
        app(RecordDeliveryOutcome::class)->handle($this->manager, $replacement, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            returnStatus: ReturnProgress::Confirmed,
            responsibility: ChargeResponsibility::Banij,
        ));

        expect($wallet->refresh()->total->toDecimal())->toBe('592.00')
            ->and(OrderDeliveryOutcome::awaitsCount($replacement->refresh()))->toBeTrue();
    });

    it('charges the loss a late count finds, as if it had been counted in time (D74)', function (bool $credited) {
        $wallet = websiteTestWallet($this->account, '2000.00');
        $replacement = exPartlyKept(exDearerCase(), $credited);

        // ৳800 more was due and ৳100 paid: ৳800 − ৳200 wholesale − ৳1 Platform fee − ৳700.
        app(RecordDeliveryOutcome::class)->handle($this->manager, $replacement, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            collectedCod: Money::fromDecimal('100.00', Currency::BDT),
            adjustmentReason: 'They would not pay the rest.',
            keptQuantities: [$replacement->items()->sole()->public_id => 2],
        ));
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        expect($wallet->refresh()->total->toDecimal())->toBe('1899.00');
    })->with(['credited before the count' => true, 'counted in time' => false]);

    it('asks for the delivery the customer was to pay when nothing of a replacement was kept (D74)', function () {
        websiteTestWallet($this->account, '500.00');
        $replacement = exPartlyKept($case = exDearerCase(['bearer' => ExchangeDeliveryBearer::Customer]), credited: false);

        expect(app(OrderDeliveryPanel::class)->for($replacement)['original_delivery']['amount'])->toBe('80.00');

        $outcome = app(RecordDeliveryOutcome::class)->handle($this->manager, $replacement, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            deliveryChargeCollected: Money::fromDecimal('50.00', Currency::BDT),
            returnStatus: ReturnProgress::Pending,
            responsibility: ChargeResponsibility::Banij,
            keptQuantities: [$replacement->items()->sole()->public_id => 0],
        ));

        expect($outcome->delivery_charge_collected->toDecimal())->toBe('50.00')
            ->and(OrderDeliveryCharge::query()->where('order_id', $replacement->id)->sole()->amount->toDecimal())->toBe('30.00')
            ->and($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::NONE);
    });

    it('shows the Partner no figure of a share that waits for the count (D74)', function () {
        websiteTestWallet($this->account, '0.00');
        exPartlyKept($case = exDearerCase(), credited: false);

        $rows = collect(app(CaseFinancials::class)->forReturn($case->refresh())['summary'])->keyBy('key');

        expect($rows['exchange_partner_share']['amount'])->toBeNull()
            ->and($rows['exchange_partner_share']['note'])->toBe(__('cases.financials.share.blocked.kept_not_recorded'))
            ->and($rows->has('exchange_platform_fee'))->toBeFalse()
            ->and($rows->has('exchange_cod_charge'))->toBeFalse()
            ->and($rows->has('exchange_extra_wholesale'))->toBeFalse();
    });

    it('credits an online payment\'s share less the gateway fee the Partner covers, beside the Platform fee at the original order\'s rate', function () {
        exGatewayOn();
        $wallet = websiteTestWallet($this->account, '0.00');
        $case = exDearerCase(['payment' => ExchangePaymentMethod::Online]);
        [, $payment] = app(OpenExchangePayment::class)->handle($case);
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now()])->save();
        app(MarkExchangePaid::class)->handle($payment->refresh());

        exHandOver(exShip($case));
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        // ৳800 − ৳200 − 3% of the ৳800 paid through Banij's gateway − the 1% the
        // original order was placed under, however its difference is paid.
        expect($case->refresh()->exchange_collected_by)->toBe('gateway')
            ->and($case->exchange_share_breakdown['platform_fee'])->toBe('8.00')
            ->and($case->exchange_share_breakdown['cod_charge'])->toBe('0.00')
            ->and($case->exchange_share_breakdown['gateway_fee'])->toBe('24.00')
            ->and($case->exchange_partner_share->toDecimal())->toBe('568.00')
            ->and($wallet->refresh()->total->toDecimal())->toBe('568.00');
    });

    it('charges a share below zero to the Partner\'s wallet, with its reason, once', function () {
        $wallet = websiteTestWallet($this->account, '500.00');
        $cheaper = exOtherProduct('2500.00');
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $cheaper->product->sku]]);
        exAdvance($case, ReturnStatus::InspectionApproved);

        exHandOver(exShip($case));

        // ৳200 less for the goods, the same wholesale: the Partner gives back ৳200,
        // less the ৳2 of Platform fee that is no longer due on it.
        expect($case->refresh()->exchange_partner_share->toDecimal())->toBe('-198.00')
            ->and(exMoneyRows($case)['exchange_partner_share']['note'])->toBe(__('cases.financials.share.holding_charge'));

        $share = app(SettleExchangeShare::class);
        expect($share->releaseDue(now()->addHours(25)->toImmutable()))->toBe(1)
            ->and($share->releaseDue(now()->addHours(26)->toImmutable()))->toBe(0);

        $charge = $case->charges()->where('kind', ReturnChargeKind::ExchangeShare->value)->sole();
        $entry = LedgerEntry::query()->where('type', LedgerTransactionType::ExchangeShareDebit->value)->sole();

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::CHARGED)
            ->and($charge->status)->toBe(ReturnChargeStatus::Posted)
            ->and($charge->amount->toDecimal())->toBe('198.00')
            ->and($charge->reason)->toBe(__('cases.exchange_share.charge_reason', ['reference' => $case->reference]))
            ->and($entry->wallet_transaction_id)->toBe($case->exchange_share_wallet_transaction_id)
            ->and($wallet->refresh()->total->toDecimal())->toBe('302.00')
            ->and(exMoneyRows($case)['exchange_partner_share']['note'])->toBe(__('cases.financials.share.charged'));
    });

    it('records a share below zero as owed when the wallet cannot cover it, and collects it later, not every minute', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $cheaper = exOtherProduct('2500.00');
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $cheaper->product->sku]]);
        exAdvance($case, ReturnStatus::InspectionApproved);
        exHandOver(exShip($case));

        $share = app(SettleExchangeShare::class);
        $share->releaseDue(now()->addHours(25)->toImmutable());

        $charge = $case->charges()->where('kind', ReturnChargeKind::ExchangeShare->value)->sole();

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::OWED)
            ->and($case->exchange_share_posted_at)->not->toBeNull()
            ->and($charge->status)->toBe(ReturnChargeStatus::Outstanding)
            ->and(exMoneyRows($case)['exchange_partner_share']['note'])->toBe(__('cases.financials.share.owed'));

        // The sweep leaves it to the owed-charge collector: nothing is tried again here.
        expect($share->releaseDue(now()->addHours(30)->toImmutable()))->toBe(0)
            ->and($case->charges()->count())->toBe(1);

        websiteTestWallet($this->account, '500.00');
        app(RecoverOutstandingCharges::class)->handle($this->account->id);

        expect($charge->refresh()->status)->toBe(ReturnChargeStatus::Settled)
            ->and($wallet->refresh()->total->toDecimal())->toBe('302.00')
            ->and(exMoneyRows($case)['exchange_partner_share']['note'])->toBe(__('cases.financials.share.owed_collected'));
    });

    it('credits nothing for a replacement sent back after it was delivered', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $replacement = exShip($case = exDearerCase(), cod: '800.00');
        exHandOver($replacement);

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::HOLDING);

        app(AdvanceOrderDeliveryStatus::class)->handle($replacement->refresh(), OrderDeliveryStatus::ReturnRequested, $this->manager, 'The customer sent it back.');

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::BLOCKED)
            ->and($case->exchange_share_reason)->toBe('delivery_reversed')
            ->and(app(SettleExchangeShare::class)->releaseDue(now()->addDays(3)->toImmutable()))->toBe(0)
            ->and($case->refresh()->exchange_share_posted_at)->toBeNull()
            ->and($wallet->refresh()->total->toDecimal())->toBe('0.00')
            ->and(exMoneyRows($case)['exchange_partner_share']['note'])->toBe(__('cases.financials.share.blocked.delivery_reversed'));
    });

    it('holds a share whose wholesale cost cannot be proven for review, visibly, and posts nothing', function () {
        $wallet = websiteTestWallet($this->account, '0.00');
        $dearer = exOtherProduct('3000.00', units: 0);
        // Units on the shelf with no purchase behind them: their cost is not known.
        app(PartnerStock::class)->receive($this->account, $dearer->product_id, null, 10);
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $dearer->product->sku]]);
        exAdvance($case, ReturnStatus::InspectionApproved);

        exHandOver(exShip($case, cod: '800.00'));
        app(SettleExchangeShare::class)->releaseDue(now()->addDays(2)->toImmutable());

        expect($case->refresh()->exchange_share_status)->toBe(SettleExchangeShare::REVIEW)
            ->and($case->exchange_share_reason)->not->toBeNull()
            ->and($case->exchange_partner_share)->toBeNull()
            ->and($case->exchange_share_posted_at)->toBeNull()
            ->and(AuditLog::query()->where('action', 'order_return.exchange_share_review')->count())->toBe(1)
            ->and(exMoneyRows($case)['exchange_partner_share']['amount'])->toBeNull()
            ->and(exMoneyRows($case)['exchange_partner_share']['note'])->toBe(__('cases.financials.share.review'))
            ->and($wallet->refresh()->total->toDecimal())->toBe('0.00');
    });

    it('charges the Partner Banij\'s part when the shop collected the difference itself, and asks the courier for nothing', function () {
        $wallet = websiteTestWallet($this->account, '500.00');
        $case = exDearerCase(['bearer' => ExchangeDeliveryBearer::Customer]);

        app(RecordExchangeCollection::class)->handle($this->finance, $case, 'The customer paid the shop in cash, receipt 4471.');

        expect($case->refresh()->exchange_collected_by)->toBe('shop');

        // Booked: the courier is not told to collect it again.
        $replacement = $case->exchangeOrder->refresh();
        foreach ([OrderFulfillmentStatus::SourceAllocationPending, OrderFulfillmentStatus::Processing] as $step) {
            $replacement->forceFill(['fulfillment_status' => $step])->save();
        }

        $parcel = app(CreateShipmentFromAllocations::class)->handle($replacement, CourierProviderCode::Manual, Money::fromDecimal('80.00', Currency::BDT), [['weight' => '1.000']], $this->manager);

        expect($parcel->cod_amount?->isPositive())->not->toBeTrue()
            ->and(fn () => app(CreateShipmentFromAllocations::class)->handle($replacement->refresh(), CourierProviderCode::Manual, Money::fromDecimal('80.00', Currency::BDT), [['weight' => '1.000']], $this->manager, codAmount: Money::fromDecimal('880.00', Currency::BDT)))
            ->toThrow(CourierBookingRefused::class);

        foreach ([OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery] as $step) {
            $replacement->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'On its way, by the test.'), OrderStatusChangeSource::Staff);
        }

        exHandOver($replacement);
        app(SettleExchangeShare::class)->releaseDue(now()->addHours(25)->toImmutable());

        // Banij had none of the ৳880: it is owed its ৳200 wholesale, the ৳80 delivery
        // the customer paid and the ৳8 Platform fee on the ৳800.
        expect($case->refresh()->exchange_partner_share->toDecimal())->toBe('-288.00')
            ->and($case->exchange_share_breakdown['banij_part'])->toBe('288.00')
            ->and($case->exchange_share_breakdown['platform_fee'])->toBe('8.00')
            ->and($case->exchange_share_breakdown['cod_charge'])->toBe('0.00')
            ->and($case->exchange_share_status)->toBe(SettleExchangeShare::CHARGED)
            ->and($wallet->refresh()->total->toDecimal())->toBe('212.00')
            ->and(exMoneyRows($case)['exchange_banij_part']['amount']['amount'])->toBe('288.00');
    });
});

describe('a replacement that is not the same product', function () {
    it('is priced by the server: a dearer one leaves an amount to collect, shown before and recorded once', function () {
        $dearer = exOtherProduct('3000.00');
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $dearer->product->sku]]);

        // 2 × ৳3,000 against 2 × ৳2,600 of goods coming back.
        expect($case->exchange_additional_due->toDecimal())->toBe('800.00')
            ->and($case->exchange_refund_due->toDecimal())->toBe('0.00')
            ->and($case->exchange_difference_state)->toBe('collection_pending');

        $line = $case->exchangeOrder->items()->sole();

        expect($line->product_id)->toBe($dearer->product_id)
            ->and($line->unit_price->toDecimal())->toBe('3000.00')
            ->and($line->discount->toDecimal())->toBe('5200.00')
            ->and($line->line_total->toDecimal())->toBe('800.00');
    });

    it('is a refund of the difference when it is cheaper, through the existing refund machinery', function () {
        $cheaper = exOtherProduct('2000.00');
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $cheaper->product->sku]]);

        // 2 × ৳2,000 against 2 × ৳2,600 coming back: ৳1,200 owed to the customer.
        expect($case->exchange_refund_due->toDecimal())->toBe('1200.00')
            ->and($case->exchange_additional_due->toDecimal())->toBe('0.00')
            ->and($case->exchange_difference_state)->toBe('refund_due');

        exAdvance($case, ReturnStatus::InspectionApproved);
        app(StartReturnSettlement::class)->handle($this->finance, $case);

        // Cash on delivery: no gateway can send it, so it waits for a person — for exactly the difference.
        expect($case->refresh()->refund_amount->toDecimal())->toBe('1200.00')
            ->and($case->refund_state)->toBe(ReturnRefundState::ManualReview)
            ->and($case->items()->sole()->refund_amount)->toBeNull();
    });

    it('refuses a product the shop does not sell', function () {
        $unlisted = exOtherProduct('2000.00', units: 0);
        $unlisted->forceFill(['status' => WebsiteProductStatus::Unpublished])->save();

        expect(fn () => exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $unlisted->product->sku]]))
            ->toThrow(ReturnRefused::class)
            ->and(fn () => exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => 'NOT-A-SKU']]))
            ->toThrow(ReturnRefused::class);
    });

    it('records the collection of a dearer replacement once, with the reason, and only for finance', function () {
        $dearer = exOtherProduct('3000.00');
        $case = exAsk(exDeliveredOrder(), options: ['replacements' => [test()->selection->product->sku => $dearer->product->sku]]);

        expect(fn () => app(RecordExchangeCollection::class)->handle($this->manager, $case, 'Collected on delivery, receipt 4471.'))
            ->toThrow(AuthorizationException::class);

        app(RecordExchangeCollection::class)->handle($this->finance, $case, 'Collected on delivery, receipt 4471.');
        app(RecordExchangeCollection::class)->handle($this->finance, $case, 'Collected on delivery, receipt 4471.');

        expect($case->refresh()->exchange_difference_state)->toBe('collected')
            ->and($case->exchange_collected_by)->toBe('shop')
            ->and(fn () => app(RecordExchangeCollection::class)->handle($this->finance, exAsk(exDeliveredOrder()), 'Collected on delivery.'))
            ->toThrow(ReturnRefused::class);
    });
});

describe('who sees an exchange', function () {
    it('shows a Partner their own and no other Partner\'s exchange orders', function () {
        $case = exAsk(exDeliveredOrder());
        $other = websiteTestAccount();

        expect($this->account->owner->can('view', $case->exchangeOrder))->toBeTrue()
            ->and($other->owner->can('view', $case->exchangeOrder))->toBeFalse()
            ->and($other->owner->can('view', $case))->toBeFalse();
    });

    it('is staff\'s to open on a Partner\'s behalf with the exchange.create right', function () {
        $outsider = testPlatformStaff(PlatformRole::FinanceManager);

        expect(fn () => exAsk(exDeliveredOrder(), options: [
            'source' => OrderStatusChangeSource::Staff, 'initiator' => ReturnInitiator::Staff, 'actor' => $outsider,
        ]))->toThrow(AuthorizationException::class);

        $case = exAsk(exDeliveredOrder(), options: [
            'source' => OrderStatusChangeSource::Staff, 'initiator' => ReturnInitiator::Staff, 'responsible' => ReturnParty::Banij, 'actor' => $this->manager,
        ]);

        expect($case->initiated_by_type)->toBe(ReturnInitiator::Staff)
            ->and($case->responsible_party)->toBe(ReturnParty::Banij);
    });
});

/*
 * The Return, Exchange & Damage workflow spec (v0.1) checked against D35:
 * the gaps and bugs it turned up, each fixed here.
 */
describe('the workflow spec, checked', function () {
    it('lets staff holding only exchange.review approve an exchange, and not a return', function () {
        $reviewer = caseTestStaffWith(['exchange.view', 'exchange.review']);
        $case = exAsk(exDeliveredOrder());

        app(DecideOrderReturn::class)->approve($reviewer, $case, [], 'The goods are as described.');

        expect($case->refresh()->status)->toBe(ReturnStatus::WaitingForParcel);
    });

    it('approves an exchange whole or not at all: its replacement is a frozen order of what was asked for', function () {
        $case = exAsk(exDeliveredOrder(), 2);
        $line = $case->items()->sole();

        expect(fn () => app(DecideOrderReturn::class)->approve($this->manager, $case, [$line->public_id => 1], 'Only one fits.'))
            ->toThrow(ReturnRefused::class);

        expect($case->refresh()->status)->toBe(ReturnStatus::Requested);
    });

    it('writes no audit entry for a responsibility that did not change', function () {
        $case = exAsk(exDeliveredOrder());
        exAdvance($case, ReturnStatus::WaitingForParcel);
        $before = AuditLog::query()->where('action', 'order_return.responsibility_changed')->count();

        app(ChangeReturnResponsibility::class)->handle($this->manager, $case->refresh(), ReturnParty::Partner, 'It stays with the Partner.');

        expect(AuditLog::query()->where('action', 'order_return.responsibility_changed')->count())->toBe($before);
    });

    it('prices the exchange delivery by the zone the order went to, not the older rules', function () {
        $order = exDeliveredOrder();
        exSpecZone($order, DeliveryArea::InsideDhaka);
        FeeRule::create(['fee_type' => DeliveryArea::InsideDhaka->feeType()->value, 'currency_code' => 'BDT', 'amount' => Money::fromDecimal('120.00'), 'effective_from' => now()->subDay()]);

        $case = exAsk($order->refresh());

        expect($case->exchange_delivery_charge->toDecimal())->toBe('120.00');
    });

    it('refuses an exchange whose zone has no delivery charge, rather than charging nothing', function () {
        $order = exDeliveredOrder();
        exSpecZone($order, DeliveryArea::SubDhaka);

        expect(fn () => exAsk($order->refresh()))->toThrow(ReturnRefused::class, 'area has not been set up');
    });

    it('sends the refund of a return paid through the Partner\'s own gateway to a person, instead of failing settlement', function () {
        $order = exDeliveredOrder();

        [$case] = app(RequestOrderReturn::class)->handle($order, new ReturnSubmission(
            reason: ReturnReason::NotAsDescribed,
            lines: [['sku' => $order->items()->sole()->sku, 'quantity' => 1]],
            caseType: ReturnCaseType::Return,
        ), OrderStatusChangeSource::Account);
        exAdvance($case, ReturnStatus::InspectionApproved);

        // Paid online, through the Partner's own gateway (D36): Banij was never paid.
        $case = $case->refresh()->load(['items.orderItem', 'order.payment']);
        $case->order->payment->forceFill([
            'gateway' => 'sslcommerz',
            'gateway_ownership' => GatewayOwnership::Partner,
            'status' => PaymentStatus::Paid,
        ]);
        $started = false;

        app(RefundOrderReturn::class)->openFor($this->finance, $case, $started);

        expect($case->refresh()->refund_state)->toBe(ReturnRefundState::ManualReview)
            ->and($case->refund_note)->toBe('returns.refund_notes.partner_owned')
            ->and($case->refund_request_id)->toBeNull();
    });

    it('shows the original Exchange requested until its replacement is delivered, then Exchanged', function () {
        websiteTestWallet($this->account, '500.00');
        $order = exDeliveredOrder();
        $case = exAsk($order);

        expect($order->refresh()->stage)->toBe(OrderStage::ExchangeRequested);

        exAdvance($case, ReturnStatus::InspectionApproved);
        app(StartReturnSettlement::class)->handle($this->finance, $case->refresh());

        // The case is settled, but the replacement has not reached the customer.
        expect($case->refresh()->status)->toBe(ReturnStatus::Completed)
            ->and($order->refresh()->stage)->toBe(OrderStage::ExchangeRequested);

        $replacement = $case->exchangeOrder->refresh();

        foreach ([OrderStatus::Processing, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::Shipped, OrderStatus::Delivered] as $status) {
            if ($replacement->refresh()->canTransitionTo($status)) {
                $replacement->moveTo($status, new StatusChange(reason: 'Moved by the test.'), OrderStatusChangeSource::System);
            }
        }

        expect($replacement->refresh()->stage)->toBe(OrderStage::Delivered)
            ->and($order->refresh()->stage)->toBe(OrderStage::Exchanged);
    });

    it('completes the exchange when the courier called its replacement partly delivered and the customer kept all of it (D74)', function () {
        websiteTestWallet($this->account, '0.00');
        $replacement = exPartlyKept($case = exDearerCase(), credited: false);
        $order = $case->order()->firstOrFail();
        exAdvance($case->refresh(), ReturnStatus::InspectionApproved);
        app(StartReturnSettlement::class)->handle($this->finance, $case->refresh());
        expect($case->refresh()->status)->toBe(ReturnStatus::Completed)
            ->and($order->refresh()->stage)->toBe(OrderStage::ExchangeRequested);

        app(RecordDeliveryOutcome::class)->handle($this->manager, $replacement->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            keptQuantities: [$replacement->items()->sole()->public_id => 2],
        ));

        expect($replacement->refresh()->stage)->toBe(OrderStage::Delivered)
            ->and($order->refresh()->stage)->toBe(OrderStage::Exchanged);
    });

    it('lists the order\'s cases on the admin order page, and lets staff open one there as Banij\'s', function () {
        $order = exDeliveredOrder();
        $existing = exAsk($order);

        $this->actingAs($this->manager)
            ->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cases.0.reference', $existing->reference)
                ->where('cases.0.exchange_number', $existing->exchange_number)
                ->where('cases.0.exchange_order.reference', $existing->refresh()->exchangeOrder->reference)
                ->where('cases.0.url', route('admin.cases.returns.show', $existing->public_id))
                ->where('open_case_url', route('admin.orders.cases.create', $order->public_id)));

        $this->actingAs($this->manager)
            ->get(route('admin.orders.cases.create', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('cases/create')
                ->where('urls.store', route('admin.orders.cases.store', $order->public_id))
                ->has('staff.parties', 2));

        $this->actingAs($this->manager)
            ->post(route('admin.orders.cases.store', $order->public_id), [
                'type' => 'return',
                'reason' => ReturnReason::NotAsDescribed->value,
                'lines' => [$order->items()->sole()->sku => 1],
                'on_behalf_of' => 'banij',
                'responsible' => 'banij',
                'confirmed' => '1',
                'idempotency_key' => 'staff-open-1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $opened = OrderReturn::query()->where('order_id', $order->id)->where('case_type', 'return')->sole();

        expect($opened->initiated_by_type)->toBe(ReturnInitiator::Staff)
            ->and($opened->responsible_party)->toBe(ReturnParty::Banij);
    });

    it('refuses a Partner key too long to store, instead of failing the insert', function () {
        $order = exDeliveredOrder();

        $this->actingAs($this->account->owner)
            ->post(route('cases.store', $order->public_id), [
                'type' => 'return',
                'reason' => ReturnReason::NotAsDescribed->value,
                'lines' => [$order->items()->sole()->sku => 1],
                'confirmed' => '1',
                'idempotency_key' => str_repeat('k', 57),
            ])
            ->assertSessionHasErrors('idempotency_key');
    });
});

describe('the replacement\'s delivery, for an order placed before zones were kept', function () {
    beforeEach(function () {
        $this->older = exDeliveredOrder();
        exBeforeZones($this->older, 'Barisal');
    });

    it('is priced at the zone of the district its address names, in an older spelling too', function () {
        $place = deliveryTestLocation();
        $district = BdLocation::create([
            'type' => BdLocationType::District,
            'parent_id' => $place->parent_id,
            'source_id' => 'ex-barishal',
            'source_parent_id' => $place->source_parent_id,
            'name_en' => 'Barishal',
            'name_bn' => 'বরিশাল',
            'is_active' => true,
        ]);
        AddressDistrict::create([
            'district_id' => $district->id,
            'name_en' => 'Barishal',
            'name_bn' => 'বরিশাল',
            'aliases' => ['Barisal'],
            'zone' => DeliveryArea::InsideDhaka->value,
            'is_active' => true,
        ]);
        websiteTestFee(FeeType::CustomerDeliveryInsideDhaka, 6000);

        $estimate = app(CaseEstimate::class)->for($this->older, ReturnCaseType::Exchange, [test()->selection->product->sku => 1]);

        // ৳60 for that zone, not the ৳80 the older weight rules would give.
        expect($estimate['exchange_delivery']['amount'])->toBe('60.00')
            ->and($estimate['estimated_total']['amount'])->toBe(Money::fromDecimal($estimate['return_charge']['amount'], Currency::BDT)->plus(Money::fromDecimal('60.00', Currency::BDT))->toDecimal());
    });

    it('is what the original delivery cost when no rate applies, never ৳0', function () {
        // Delivery is priced by zone now: the older weight rules come to nothing.
        DeliveryChargeRule::query()->update(['is_active' => false]);

        $estimate = app(CaseEstimate::class)->for($this->older, ReturnCaseType::Exchange, [test()->selection->product->sku => 1]);

        expect($this->older->delivery->isPositive())->toBeTrue()
            ->and($estimate['exchange_delivery']['amount'])->toBe($this->older->delivery->toDecimal());
    });
});

describe('the fee in an exchange estimate', function () {
    it('is the Platform fee on the price difference at the original order\'s rate, however the difference is paid', function () {
        $dearer = exOtherProduct('3000.00');
        $order = exPaidOrder();
        exPlatformFeeRate('9');
        $sku = test()->selection->product->sku;

        // ৳800 more; the ৳80 delivery the customer pays is not in it. 1% of ৳800 is ৳8.
        foreach (ExchangePaymentMethod::cases() as $method) {
            $estimate = app(CaseEstimate::class)->for($order, ReturnCaseType::Exchange, [$sku => 2], [$sku => $dearer->product->sku], ExchangeDeliveryBearer::Customer, $method);

            expect($estimate['platform_fee']['amount'])->toBe('8.00', $method->value)
                ->and($estimate['platform_fee_percent'])->toBe('1')
                ->and($estimate['cod_fee'])->toBeNull()
                // The ৳40 return charge and the fee.
                ->and($estimate['return_charge']['amount'])->toBe('40.00')
                ->and($estimate['estimated_total']['amount'])->toBe('48.00');
        }

        // The same product in another size: no difference, so no fee.
        $same = app(CaseEstimate::class)->for($order, ReturnCaseType::Exchange, [$sku => 2]);
        expect($same['platform_fee'])->toBeNull();

        // An order still awaiting payment is at the rate in force: 9% of the ৳800.
        $unpaid = app(CaseEstimate::class)->for(exDeliveredOrder(), ReturnCaseType::Exchange, [$sku => 2], [$sku => $dearer->product->sku]);
        expect($unpaid['platform_fee']['amount'])->toBe('72.00')
            ->and($unpaid['platform_fee_percent'])->toBe('9');
    });

    it('is the order\'s own COD fee on one paid before the Platform fee: on what the courier collects, and none online', function () {
        $dearer = exOtherProduct('3000.00');
        $order = exPaidBeforePlatformFee('2.50');
        $sku = test()->selection->product->sku;
        $replace = [$sku => $dearer->product->sku];

        // ৳800 more and the ৳80 delivery the customer pays: ৳880 collected, 2.5% of it is ৳22.
        $cod = app(CaseEstimate::class)->for($order, ReturnCaseType::Exchange, [$sku => 2], $replace, ExchangeDeliveryBearer::Customer, ExchangePaymentMethod::Cod);

        expect($cod['customer_pays']['amount'])->toBe('880.00')
            ->and($cod['cod_fee']['amount'])->toBe('22.00')
            ->and($cod['cod_fee_percent'])->toBe('2.50')
            ->and($cod['platform_fee'])->toBeNull()
            ->and($cod['estimated_total']['amount'])->toBe(Money::fromDecimal($cod['return_charge']['amount'], Currency::BDT)->plus(Money::fromDecimal('22.00', Currency::BDT))->toDecimal());

        $online = app(CaseEstimate::class)->for($order, ReturnCaseType::Exchange, [$sku => 2], $replace, ExchangeDeliveryBearer::Customer, ExchangePaymentMethod::Online);

        expect($online['cod_fee'])->toBeNull()
            ->and($online['estimated_total']['amount'])->toBe($online['return_charge']['amount']);
    });
});

describe('paying for an exchange online, when Banij can take it', function () {
    it('offers online only while a gateway can take the payment, and refuses it otherwise', function () {
        $order = exDeliveredOrder();

        $this->actingAs($this->manager)
            ->get(route('admin.orders.cases.create', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->has('exchange_payments', 1)->where('exchange_payments.0.value', 'cod'));

        $this->actingAs($this->manager)
            ->post(route('admin.orders.cases.store', $order->public_id), [
                'type' => 'exchange',
                'reason' => ReturnReason::NotAsDescribed->value,
                'lines' => [$order->items()->sole()->sku => 1],
                'exchange_payment' => 'online',
                'on_behalf_of' => 'partner',
                'responsible' => 'partner',
                'confirmed' => '1',
            ])
            ->assertSessionHasErrors('exchange_payment');

        exGatewayOn();

        $this->actingAs($this->manager)
            ->get(route('admin.orders.cases.create', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->has('exchange_payments', 2));
    });
});

describe('the estimate of a cheaper replacement', function () {
    it('shows the price difference as priced, and what the customer gets back once a delivery they pay is taken off', function () {
        $cheaper = exOtherProduct('2000.00');
        $sku = test()->selection->product->sku;

        $estimate = app(CaseEstimate::class)->for(exDeliveredOrder(), ReturnCaseType::Exchange, [$sku => 2], [$sku => $cheaper->product->sku], ExchangeDeliveryBearer::Customer);

        // 2 × ৳2,000 against 2 × ৳2,600: ৳1,200 back, less the ৳80 delivery the customer pays.
        expect($estimate['exchange']['price_refund']['amount'])->toBe('1200.00')
            ->and($estimate['exchange']['refund_due']['amount'])->toBe('1120.00')
            ->and($estimate['customer_pays']['amount'])->toBe('0.00')
            // 1% of the ৳1,200 comes back to the Partner: the ৳40 return charge less ৳12.
            ->and($estimate['platform_fee']['amount'])->toBe('-12.00')
            ->and($estimate['estimated_total']['amount'])->toBe('28.00');
    });
});

/** An order as it was saved before zones were kept: no zone, its district named in text. */
function exBeforeZones(Order $order, string $district): void
{
    DB::statement('ALTER TABLE orders DISABLE TRIGGER USER');
    DB::table('orders')->where('id', $order->id)->update([
        'delivery_area' => null,
        'delivery_district_id' => null,
        'delivery_fee_rule_id' => null,
        'shipping_address' => json_encode(['line1' => 'Band Road', 'district' => $district, 'country' => 'BD']),
    ]);
    DB::statement('ALTER TABLE orders ENABLE TRIGGER USER');
    $order->refresh();
}

/** Put an order in a delivery zone, past the snapshot's own lock. */
function exSpecZone(Order $order, DeliveryArea $zone): void
{
    DB::statement('ALTER TABLE orders DISABLE TRIGGER USER');
    DB::table('orders')->where('id', $order->id)->update(['delivery_area' => $zone->value]);
    DB::statement('ALTER TABLE orders ENABLE TRIGGER USER');
}
