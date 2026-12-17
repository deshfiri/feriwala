<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Address\Actions\SaveSharedAddress;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Courier\Actions\RecordManualCourierStatusUpdate;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockReservations;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Exceptions\AllocationRefused;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * "Send my stock to me" (My Products release C2; Project Owner, 2026-12-14).
 *
 * Units of the Partner's own stock kept at Banij Warehouse go to one of their
 * saved addresses for the normal delivery charge, paid online or from the
 * wallet. The units are held at once, cost nothing again, may be cancelled
 * until packed, go on their way at handover and leave the Partner's stock once
 * delivered.
 *
 * The world: ten units bought and kept at Banij Warehouse, ৳80 to deliver
 * inside Dhaka, ৳1,000 in the wallet.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = websiteTestAccount();
    $this->product = websiteTestProduct();
    websiteTestPurchase($this->account, $this->product, quantity: 10);

    deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '80.00');
    websiteTestWallet($this->account, '1000.00');

    $this->address = sendMyStockAddress($this->account);
});

/**
 * One of the account's saved addresses, in Dhanmondi (inside Dhaka), or one
 * saved before areas (by upazila and union), which cannot be priced.
 */
function sendMyStockAddress(BusinessAccount $account, bool $inAnArea = true): SharedAddress
{
    if (! $inAnArea) {
        return addressTestCreate(AddressOwnerType::BusinessAccount, $account->id);
    }

    $area = testBillingArea();
    $district = BdLocation::query()->findOrFail($area->district_id);

    return app(SaveSharedAddress::class)->handle(
        ownerType: AddressOwnerType::BusinessAccount,
        ownerId: $account->id,
        type: ClientAddressType::Business->value,
        contactName: 'Karim Uddin',
        contactMobile: '+8801700000000',
        divisionId: (int) $district->parent_id,
        districtId: $district->id,
        upazilaId: null,
        unionId: null,
        detailedAddress: 'House 4, Road 7',
        landmark: null,
        postcode: null,
        areaId: $area->id,
    );
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function sendMyStockRequest(int $quantity = 3, array $overrides = []): array
{
    return [
        'lines' => [['product' => test()->product->slug, 'variant' => null, 'quantity' => $quantity]],
        'address' => test()->address->public_id,
        'payment_method' => WalletPaymentMethod::NAME,
        'key' => (string) Str::uuid(),
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function sendMyStockPost(int $quantity = 3, array $overrides = []): TestResponse
{
    return test()->actingAs(test()->account->owner)->post(route('catalog.mine.send'), sendMyStockRequest($quantity, $overrides));
}

function sendMyStockPlaced(int $quantity = 3): Order
{
    sendMyStockPost($quantity)->assertSessionHasNoErrors();

    return Order::query()->where('ships_partner_stock', true)->sole();
}

/** @return array{available: int, reserved: int, processing: int, sold: int} */
function sendMyStockBuckets(): array
{
    $item = PartnerStockItem::query()->where('business_account_id', test()->account->id)->sole();

    return ['available' => $item->available, 'reserved' => $item->reserved, 'processing' => $item->processing, 'sold' => $item->sold];
}

function sendMyStockWallet(): string
{
    return Wallet::query()->where('business_account_id', test()->account->id)->sole()->total->toDecimal();
}

/** Banij picks, packs and readies the parcel: the steps before handover. */
function sendMyStockFulfil(Order $order, OrderFulfillmentStatus $upTo): Order
{
    $steps = [
        OrderFulfillmentStatus::SourceAllocationPending, OrderFulfillmentStatus::Processing,
        OrderFulfillmentStatus::Picking, OrderFulfillmentStatus::Packing, OrderFulfillmentStatus::ReadyForDispatch,
    ];

    foreach ($steps as $step) {
        $order->refresh()->moveFulfilmentTo($step, new StatusChange(reason: 'Moved by the test.'), OrderStatusChangeSource::Staff);

        if ($step === $upTo) {
            break;
        }
    }

    return $order->refresh();
}

function sendMyStockDeliver(Order $order, OrderDeliveryStatus ...$steps): void
{
    foreach ($steps as $step) {
        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), $step, null);
    }
}

describe('placing it', function () {
    it('holds the units from the Partner\'s own stock and charges only the delivery, paid from the wallet', function () {
        $response = sendMyStockPost(3);

        $order = Order::query()->where('ships_partner_stock', true)->sole();
        $response->assertRedirect(route('wholesale.orders.show', $order->public_id));

        expect($order->source)->toBe(OrderSource::ErpWholesale)
            ->and($order->status)->toBe(OrderStatus::Paid)
            ->and($order->wholesale_destination)->toBe(WholesaleDestination::Address)
            ->and($order->subtotal->toDecimal())->toBe('0.00')
            ->and($order->delivery->toDecimal())->toBe('80.00')
            ->and($order->total->toDecimal())->toBe('80.00')
            ->and($order->shipping_address['line_1'])->toBe('House 4, Road 7')
            ->and($order->items()->sole()->quantity)->toBe(3)
            ->and($order->items()->sole()->line_total->toDecimal())->toBe('0.00');

        // Held, not bought again: nothing new in the Partner's stock, three set aside.
        expect(sendMyStockBuckets())->toBe(['available' => 7, 'reserved' => 3, 'processing' => 0, 'sold' => 0])
            ->and(sendMyStockWallet())->toBe('920.00');

        $this->actingAs($this->account->owner)->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.ships_partner_stock', true));

        $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.lines.0.stock_source', 'my_products'));
    });

    it('quotes the delivery charge and what the wallet covers, holding nothing', function () {
        $this->actingAs($this->account->owner)
            ->postJson(route('catalog.mine.send.quote'), sendMyStockRequest(3))
            ->assertOk()
            ->assertJsonPath('data.delivery.amount', '80.00')
            ->assertJsonPath('data.tax.amount', '0.00')
            ->assertJsonPath('data.total.amount', '80.00');

        expect(sendMyStockBuckets()['available'])->toBe(10)
            ->and(Order::query()->where('ships_partner_stock', true)->exists())->toBeFalse();
    });

    it('lists each address and each way to pay, with the wallet balance, before anything is chosen', function () {
        $old = sendMyStockAddress($this->account, inAnArea: false);

        $this->actingAs($this->account->owner)->get(route('catalog.mine'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($old) {
                $send = $page->toArray()['props']['send'];
                $addresses = collect($send['addresses'])->keyBy('id');

                expect($addresses[$this->address->public_id])->toMatchArray([
                    'contact_name' => 'Karim Uddin',
                    'contact_mobile' => '+8801700000000',
                    'line' => 'House 4, Road 7',
                    'has_area' => true,
                ])
                    ->and($addresses[$this->address->public_id]['place'])->toContain('Dhanmondi')
                    ->and($addresses[$old->public_id]['has_area'])->toBeFalse();

                $wallet = collect($send['payment_methods'])->firstWhere('name', WalletPaymentMethod::NAME);

                expect($wallet['balance']['amount'])->toBe('1000.00')
                    ->and($wallet['sufficient'])->toBeTrue();
            });
    });

    it('says with the charge whether the wallet covers it and what it would have left', function (string $balance, bool $covers, ?string $after) {
        $this->account = websiteTestAccount();
        websiteTestPurchase($this->account, $this->product, quantity: 10);
        websiteTestWallet($this->account, $balance);
        $this->address = sendMyStockAddress($this->account);

        $quote = $this->actingAs($this->account->owner)
            ->postJson(route('catalog.mine.send.quote'), sendMyStockRequest(3))
            ->assertOk()
            ->json('data');

        $wallet = collect($quote['payment_methods'])->firstWhere('name', WalletPaymentMethod::NAME);

        expect($wallet['balance']['amount'])->toBe($balance)
            ->and($wallet['sufficient'])->toBe($covers)
            ->and($quote['wallet_after']['amount'] ?? null)->toBe($after);
    })->with([
        'more than enough' => ['1000.00', true, '920.00'],
        'exactly enough' => ['80.00', true, '0.00'],
        'not enough' => ['79.99', false, null],
    ]);

    it('gives its reason when an address cannot be priced', function () {
        $this->actingAs($this->account->owner)
            ->postJson(route('catalog.mine.send.quote'), sendMyStockRequest(1, ['address' => sendMyStockAddress($this->account, inAnArea: false)->public_id]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.address.0', __('my_products.send.refused.address_area'));
    });

    it('places one order when the same request arrives twice', function () {
        $request = sendMyStockRequest(2);

        $this->actingAs($this->account->owner)->post(route('catalog.mine.send'), $request)->assertSessionHasNoErrors();
        $this->actingAs($this->account->owner)->post(route('catalog.mine.send'), $request)->assertSessionHasNoErrors();

        expect(Order::query()->where('ships_partner_stock', true)->count())->toBe(1)
            ->and(sendMyStockBuckets()['reserved'])->toBe(2)
            ->and(sendMyStockWallet())->toBe('920.00');
    });

    it('refuses what it cannot send, and holds and charges nothing', function (Closure $request, string $field) {
        $this->actingAs($this->account->owner)
            ->post(route('catalog.mine.send'), $request())
            ->assertSessionHasErrors($field);

        expect(Order::query()->where('ships_partner_stock', true)->exists())->toBeFalse()
            ->and(sendMyStockBuckets())->toBe(['available' => 10, 'reserved' => 0, 'processing' => 0, 'sold' => 0])
            ->and(sendMyStockWallet())->toBe('1000.00');
    })->with([
        'more units than are available' => [fn () => sendMyStockRequest(11), 'lines'],
        'a product never bought' => [fn () => sendMyStockRequest(1, ['lines' => [['product' => websiteTestProduct()->slug, 'variant' => null, 'quantity' => 1]]]), 'lines'],
        'another account\'s address' => [fn () => sendMyStockRequest(1, ['address' => sendMyStockAddress(websiteTestAccount())->public_id]), 'address'],
        'an address with no area to price it by' => [fn () => sendMyStockRequest(1, ['address' => sendMyStockAddress(test()->account, inAnArea: false)->public_id]), 'address'],
        'a payment method that does not exist' => [fn () => sendMyStockRequest(1, ['payment_method' => 'nowhere']), 'payment_method'],
    ]);

    it('refuses to pay from a wallet that does not cover the delivery', function () {
        $this->account = websiteTestAccount();
        websiteTestPurchase($this->account, $this->product, quantity: 10);
        websiteTestWallet($this->account, '50.00');
        $this->address = sendMyStockAddress($this->account);

        sendMyStockPost(1)->assertSessionHasErrors('payment_method');

        expect(sendMyStockBuckets()['reserved'])->toBe(0)
            ->and(sendMyStockWallet())->toBe('50.00');
    });
});

describe('cancelling it', function () {
    it('gives the units back and refunds the delivery charge while Banij is still packing', function () {
        $order = sendMyStockFulfil(sendMyStockPlaced(3), OrderFulfillmentStatus::Picking);

        expect(CancelPaidWholesaleOrder::cancellable($order))->toBeTrue();

        $this->actingAs($this->account->owner)
            ->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'I will collect it later.'])
            ->assertSessionHasNoErrors();

        $order->refresh();
        expect($order->status)->toBe(OrderStatus::Refunded)
            // The warehouse stops: nothing is packed or handed over for units given back.
            ->and($order->fulfillment_status)->toBe(OrderFulfillmentStatus::Cancelled)
            ->and(sendMyStockBuckets())->toBe(['available' => 10, 'reserved' => 0, 'processing' => 0, 'sold' => 0])
            ->and(sendMyStockWallet())->toBe('1000.00')
            ->and(RefundRequest::query()->sole()->allocation_type)->toBe(AllocationType::DeliveryCharge);
    });

    it('is closed once the parcel is packed', function () {
        $order = sendMyStockFulfil(sendMyStockPlaced(3), OrderFulfillmentStatus::ReadyForDispatch);

        expect(CancelPaidWholesaleOrder::cancellable($order))->toBeFalse();

        $this->actingAs($this->account->owner)
            ->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Too late.']);

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(sendMyStockBuckets()['reserved'])->toBe(3)
            ->and(sendMyStockWallet())->toBe('920.00');
    });
});

describe('sending it', function () {
    it('puts the units on their way at handover, and out of the Partner\'s stock once delivered', function () {
        $order = sendMyStockFulfil(sendMyStockPlaced(3), OrderFulfillmentStatus::ReadyForDispatch);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);

        sendMyStockDeliver($order, OrderDeliveryStatus::Shipped);

        expect(sendMyStockBuckets())->toBe(['available' => 7, 'reserved' => 0, 'processing' => 3, 'sold' => 0]);

        sendMyStockDeliver($order, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered);

        // Not sold: delivered to the Partner, so out of their stock at Banij.
        expect(sendMyStockBuckets())->toBe(['available' => 7, 'reserved' => 0, 'processing' => 0, 'sold' => 0]);

        $this->actingAs($this->account->owner)->get(route('catalog.mine'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.data.0.totals.sent_to_you', 3)
                ->where('products.data.0.totals.available', 7)
                ->where('products.data.0.totals.sold', 0));

        $events = array_column(
            $this->actingAs($this->account->owner)->getJson(route('catalog.mine.history', $this->product->slug))->assertOk()->json('data'),
            'event',
        );
        expect($events)->toBe(['sent_to_you', 'sent_out', 'held', 'bought']);
    });

    it('puts the units back in the Partner\'s stock when the courier brings the parcel back', function () {
        $order = sendMyStockFulfil(sendMyStockPlaced(3), OrderFulfillmentStatus::ReadyForDispatch);
        Shipment::create([
            'order_id' => $order->id,
            'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->firstOrFail()->id,
            'warehouse_id' => (Warehouse::query()->first() ?? Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]))->id,
            'status' => OrderCourierStatus::Assigned,
            'tracking_number' => 'SEND-'.Str::upper(Str::random(8)),
            'currency_code' => 'BDT',
            'delivery_charge' => Money::fromDecimal('80.00', Currency::BDT),
            'cod_amount' => Money::zero(Currency::BDT),
        ]);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);
        sendMyStockDeliver($order, OrderDeliveryStatus::Shipped);

        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::FailedDelivery, null, 'Nobody was at the address.');
        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle(testPlatformStaff(PlatformRole::OrderManager), $return, [$return->items()->sole()->public_id => ['restock' => 3, 'damaged' => 0]]);

        expect(sendMyStockBuckets())->toBe(['available' => 10, 'reserved' => 0, 'processing' => 0, 'sold' => 0]);
    });

    it('refunds an undelivered parcel as its delivery charge, the only thing paid', function () {
        $order = sendMyStockFulfil(sendMyStockPlaced(3), OrderFulfillmentStatus::ReadyForDispatch);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);
        sendMyStockDeliver($order, OrderDeliveryStatus::Shipped);
        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::FailedDelivery, null, 'Nobody was at the address.');

        $refund = app(RequestUndeliveredRefund::class)->handle(testPlatformStaff(PlatformRole::OrderManager), $order->refresh(), 'Never delivered.');

        expect($refund->refundRequest->allocation_type)->toBe(AllocationType::DeliveryCharge)
            ->and($refund->refundRequest->amount->toDecimal())->toBe('80.00');
    });

    it('refuses the handover when the units are no longer held', function () {
        $order = sendMyStockFulfil(sendMyStockPlaced(3), OrderFulfillmentStatus::ReadyForDispatch);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Gone in the test.');

        expect(fn () => sendMyStockDeliver($order, OrderDeliveryStatus::Shipped))->toThrow(InvalidArgumentException::class);

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::CourierAssigned);
    });

    it('allows no second source on a line already holding the Partner\'s own units', function () {
        $order = sendMyStockPlaced(3);

        expect(fn () => app(AllocateOrderLineSource::class)->handle($order->items()->sole(), AllocationSourceType::Warehouse, 'any', testPlatformStaff(PlatformRole::OrderManager), 'Trying a second source.'))
            ->toThrow(AllocationRefused::class, 'already has its stock set aside');
    });
});

/*
 * First the parcel, then the order (2026-12-17). The units were never taken out
 * of the Partner's stock, only held: they and the delivery charge go back.
 */
describe('cancelled while its parcel is booked', function () {
    beforeEach(function () {
        $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
        $this->order = sendMyStockPlaced(3);
        $this->parcel = Shipment::create([
            'order_id' => $this->order->id,
            'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->firstOrFail()->id,
            'warehouse_id' => PartnerStockCostLot::query()->firstOrFail()->warehouse_id,
            'status' => OrderCourierStatus::Assigned, 'tracking_number' => 'SEND-1', 'currency_code' => 'BDT',
            'delivery_charge' => Money::fromDecimal('80.00', Currency::BDT),
        ]);
        sendMyStockFulfil($this->order, OrderFulfillmentStatus::Processing);
        $this->order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);
        $this->order->moveCourierTo(OrderCourierStatus::Assigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);
        $this->cancel = fn (array $more = []) => $this->actingAs($this->staff)->post(route('admin.orders.cancellation.store', $this->order->public_id), ['reason' => 'The Partner asked us to keep the stock.', ...$more]);
    });

    it('is not the Partner\'s to cancel any more', function () {
        $this->actingAs($this->account->owner)->post(route('wholesale.orders.cancellation.store', $this->order->public_id), ['reason' => 'Changed my mind.'])->assertSessionHasErrors();

        expect($this->order->refresh()->cancelled_at)->toBeNull()
            ->and(sendMyStockBuckets())->toBe(['available' => 7, 'reserved' => 3, 'processing' => 0, 'sold' => 0]);
    });

    it('is cancelled by staff with its parcel, the units and the charge back once', function (bool $byCourier) {
        expect(sendMyStockWallet())->toBe('920.00');

        if ($byCourier) {
            app(RecordManualCourierStatusUpdate::class)->handle($this->parcel, OrderCourierStatus::Cancelled, $this->staff, 'Cancelled with the courier.');
        } else {
            ($this->cancel)()->assertSessionHasErrors('parcel_cancelled');
        }

        ($this->cancel)($byCourier ? [] : ['parcel_cancelled' => true])->assertSessionHasNoErrors();
        ($this->cancel)();

        expect($this->order->refresh()->stage)->toBe(OrderStage::Cancelled)
            ->and($this->order->cancelled_at)->not->toBeNull()
            ->and($this->parcel->refresh()->status)->toBe(OrderCourierStatus::Cancelled)
            ->and(sendMyStockWallet())->toBe('1000.00')
            ->and(sendMyStockBuckets())->toBe(['available' => 10, 'reserved' => 0, 'processing' => 0, 'sold' => 0])
            ->and(CourierReturn::query()->where('status', 'waiting_for_parcel')->count())->toBe(0);
    })->with(['the courier cancelled it' => true, 'staff cancelled it there' => false]);
});
