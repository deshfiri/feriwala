<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\VerificationCodes;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Courier\Actions\EndCourierBooking;
use App\Domain\Inventory\Actions\ReleaseExpiredReservations;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Actions\AdvanceOrderCourierStatus;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\AdvanceStoreOrder;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\ConfirmCodOrder;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\DecideOrderReturn;
use App\Domain\Order\Actions\ExpireUnconfirmedCodOrders;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\InitiateOrderPayment;
use App\Domain\Order\Actions\MarkPartnerStockSold;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReceiveReturnedItems;
use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Actions\RequestOrderReturn;
use App\Domain\Order\Actions\SendCodConfirmationCode;
use App\Domain\Order\Actions\SendOrderPaymentLink;
use App\Domain\Order\Actions\TakeOrderStep;
use App\Domain\Order\Data\ReturnedLine;
use App\Domain\Order\Data\ReturnSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnDisposition;
use App\Domain\Order\Enums\ReturnReason;
use App\Domain\Order\Enums\StoreOrderAction;
use App\Domain\Order\Exceptions\AllocationRefused;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Queries\CodConfirmationState;
use App\Domain\Order\Queries\WebsiteOrderPayload;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Http\Resources\Mobile\Websites\WebsiteOrderDetailResource;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The Store Order workflow (D34): one named action per step, in one fixed order;
 * stock held until dispatch and consumed there once; cancellation and returns
 * with their own stock rules; and every Partner kept to their own orders.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    websiteTestFee(FeeType::WebsiteDelivery, 0);

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
    Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']));

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['name' => 'Alpha shop']);
    $this->selection = storeOrderSelection($this->website);
    $this->stock = websiteTestOwnsSelection($this->selection, 20);

    $this->staff = testPlatformStaff(PlatformRole::OrderManager);
    $this->staff->assignRole(PlatformRole::InventoryManager->value);
});

function storeOrderSelection(Website $website): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);
}

/**
 * A Store Order for two units, placed the way the storefront places one.
 */
function storeOrderPlace(?Website $website = null, string $method = 'cod', ?WebsiteProduct $selection = null, bool $codeNeeded = true): Order
{
    $website ??= test()->website;
    $selection ??= test()->selection;
    $website->forceFill(['sms_verification_enabled' => $codeNeeded])->save();

    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];

    [$order] = app(PlaceWebsiteOrder::class)->handle($website, new WebsiteOrderSubmission(

        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-WF-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => $selection->product->sku, 'quantity' => 2]],
        claimedUnitPrices: [$money('2600.00')],
        claimedTotals: [
            'subtotal' => $money('5200.00'),
            'discount' => $money('0.00'),
            'shipping' => $money('0.00'),
            'tax' => $money('0.00'),
            'grand_total' => $money('5200.00'),
        ],
        paymentMethod: $method,
    ));

    return $order->refresh();
}

/**
 * Walk a confirmed order up to (not through) a step, by the real actions.
 *
 * @param  list<StoreOrderAction>  $actions
 */
function storeOrderAdvance(Order $order, array $actions): Order
{
    foreach ($actions as $action) {
        // Processing waits for the booked, labelled parcel (D50): "Move to Processing" books it first.
        if (in_array($action, [StoreOrderAction::StartProcessing, StoreOrderAction::MarkPacked], true) && ! app(DispatchGate::class)->hasLabel($order)) {
            testLabelledParcel($order);
        }

        app(AdvanceStoreOrder::class)->handle($order, $action, test()->staff);
    }

    return $order->refresh();
}

function storeOrderBuckets(): array
{
    return PartnerStockItem::query()->findOrFail(test()->stock->id)->buckets();
}

function storeOrderReservationStatus(Order $order): StockReservationStatus
{
    return $order->items()->sole()->stockReservation->refresh()->status;
}

/** What the scheduler runs every minute over orders waiting for their customer, and over stock. */
function storeOrderSweep(): void
{
    app(ExpireUnpaidOrders::class)->handle();
    app(ExpireUnconfirmedCodOrders::class)->handle();
    app(ReleaseExpiredReservations::class)->handle();
}

function storeOrderHistoryCount(Order $order, OrderStatus $to): int
{
    return DB::table('order_status_history')->where('order_id', $order->id)->where('new_status', $to->value)->count();
}

const STORE_ORDER_FULL_RUN = [
    StoreOrderAction::StartProcessing, StoreOrderAction::StartPacking, StoreOrderAction::MarkPacked, StoreOrderAction::Dispatch,
];

describe('stock and the moment it is consumed', function () {
    it('keeps the stock held when a customer confirms a cash-on-delivery order', function () {
        $order = storeOrderPlace();
        expect($order->status)->toBe(OrderStatus::CustomerVerificationPending);

        app(ConfirmCodOrder::class)->withoutCode($order);

        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and(storeOrderReservationStatus($order))->toBe(StockReservationStatus::Active)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 2, 'processing' => 0]);
    });

    it('keeps the stock held when an online payment settles', function () {
        $order = storeOrderPlace(method: 'online');
        $payment = $order->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'wf-'.Str::random(8)])->save();

        app(ConfirmOrderPayment::class)->handle($payment->refresh());

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(storeOrderReservationStatus($order))->toBe(StockReservationStatus::Active)
            ->and(storeOrderBuckets())->toMatchArray(['reserved' => 2, 'processing' => 0, 'sold' => 0]);
    });

    it('holds the reservation through every step before dispatch, then consumes it once at dispatch', function () {
        $order = storeOrderPlace(codeNeeded: false);

        foreach ([StoreOrderAction::StartProcessing, StoreOrderAction::StartPacking, StoreOrderAction::MarkPacked] as $action) {
            storeOrderAdvance($order, [$action]);

            expect(storeOrderReservationStatus($order))->toBe(StockReservationStatus::Active)
                ->and(storeOrderBuckets())->toMatchArray(['reserved' => 2, 'processing' => 0]);
        }

        storeOrderAdvance($order, [StoreOrderAction::Dispatch]);

        expect($order->status)->toBe(OrderStatus::Shipped)
            ->and(storeOrderReservationStatus($order))->toBe(StockReservationStatus::Committed)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 0, 'processing' => 2]);
    });

    it('writes one history row per step', function () {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), STORE_ORDER_FULL_RUN);

        foreach ([OrderStatus::Processing, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::Shipped] as $status) {
            expect(storeOrderHistoryCount($order, $status))->toBe(1);
        }
    });

    it('does not deduct again when dispatch is asked twice', function () {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), STORE_ORDER_FULL_RUN);

        [, $moved] = app(AdvanceStoreOrder::class)->handle($order, StoreOrderAction::Dispatch, $this->staff);

        expect($moved)->toBeFalse()
            ->and(storeOrderBuckets())->toMatchArray(['reserved' => 0, 'processing' => 2])
            ->and(storeOrderHistoryCount($order, OrderStatus::Shipped))->toBe(1)
            ->and(DB::table('partner_stock_movements')->where('type', 'reservation_committed')->count())->toBe(1);
    });

    it('moves the committed units to sold on delivery without taking any more', function () {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), STORE_ORDER_FULL_RUN);

        app(MarkPartnerStockSold::class)->handle($order);
        app(MarkPartnerStockSold::class)->handle($order);

        expect(storeOrderBuckets())->toMatchArray(['available' => 18, 'processing' => 0, 'sold' => 2]);
    });
});

describe('the sequence', function () {
    it('refuses every step that skips ahead or goes back', function (array $walk, StoreOrderAction $attempt) {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), $walk);
        $before = $order->status;

        expect(fn () => app(AdvanceStoreOrder::class)->handle($order, $attempt, $this->staff))
            ->toThrow(StoreOrderRefused::class);

        expect($order->refresh()->status)->toBe($before);
    })->with([
        'confirmed → packing' => [[], StoreOrderAction::StartPacking],
        'confirmed → packed' => [[], StoreOrderAction::MarkPacked],
        'confirmed → dispatch' => [[], StoreOrderAction::Dispatch],
        // Processing waits for the booked, labelled parcel (D50).
        'confirmed → processing, no label yet' => [[], StoreOrderAction::StartProcessing],
        'processing → dispatch' => [[StoreOrderAction::StartProcessing], StoreOrderAction::Dispatch],
        'packing → dispatch' => [[StoreOrderAction::StartProcessing, StoreOrderAction::StartPacking], StoreOrderAction::Dispatch],
        'packed → processing (back)' => [[StoreOrderAction::StartProcessing, StoreOrderAction::StartPacking, StoreOrderAction::MarkPacked], StoreOrderAction::StartProcessing],
    ]);

    it('does not let a pending order skip confirmation', function () {
        $order = storeOrderPlace();

        expect(fn () => app(AdvanceStoreOrder::class)->handle($order, StoreOrderAction::StartProcessing, $this->staff))
            ->toThrow(StoreOrderRefused::class);

        [, $moved] = app(AdvanceStoreOrder::class)->handle($order, StoreOrderAction::Confirm, $this->staff);

        expect($moved)->toBeTrue()->and($order->refresh()->status)->toBe(OrderStatus::Confirmed);
    });

    it('does not let staff confirm an online order that has not been paid', function () {
        $order = storeOrderPlace(method: 'online');

        expect(fn () => app(AdvanceStoreOrder::class)->handle($order, StoreOrderAction::Confirm, $this->staff))
            ->toThrow(StoreOrderRefused::class);
    });

    it('books the courier once the order is Confirmed, and hands the parcel over only after dispatch', function () {
        // Not while the customer has yet to confirm.
        $pending = storeOrderPlace(codeNeeded: true);

        expect(fn () => app(AdvanceOrderCourierStatus::class)->handle($pending, OrderCourierStatus::Assigned, $this->staff))
            ->toThrow(InvalidArgumentException::class);

        $order = storeOrderPlace(codeNeeded: false);

        app(AdvanceOrderCourierStatus::class)->handle($order->refresh(), OrderCourierStatus::Assigned, $this->staff);
        app(AdvanceOrderCourierStatus::class)->handle($order->refresh(), OrderCourierStatus::PickupRequested, $this->staff);

        expect($order->refresh()->courier_status)->toBe(OrderCourierStatus::PickupRequested)
            // Booked is not shipped: the stage stays Confirmed.
            ->and($order->stage)->toBe(OrderStage::Confirmed);

        storeOrderAdvance($order, [StoreOrderAction::StartProcessing]);

        // The handover waits for the goods to be packed and dispatched.
        expect(fn () => app(AdvanceOrderCourierStatus::class)->handle($order->refresh(), OrderCourierStatus::PickedUp, $this->staff))
            ->toThrow(InvalidArgumentException::class);

        storeOrderAdvance($order, [StoreOrderAction::MarkPacked, StoreOrderAction::Dispatch]);

        app(AdvanceOrderCourierStatus::class)->handle($order->refresh(), OrderCourierStatus::PickedUp, $this->staff);

        expect($order->refresh()->courier_status)->toBe(OrderCourierStatus::PickedUp);
    });
});

describe('hold and release', function () {
    it('holds an order by hand at its step, keeps its stock, and releases it back to exactly that step', function () {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), [StoreOrderAction::StartProcessing]);

        $this->actingAs($this->staff)
            ->post(route('admin.orders.hold', $order->public_id), ['reason' => 'Customer asked us to wait a day.'])
            ->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::OnHold)
            ->and($order->stage)->toBe(OrderStage::OnHold)
            ->and($order->hold_reason)->toBe('Customer asked us to wait a day.')
            ->and($order->hold_resume)->toBe(['track' => 'status', 'value' => 'processing'])
            ->and(storeOrderReservationStatus($order))->toBe(StockReservationStatus::Active)
            // No step is offered while it waits.
            ->and(TakeOrderStep::nextFor($order))->toBeNull();

        $this->actingAs($this->staff)
            ->post(route('admin.orders.hold.release', $order->public_id))
            ->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Processing)
            ->and($order->stage)->toBe(OrderStage::Processing)
            ->and($order->hold_reason)->toBeNull()
            ->and($order->hold_resume)->toBeNull();
    });

    it('holds an order that is not a storefront order on its fulfilment track, and puts it back there', function () {
        $order = Order::factory()->create(['business_account_id' => $this->account->id, 'fulfillment_status' => OrderFulfillmentStatus::Packing]);

        app(HoldOrder::class)->handle($order, $this->staff, 'Waiting for the right box size.');

        expect($order->refresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::OnHold)
            ->and($order->stage)->toBe(OrderStage::OnHold);

        app(ReleaseOrderHold::class)->handle($order, $this->staff);

        expect($order->refresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::Packing)
            ->and($order->stage)->toBe(OrderStage::Processing);
    });

    it('refuses to hold an order already with the courier, and fills in a reason left blank', function () {
        $shipped = storeOrderAdvance(storeOrderPlace(codeNeeded: false), STORE_ORDER_FULL_RUN);

        $this->actingAs($this->staff)
            ->post(route('admin.orders.hold', $shipped->public_id), ['reason' => 'Too late.'])
            ->assertSessionHasErrors(['reason' => __('orders.hold.cannot_hold')]);

        // A reason is asked for but not demanded on staff screens: "No reason given." stands in.
        $waiting = storeOrderPlace(codeNeeded: false);
        $this->actingAs($this->staff)
            ->post(route('admin.orders.hold', $waiting->public_id), ['reason' => ''])
            ->assertSessionHasNoErrors();

        expect($waiting->refresh()->stage)->toBe(OrderStage::OnHold)
            ->and($waiting->hold_reason)->toBe(__('reasons.not_given'));

        expect($shipped->refresh()->status)->toBe(OrderStatus::Shipped);
    });

    // Found 2026-12-27: the customer's time ran on while the order was on hold, so it was
    // cancelled within the minute once staff let it go on.
    it('gives a customer who had not paid a new hour when their order goes on, and lets them pay', function () {
        $order = storeOrderPlace(method: 'online');
        app(InitiateOrderPayment::class)->handle($order);
        app(HoldOrder::class)->handle($order, $this->staff, 'Checking the address with them.');
        $this->travel(3)->days();
        storeOrderSweep();
        expect($order->refresh()->status)->toBe(OrderStatus::OnHold)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 2]);

        app(ReleaseOrderHold::class)->handle($order, $this->staff);
        $this->travel(58)->minutes();
        storeOrderSweep();

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->payment->status)->toBe(PaymentStatus::Initiated)
            ->and(app(SendOrderPaymentLink::class)->canSend($order))->toBeTrue()
            ->and(app(InitiateOrderPayment::class)->handle($order))->toBe('https://pay.test/go')
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 2]);

        // That hour over, it is cancelled like any order nobody paid for.
        $this->travel(2)->minutes();
        storeOrderSweep();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 20, 'reserved' => 0]);
    });

    it('gives a cash-on-delivery customer a new day to confirm, shows it everywhere, and takes their code', function () {
        $this->freezeSecond();
        $order = storeOrderPlace();
        app(HoldOrder::class)->handle($order, $this->staff, 'Checking the address with them.');
        $this->travel(3)->days();
        storeOrderSweep();
        // Not "confirmed by the customer", which nobody did.
        expect(app(CodConfirmationState::class)->for($order->refresh()))->toMatchArray(['state' => 'pending', 'expires_at' => null]);
        app(ReleaseOrderHold::class)->handle($order, $this->staff);

        $until = now()->addDay()->toIso8601String();
        $shop = app(WebsiteOrderPayload::class)->for($order->refresh());
        expect($order->status)->toBe(OrderStatus::CustomerVerificationPending)
            ->and($shop['stock_reservation'])->toBe(['expires_at' => $until])
            ->and($shop['confirmation'])->toMatchArray(['state' => 'pending', 'expires_at' => $until]);

        $this->travel(23)->hours();
        storeOrderSweep();
        $code = app(VerificationCodes::class)->issue(SendCodConfirmationCode::PURPOSE, app(SendCodConfirmationCode::class)->identifierFor($order));
        app(ConfirmCodOrder::class)->handle($order, $code);

        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 2])
            ->and($order->items()->sole()->stockReservation->expires_at->greaterThan(now()->addYear()))->toBeTrue();
    });

    it('leaves a customer the longer time they had left when it was stopped', function () {
        $this->freezeSecond();
        $order = storeOrderPlace(method: 'online');
        // A Partner may give a customer up to a day (D68).
        $order->payment->forceFill(['expires_at' => now()->addDay()])->save();
        $this->travel(4)->hours();
        app(HoldOrder::class)->handle($order, $this->staff, 'Checking the address with them.');
        $this->travel(3)->days();

        app(ReleaseOrderHold::class)->handle($order, $this->staff);

        expect($order->refresh()->payment->expires_at->equalTo(now()->addHours(20)))->toBeTrue()
            // Its stock a minute longer, as a new order's.
            ->and($order->items()->sole()->stockReservation->expires_at->equalTo(now()->addHours(20)->addMinute()))->toBeTrue();
    });

    it('gives the new time to an order cancelled while on hold and taken back since', function () {
        $order = storeOrderPlace(method: 'online');
        app(HoldOrder::class)->handle($order, $this->staff, 'Checking the address with them.');
        $this->travel(1)->day();
        app(CancelStoreOrder::class)->handle($order, $this->staff, 'By mistake.');
        app(ReinstateCancelledOrder::class)->handle($order, $this->staff, 'By mistake.');
        expect($order->refresh()->status)->toBe(OrderStatus::OnHold);

        app(ReleaseOrderHold::class)->handle($order, $this->staff);
        $this->travel(58)->minutes();
        storeOrderSweep();

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and(app(InitiateOrderPayment::class)->handle($order))->toBe('https://pay.test/go')
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 2]);
    });

    it('goes on as paid when the money arrived while it was on hold, however late', function () {
        $order = storeOrderPlace(method: 'online');
        app(InitiateOrderPayment::class)->handle($order);
        app(HoldOrder::class)->handle($order, $this->staff, 'Checking the address with them.');
        $this->travel(2)->hours();
        $payment = $order->payment->refresh();
        $ended = $payment->expires_at;
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'wf-'.Str::random(8)])->save();

        app(ReleaseOrderHold::class)->handle($order, $this->staff);
        storeOrderSweep();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            // Nothing is waited for any more: no new time.
            ->and($payment->refresh()->expires_at->equalTo($ended))->toBeTrue()
            ->and($order->items()->sole()->stockReservation->expires_at->greaterThan(now()->addYear()))->toBeTrue();
    });
});

describe('taking a cancellation back', function () {
    it('brings an unpaid cancelled order back to the step it was cancelled at, with its stock and payment open again', function () {
        // Before a courier is booked: after that no other parcel could be booked for it (D77).
        $order = storeOrderPlace(codeNeeded: false);
        expect($order->status)->toBe(OrderStatus::Confirmed);
        app(CancelStoreOrder::class)->handle($order, $this->staff, 'Customer changed their mind.');

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 20, 'reserved' => 0]);

        $this->actingAs($this->staff)
            ->post(route('admin.orders.reinstate', $order->public_id), ['reason' => 'Customer called back: they want it.'])
            ->assertSessionHasNoErrors();

        $order->refresh();

        expect($order->status)->toBe(OrderStatus::Confirmed)
            ->and($order->stage)->toBe(OrderStage::Confirmed)
            ->and($order->cancelled_at)->toBeNull()
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Draft)
            // Its stock is set aside again, under a new reference linked to the line.
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 2])
            ->and(OrderHoldReservation::query()->where('purpose', OrderHoldReservation::REINSTATED)->count())->toBe(1);

        // Back past confirmation, it is held until dispatch, not on a new order's
        // short window that would lapse before it ships (2026-12-14).
        $held = StockReservation::query()->findOrFail(OrderHoldReservation::query()->where('purpose', OrderHoldReservation::REINSTATED)->value('stock_reservation_id'));
        expect($held->expires_at->greaterThan(now()->addYear()))->toBeTrue();

        // And it goes on as before: booked, packed and dispatched from the stock set aside again.
        storeOrderAdvance($order, [StoreOrderAction::StartProcessing, StoreOrderAction::MarkPacked, StoreOrderAction::Dispatch]);

        expect($order->refresh()->status)->toBe(OrderStatus::Shipped)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 0, 'processing' => 2]);
    });

    // Found 2026-12-27: taken back on the time it had the first time, it was cancelled
    // again within the minute, and its customer could not pay or confirm it before that.
    it('gives a customer who had not paid a new hour, and lets them pay', function (int $minutes) {
        $order = storeOrderPlace(method: 'online');
        app(InitiateOrderPayment::class)->handle($order);
        $this->travel($minutes)->minutes();
        // By the clock once their first 15 minutes are over, else by staff.
        app(ExpireUnpaidOrders::class)->handle();
        app(CancelStoreOrder::class)->handle($order, $this->staff, 'Not paid.');
        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 20, 'reserved' => 0]);

        app(ReinstateCancelledOrder::class)->handle($order, $this->staff, 'They want to pay after all.');
        $this->travel(58)->minutes();
        app(ExpireUnpaidOrders::class)->handle();
        app(ReleaseExpiredReservations::class)->handle();

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->payment->status)->toBe(PaymentStatus::Initiated)
            ->and(app(SendOrderPaymentLink::class)->canSend($order))->toBeTrue()
            ->and(app(InitiateOrderPayment::class)->handle($order))->toBe('https://pay.test/go')
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 2]);

        $payment = $order->payment->refresh();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'wf-'.Str::random(8)])->save();
        app(ConfirmOrderPayment::class)->handle($payment);

        // The stock set aside again is held until dispatch, like a first hold.
        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(StockReservation::query()->latest('id')->first()->expires_at->greaterThan(now()->addYear()))->toBeTrue();
    })->with(['cancelled by staff in time' => 5, 'cancelled when their time ran out' => 20]);

    it('leaves them the longer time they had, and lets them pay though their gateway had called it pending', function () {
        $this->freezeSecond();
        $order = storeOrderPlace(method: 'online');
        app(InitiateOrderPayment::class)->handle($order);
        // A Partner may give a customer up to a day (D68).
        $order->payment->refresh()->transitionTo(PaymentStatus::Pending)->forceFill(['expires_at' => now()->addDay()])->save();

        app(CancelStoreOrder::class)->handle($order, $this->staff, 'By mistake.');
        app(ReinstateCancelledOrder::class)->handle($order, $this->staff, 'By mistake.');

        expect($order->refresh()->payment->expires_at->equalTo(now()->addDay()))->toBeTrue()
            // Its stock a minute longer, as a new order's.
            ->and(StockReservation::query()->latest('id')->first()->expires_at->equalTo(now()->addDay()->addMinute()))->toBeTrue()
            ->and(app(InitiateOrderPayment::class)->handle($order))->toBe('https://pay.test/go');
    });

    it('cancels it again when that hour passes unpaid, and puts its stock back on sale', function () {
        $order = storeOrderPlace(method: 'online');
        app(CancelStoreOrder::class)->handle($order, $this->staff, 'Not paid.');
        app(ReinstateCancelledOrder::class)->handle($order, $this->staff, 'They want to pay after all.');

        $this->travel(60)->minutes();
        app(ExpireUnpaidOrders::class)->handle();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Cancelled)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 20, 'reserved' => 0]);
    });

    it('gives a cash-on-delivery customer a new day to confirm, and takes their code', function () {
        $order = storeOrderPlace();
        $this->travel(25)->hours();
        app(ExpireUnconfirmedCodOrders::class)->handle();
        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);

        app(ReinstateCancelledOrder::class)->handle($order, $this->staff, 'They want it after all.');
        $this->travel(23)->hours();
        app(ExpireUnconfirmedCodOrders::class)->handle();
        expect($order->refresh()->status)->toBe(OrderStatus::CustomerVerificationPending);

        $code = app(VerificationCodes::class)->issue(SendCodConfirmationCode::PURPOSE, app(SendCodConfirmationCode::class)->identifierFor($order));
        app(ConfirmCodOrder::class)->handle($order, $code);

        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 18, 'reserved' => 2])
            ->and(StockReservation::query()->latest('id')->first()->expires_at->greaterThan(now()->addYear()))->toBeTrue();
    });

    it('shows its Partner, their app and the shop until when its stock is held now', function () {
        $this->freezeSecond();
        $order = storeOrderPlace();
        app(CancelStoreOrder::class)->handle($order, $this->staff, 'By mistake.');
        app(ReinstateCancelledOrder::class)->handle($order, $this->staff, 'By mistake.');
        $order = $order->refresh();
        $until = now()->addDay()->toIso8601String();
        $held = ['status' => 'active', 'status_label' => 'Active', 'expires_at' => $until];

        $this->actingAs($this->account->owner)
            ->get(route('websites.orders.show', [$this->website->public_id, $order->public_id]))
            ->assertInertia(fn (Assert $page) => $page->where('order.lines.0.reservation', $held));

        $shop = app(WebsiteOrderPayload::class)->for($order);

        expect(WebsiteOrderDetailResource::make($order)->resolve()['lines'][0]['reservation'])->toBe($held)
            ->and($shop['stock_reservation'])->toBe(['expires_at' => $until])
            ->and($shop['confirmation'])->toMatchArray(['state' => 'pending', 'expires_at' => $until]);
    });

    it('never takes back the cancellation of a paid order, which went to a refund', function () {
        $order = storeOrderPlace(codeNeeded: false);
        app(CancelStoreOrder::class)->handle($order, $this->staff, 'Cancelled.');
        $order->payment->forceFill(['status' => PaymentStatus::Paid])->saveQuietly();

        $this->actingAs($this->staff)
            ->post(route('admin.orders.reinstate', $order->public_id), ['reason' => 'Try.'])
            ->assertSessionHasErrors(['reason' => __('orders.reinstate.paid')]);

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);
    });

    it('offers hold, cancel and undo in the sidebar only when each is possible', function () {
        $order = storeOrderPlace(codeNeeded: false);

        $actions = fn () => $this->actingAs($this->staff)->getJson(route('admin.orders.quick-view', $order->public_id))->json('order_actions');

        expect($actions())->toMatchArray([
            'hold' => route('admin.orders.hold', $order->public_id),
            'release' => null,
            'cancel' => route('admin.store-orders.cancel', $order->public_id),
            'reinstate' => null,
        ]);

        app(CancelStoreOrder::class)->handle($order, $this->staff, 'Cancelled.');

        expect($actions())->toMatchArray([
            'hold' => null,
            'cancel' => null,
            'reinstate' => route('admin.orders.reinstate', $order->public_id),
        ]);
    });
});

describe('where each line\'s stock comes from (2026-12-14)', function () {
    it('shows the Partner and staff that a line is filled from My Products', function () {
        $order = storeOrderPlace(codeNeeded: false);

        $this->actingAs($this->account->owner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.items.0.stock_source', 'my_products'));

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.lines.0.stock_source', 'my_products'));
    });

    it('refuses to allocate another source to a website order line that already holds its stock', function () {
        $order = storeOrderPlace(codeNeeded: false);

        expect(fn () => app(AllocateOrderLineSource::class)->handle($order->items()->sole(), AllocationSourceType::Warehouse, 'any', $this->staff, 'Trying a second source.'))
            ->toThrow(AllocationRefused::class, 'already has its stock set aside');

        expect(storeOrderBuckets())->toMatchArray(['reserved' => 2]);
    });
});

describe('cancellation', function () {
    it('releases the reservation once, whichever step it is cancelled from', function (array $walk) {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), $walk);

        // First the parcel, then the order (D77): booked, it is refused until staff end the parcel with it.
        if ($walk !== []) {
            expect(fn () => app(CancelStoreOrder::class)->handle($order, $this->staff, 'Customer asked.'))->toThrow(StoreOrderRefused::class, __('orders.wholesale_cancel.courier_booked'));
        }

        [, $first] = app(EndCourierBooking::class)->before($order, $this->staff, 'Customer asked.', true, fn () => app(CancelStoreOrder::class)->handle($order, $this->staff, 'Customer asked.'));
        [, $again] = app(CancelStoreOrder::class)->handle($order, $this->staff, 'Customer asked.');

        expect($first)->toBeTrue()->and($again)->toBeFalse()
            ->and($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->cancellation_reason)->toBe('Customer asked.')
            ->and(storeOrderReservationStatus($order))->toBe(StockReservationStatus::Released)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 20, 'reserved' => 0, 'processing' => 0])
            ->and(storeOrderHistoryCount($order, OrderStatus::Cancelled))->toBe(1)
            ->and(DB::table('partner_stock_movements')->where('type', 'reservation_released')->count())->toBe(1);
    })->with([
        'confirmed' => [[]],
        'processing' => [[StoreOrderAction::StartProcessing]],
        'packing' => [[StoreOrderAction::StartProcessing, StoreOrderAction::StartPacking]],
        'packed' => [[StoreOrderAction::StartProcessing, StoreOrderAction::StartPacking, StoreOrderAction::MarkPacked]],
    ]);

    it('needs a reason', function () {
        expect(fn () => app(CancelStoreOrder::class)->handle(storeOrderPlace(), $this->staff, '  '))
            ->toThrow(StoreOrderRefused::class);
    });

    it('sends a paid order to refund pending rather than refunding anything itself', function () {
        $order = storeOrderPlace(method: 'online');
        $payment = $order->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'wf-'.Str::random(8)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());

        app(CancelStoreOrder::class)->handle($order->refresh(), $this->staff, 'Out of the colour.');

        expect($order->refresh()->status)->toBe(OrderStatus::RefundPending)
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Paid)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 20, 'reserved' => 0]);
    });

    it('refuses to cancel a dispatched order and leaves its stock alone', function () {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), STORE_ORDER_FULL_RUN);

        expect(fn () => app(CancelStoreOrder::class)->handle($order, $this->staff, 'Changed mind.'))
            ->toThrow(StoreOrderRefused::class);

        expect(storeOrderBuckets())->toMatchArray(['reserved' => 0, 'processing' => 2, 'available' => 18]);
    });

    it('lets a partner cancel while the order is pending', function () {
        $pending = storeOrderPlace();

        $this->actingAs($this->account->owner)
            ->post(route('store-orders.cancel', $pending->public_id), ['reason' => 'Customer asked'])
            ->assertSessionHasNoErrors();

        expect($pending->refresh()->status)->toBe(OrderStatus::Cancelled);
    });

    it('lets a partner cancel until the order is confirmed, and offers the button just as long', function (array $walk, bool $allowed) {
        config(['inertia.ssr.enabled' => false]);
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), $walk);
        $status = $order->status;

        $this->actingAs($this->account->owner)
            ->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn ($page) => $page->where('can.cancel', $allowed));

        $response = $this->actingAs($this->account->owner)
            ->post(route('store-orders.cancel', $order->public_id), ['reason' => 'Customer asked']);

        $allowed ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('reason');

        expect($order->refresh()->status)->toBe($allowed ? OrderStatus::Cancelled : $status);
    })->with([
        'confirmed' => [[], true],
        'processing' => [[StoreOrderAction::StartProcessing], false],
        'packing' => [[StoreOrderAction::StartProcessing, StoreOrderAction::StartPacking], false],
        'packed' => [[StoreOrderAction::StartProcessing, StoreOrderAction::StartPacking, StoreOrderAction::MarkPacked], false],
    ]);
});

describe('the customer cancelling on the storefront', function () {
    beforeEach(function () {
        [$this->credential, $this->secret] = storefrontCredential($this->website, [CredentialScope::OrdersWrite]);
    });

    function storefrontCancel(Order $order): TestResponse
    {
        return storefrontCall(test()->credential, test()->secret, 'orders/'.$order->public_id.'/cancellation', method: 'POST', body: '{}', overrides: [
            'headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json'],
        ]);
    }

    it('cancels until a courier is booked, giving the stock back', function () {
        $order = storeOrderPlace(codeNeeded: false);

        storefrontCancel($order)->assertOk()->assertJsonPath('status', 'cancelled');

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->cancellation_reason)->toBe(CancelStoreOrder::STOREFRONT_REASON)
            ->and(storeOrderReservationStatus($order))->toBe(StockReservationStatus::Released)
            ->and(storeOrderBuckets())->toMatchArray(['available' => 20, 'reserved' => 0, 'processing' => 0])
            ->and(DB::table('order_status_history')->where('order_id', $order->id)->where('new_status', 'cancelled')->value('source'))
            ->toBe(OrderStatusChangeSource::Storefront->value);
    });

    // First the parcel, then the order, and only staff can stop a parcel (D77).
    it('refuses once its parcel is booked, saying whom to ask', function (array $walk) {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), $walk);
        $at = $order->status;
        $buckets = storeOrderBuckets();

        storefrontCancel($order)->assertStatus(409)
            ->assertJsonPath('error.code', 'order_not_cancellable')
            ->assertJsonPath('error.message', 'This order can no longer be cancelled here: its parcel is already booked with the courier. Please contact us.');

        expect($order->refresh()->status)->toBe($at)
            ->and($order->cancelled_at)->toBeNull()
            ->and(storeOrderBuckets())->toBe($buckets);
    })->with([
        'processing' => [[StoreOrderAction::StartProcessing]],
        'packed' => [[StoreOrderAction::StartProcessing, StoreOrderAction::StartPacking, StoreOrderAction::MarkPacked]],
    ]);

    it('sends a paid order to refund pending', function () {
        $order = storeOrderPlace(method: 'online');
        $payment = $order->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'sf-'.Str::random(8)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());

        storefrontCancel($order->refresh())->assertOk()->assertJsonPath('status', 'refund_pending');

        expect($order->refresh()->status)->toBe(OrderStatus::RefundPending);
    });

    it('refuses once dispatched', function () {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), STORE_ORDER_FULL_RUN);

        storefrontCancel($order)->assertStatus(409)->assertJsonPath('error.code', 'order_not_cancellable');

        expect($order->refresh()->status)->not->toBe(OrderStatus::Cancelled);
    });
});

describe('returns after dispatch', function () {
    beforeEach(function () {
        $this->warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);

        $this->deliveredOrder = function (bool $takenBack = false): OrderReturn {
            $order = storeOrderPlace(codeNeeded: false);

            if ($takenBack) {
                app(CancelStoreOrder::class)->handle($order, $this->staff, 'By mistake.');
                app(ReinstateCancelledOrder::class)->handle($order, $this->staff, 'By mistake.');
            }

            $order = storeOrderAdvance($order->refresh(), STORE_ORDER_FULL_RUN);
            $order->moveTo(OrderStatus::Delivered, new StatusChange(reason: 'Delivered.'), OrderStatusChangeSource::System);
            app(MarkPartnerStockSold::class)->handle($order);

            [$return] = app(RequestOrderReturn::class)->handle($order->refresh(), new ReturnSubmission(
                reason: ReturnReason::NotAsDescribed,
                lines: [['sku' => $this->selection->product->sku, 'quantity' => 2]],
            ), OrderStatusChangeSource::Storefront);
            $return = legacyReturnFlow($return);
            app(DecideOrderReturn::class)->approve($this->staff, $return, [], 'As described by the customer.');

            return $return->refresh();
        };
    });

    it('restores sellable stock only once the goods are received and accepted, to the lot they were sold from', function (bool $takenBack) {
        $return = ($this->deliveredOrder)($takenBack);

        expect(storeOrderBuckets())->toMatchArray(['available' => 18, 'sold' => 2]);

        app(ReceiveReturnedItems::class)->handle($this->staff, $return, [
            new ReturnedLine($return->items()->sole()->public_id, 2, ReturnDisposition::Restock),
        ], $this->warehouse);

        expect(storeOrderBuckets())->toMatchArray(['available' => 20, 'sold' => 0])
            ->and(PartnerStockCostLot::query()->pluck('remaining_quantity')->all())->toBe([20]);
    })->with(['an order like any other' => false, 'one whose cancellation was taken back' => true]);

    it('does not make damaged or quarantined returns sellable', function (ReturnDisposition $disposition, string $bucket) {
        $return = ($this->deliveredOrder)();

        app(ReceiveReturnedItems::class)->handle($this->staff, $return, [
            new ReturnedLine($return->items()->sole()->public_id, 2, $disposition),
        ], $this->warehouse);

        expect(storeOrderBuckets())->toMatchArray(['available' => 18, $bucket => 2]);
    })->with([
        'damaged' => [ReturnDisposition::Damaged, 'damaged'],
        'quarantined' => [ReturnDisposition::Quarantine, 'returned'],
    ]);
});

describe('who sees and who moves', function () {
    it('keeps a partner to their own store orders', function () {
        $mine = storeOrderPlace(codeNeeded: false);

        $other = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ProductPublishLimit->value => null]);
        $otherSite = Website::factory()->forAccount($other)->active()->create(['name' => 'Beta shop']);
        $otherSelection = storeOrderSelection($otherSite);
        websiteTestOwnsSelection($otherSelection, 10);
        $theirs = storeOrderPlace($otherSite, selection: $otherSelection, codeNeeded: false);

        // The older list, as a member without order access still reads it.
        $member = User::factory()->staffOf($this->account, AccountRole::Staff)->create();

        $this->actingAs($member)->get(route('store-orders.index'))
            ->assertInertia(fn ($page) => $page->has('orders.data', 1)->where('orders.data.0.reference', $mine->reference));

        // Not by URL, not by a filter, not by a cancellation.
        $this->actingAs($this->account->owner)->get(route('store-orders.show', $theirs->public_id))->assertNotFound();
        $this->actingAs($member)->get(route('store-orders.index', ['storefront' => $otherSite->public_id]))
            ->assertInertia(fn ($page) => $page->has('orders.data', 0));
        $this->actingAs($this->account->owner)
            ->post(route('store-orders.cancel', $theirs->public_id), ['reason' => 'x'])->assertNotFound();

        expect($theirs->refresh()->status)->toBe(OrderStatus::Confirmed);
    });

    it('never lets a partner advance a status, by the admin route or otherwise', function () {
        $order = storeOrderPlace(codeNeeded: false);

        $this->actingAs($this->account->owner)
            ->post(route('admin.store-orders.advance', [$order->public_id, 'start_processing']))
            ->assertForbidden();

        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed);
    });

    it('lists store orders on the one Orders page, narrowed by partner, storefront or status', function () {
        storeOrderPlace(codeNeeded: false);
        $other = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ProductPublishLimit->value => null]);
        $otherSite = Website::factory()->forAccount($other)->active()->create(['name' => 'Beta shop']);
        $otherSelection = storeOrderSelection($otherSite);
        websiteTestOwnsSelection($otherSelection, 10);
        $beta = storeOrderPlace($otherSite, selection: $otherSelection, codeNeeded: false);
        storeOrderAdvance($beta, [StoreOrderAction::StartProcessing]);

        $staff = testPlatformStaff(PlatformRole::SuperAdmin);
        $storefrontOrders = ['source' => 'website'];

        $this->actingAs($staff)->get(route('admin.orders.index', $storefrontOrders))
            ->assertInertia(fn ($page) => $page->component('admin/orders/index')->has('orders.data', 2)
                ->has('partners')->has('storefronts'));
        $this->actingAs($staff)->get(route('admin.orders.index', $storefrontOrders + ['partner' => $other->public_id]))
            ->assertInertia(fn ($page) => $page->has('orders.data', 1)->where('orders.data.0.website', 'Beta shop')->where('orders.data.0.account', $other->name));
        $this->actingAs($staff)->get(route('admin.orders.index', $storefrontOrders + ['website' => $this->website->public_id]))
            ->assertInertia(fn ($page) => $page->has('orders.data', 1)->where('orders.data.0.website', 'Alpha shop'));
        $this->actingAs($staff)->get(route('admin.orders.index', $storefrontOrders + ['status' => $beta->refresh()->status->value]))
            ->assertInertia(fn ($page) => $page->has('orders.data', 1)->where('orders.data.0.reference', $beta->reference));
    });

    it('sends the old Store Orders address to the one Orders list, keeping the search and storefront', function () {
        $staff = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($staff)->get(route('admin.store-orders.index', ['search' => 'SF-1', 'storefront' => $this->website->public_id]))
            ->assertRedirect(route('admin.orders.storefront', ['search' => 'SF-1', 'website' => $this->website->public_id]));
    });

    it('finds an order by its customer and names the customer on each row', function () {
        $order = storeOrderPlace(codeNeeded: false);
        $phone = $order->customer['mobile'];
        $staff = testPlatformStaff(PlatformRole::SuperAdmin);

        foreach (['Ayesha', substr($phone, -6)] as $term) {
            $this->actingAs($staff)->get(route('admin.orders.index', ['source' => 'website', 'search' => $term]))
                ->assertInertia(fn ($page) => $page->has('orders.data', 1)
                    ->where('orders.data.0.customer', 'Ayesha Rahman')
                    ->where('orders.data.0.customer_phone', $phone));
        }
    });

    it('works a store order on its one order page: customer, steps and cancel together', function () {
        $order = storeOrderPlace(codeNeeded: false);
        $staff = testPlatformStaff(PlatformRole::SuperAdmin);
        $expected = fn ($page, string $prefix) => $page
            ->where("{$prefix}.name", 'Ayesha Rahman')
            ->where("{$prefix}.phone", $order->customer['mobile'])
            ->where("{$prefix}.address", ['House 12', 'Dhaka']);

        $this->actingAs($staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn ($page) => $expected($page->component('admin/orders/show'), 'order.customer_details')
                ->where('store_order.can.advance', true)
                ->where('store_order.can.cancel', true)
                ->where('store_order.urls.cancel', route('admin.store-orders.cancel', $order->public_id))
                ->has('store_order.timeline.steps'));

        // The old Store Order address opens the same page.
        $this->actingAs($staff)->get(route('admin.store-orders.show', $order->public_id))
            ->assertRedirect(route('admin.orders.show', $order->public_id));

        $this->actingAs($this->account->owner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn ($page) => $expected($page, 'order.customer_details'));
    });

    it('names Banij staff in the timeline for staff only, and to the Partner only as "Banij staff"', function () {
        $this->staff->forceFill(['name' => 'Platform Operator'])->save();
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), [StoreOrderAction::StartProcessing]);
        $by = fn (array $steps) => collect($steps)->firstWhere('key', 'processing')['by'] ?? null;

        $staffView = $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id));
        expect($by($staffView->viewData('page')['props']['store_order']['timeline']['steps']))->toBe('Platform Operator');

        $partnerView = $this->actingAs($this->account->owner)->get(route('store-orders.show', $order->public_id))->assertOk();
        expect($by($partnerView->viewData('page')['props']['timeline']['steps']))->toBe(__('store_orders.by.staff'))
            ->and($partnerView->getContent())->not->toContain('Platform Operator');
    });

    it('shows the Partner the order\'s stage, and the same seven stages in the timeline, step by step', function () {
        $order = storeOrderAdvance(storeOrderPlace(codeNeeded: false), STORE_ORDER_FULL_RUN);
        $owner = $this->account->owner;
        // The older list, as a member without order access still reads it.
        $member = User::factory()->staffOf($this->account, AccountRole::Staff)->create();

        // The status line and the timeline are the order's stage (D50): the same words everywhere.
        $seen = function (string $progress, string $current) use ($order, $owner, $member) {
            $this->actingAs($member)->get(route('store-orders.index'))
                ->assertInertia(fn ($page) => $page->where('orders.data.0.progress.value', $progress));

            $this->actingAs($owner)->get(route('store-orders.show', $order->public_id))
                ->assertInertia(fn ($page) => $page
                    ->where('order.progress.value', $progress)
                    ->where('order.progress.label', OrderStage::from($progress)->label())
                    ->where('timeline.steps', fn ($steps) => collect($steps)->where('state', 'current')->pluck('key')->all() === [$current]));
        };

        $seen('shipped', 'shipped');

        app(AdvanceOrderCourierStatus::class)->handle($order->refresh(), OrderCourierStatus::Assigned, $this->staff);
        $seen('shipped', 'shipped');

        app(AdvanceOrderCourierStatus::class)->handle($order->refresh(), OrderCourierStatus::PickupRequested, $this->staff);
        $seen('shipped', 'shipped');

        app(AdvanceOrderCourierStatus::class)->handle($order->refresh(), OrderCourierStatus::PickedUp, $this->staff);
        $seen('shipped', 'shipped');

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit] as $step) {
            app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), $step, $this->staff);
        }
        $seen('shipped', 'shipped');

        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::OutForDelivery, $this->staff);
        $seen('out_for_delivery', 'out_for_delivery');

        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::Delivered, $this->staff);
        $seen('delivered', 'delivered');
    });

    it('shows the seven stages, and every step before the current one done even with no history row', function () {
        // Arrived confirmed: it was never recorded as pending.
        $order = storeOrderPlace(codeNeeded: false);
        $staff = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn ($page) => $page
                ->where('store_order.timeline.steps', fn ($steps) => collect($steps)->pluck('key')->all() === ['pending', 'confirmed', 'processing', 'packed', 'shipped', 'out_for_delivery', 'delivered']
                    && collect($steps)->pluck('state', 'key')->all() === [
                        'pending' => 'done', 'confirmed' => 'current', 'processing' => 'upcoming', 'packed' => 'upcoming',
                        'shipped' => 'upcoming', 'out_for_delivery' => 'upcoming', 'delivered' => 'upcoming',
                    ]
                    && collect($steps)->firstWhere('key', 'shipped')['label'] === 'Shipped'));
    });

    it('gives a wholesale order no store-order steps', function () {
        $staff = testPlatformStaff(PlatformRole::SuperAdmin);
        $wholesale = Order::factory()->create(['business_account_id' => $this->account->id]);

        $this->actingAs($staff)->get(route('admin.orders.show', $wholesale->public_id))
            ->assertInertia(fn ($page) => $page->where('store_order', null));
    });

    it('lets staff take only the next step through the route, and refuses the rest on the server', function () {
        $order = storeOrderPlace(codeNeeded: false);
        $staff = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($staff)->post(route('admin.store-orders.advance', [$order->public_id, 'dispatch']))
            ->assertSessionHasErrors('action');
        // "Move to Processing" waits for the booked, labelled parcel (D50).
        $this->actingAs($staff)->post(route('admin.store-orders.advance', [$order->public_id, 'start_processing']))
            ->assertSessionHasErrors();
        testLabelledParcel($order);
        $this->actingAs($staff)->post(route('admin.store-orders.advance', [$order->public_id, 'start_processing']))
            ->assertSessionHasNoErrors();
        $this->actingAs($staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn ($page) => $page
                ->where('store_order.timeline.next_action.label', 'Mark Packed')
                ->where('store_order.timeline.steps.2.state', 'current')
                ->where('store_order.timeline.steps.3.state', 'upcoming'));

        expect($order->refresh()->status)->toBe(OrderStatus::Processing);
    });
});
