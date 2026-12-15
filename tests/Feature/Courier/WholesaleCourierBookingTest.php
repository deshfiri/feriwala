<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Courier\Actions\ApplyCourierStatus;
use App\Domain\Courier\Actions\BookSteadfastShipment;
use App\Domain\Courier\Actions\BookWithDefaultCourier;
use App\Domain\Courier\Actions\ConfigureCourierAccount;
use App\Domain\Courier\Enums\CourierBookingStatus;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Enums\ShipmentStatusChangeSource;
use App\Domain\Courier\Exceptions\CourierBookingRefused;
use App\Domain\Courier\Models\CourierBookingAttempt;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Models\Order;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A wholesale order's parcel, booked with every courier Banij uses the way a
 * storefront order's is (found 2026-12-16: every courier refused it, so a paid
 * wholesale order could never move on from Confirmed). Every courier answer is
 * faked: nothing here reaches a courier.
 */

require_once __DIR__.'/ShipmentLabelFixtures.php';
require_once __DIR__.'/../Orders/WholesaleOpsFixtures.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = websiteTestAccount();
    $this->stock = wholesaleOpsStock();
    Http::preventStrayRequests();
    shipmentLabelEnableSteadfast();
});

function wholesaleCourierPaid(int $quantity = 2): Order
{
    return wholesaleOpsPayOnline(wholesaleOpsOrder(test()->account, test()->stock, $quantity));
}

/** @param array<string, string> $keys */
function wholesaleCourierDefault(CourierProviderCode $courier, array $keys): void
{
    app(ConfigureCourierAccount::class)->handle(test()->admin, $courier, true, false, $keys);
    app(ConfigureCourierAccount::class)->makeDefault(test()->admin, $courier);
}

function wholesaleCourierSteadfastSays(Order $order): void
{
    Http::fake([SHIPMENT_LABEL_STEADFAST.'/create_order' => Http::response(shipmentLabelSteadfastCreated($order))]);
}

describe('booking', function () {
    it('books a paid wholesale order with Steadfast: the address\'s own contact, nothing to collect, its tracking kept', function () {
        $order = wholesaleCourierPaid();
        wholesaleCourierSteadfastSays($order);

        $this->actingAs($this->admin)
            ->post(route('admin.orders.courier-booking.store', $order->public_id))
            ->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request) => $request['invoice'] === $order->reference
            && $request['recipient_name'] === 'Karim Receiver'
            && $request['recipient_phone'] === '01911111111'
            && str_contains((string) $request['recipient_address'], 'House 12, Road 5')
            && str_contains((string) $request['recipient_address'], 'Mirpur')
            && (float) $request['cod_amount'] === 0.0);

        $shipment = Shipment::query()->where('order_id', $order->id)->sole();

        expect($shipment->external_id)->toBe('1424107')
            ->and($shipment->tracking_number)->toBe('15BAEB8A')
            ->and($shipment->cod_amount->toDecimal())->toBe('0.00')
            // The charge the order was placed with, never a new one.
            ->and($shipment->delivery_charge->toDecimal())->toBe('100.00')
            // Its label is made with the booking, and names the same person.
            ->and($shipment->currentLabel?->recipient_name)->toBe('Karim Receiver')
            ->and($shipment->currentLabel?->is_prepaid)->toBeTrue();
    });

    it('books it with Pathao, RedX and Carrybee, whichever is the default', function (CourierProviderCode $courier, array $keys, array $answers, string $tracking) {
        $order = wholesaleCourierPaid();
        wholesaleCourierDefault($courier, $keys);
        Http::fake(array_map(fn (array $body) => Http::response($body), $answers));

        $attempt = app(BookWithDefaultCourier::class)->handle($order, $this->admin);
        $shipment = Shipment::query()->where('order_id', $order->id)->sole();

        expect($attempt->status)->toBe(CourierBookingStatus::Booked)
            ->and($shipment->courierProvider->code)->toBe($courier)
            ->and($shipment->tracking_number)->toBe($tracking)
            ->and($shipment->cod_amount->toDecimal())->toBe('0.00');
    })->with([
        'Pathao' => [
            CourierProviderCode::Pathao,
            ['client_id' => 'pathao-id', 'client_secret' => 'pathao-secret-key', 'username' => 'me@example.test', 'password' => 'pathao-pass', 'store_id' => '149'],
            [
                '*/aladdin/api/v1/issue-token' => ['access_token' => 'pathao-token', 'expires_in' => 3600],
                '*/aladdin/api/v1/city-list' => ['data' => ['data' => [['city_id' => 1, 'city_name' => 'Dhaka']]]],
                '*/aladdin/api/v1/cities/1/zone-list' => ['data' => ['data' => [['zone_id' => 52, 'zone_name' => 'Mirpur']]]],
                '*/aladdin/api/v1/zones/52/area-list' => ['data' => ['data' => []]],
                '*/aladdin/api/v1/orders' => ['data' => ['consignment_id' => 'DL121224VS8TTJ', 'order_status' => 'Pending', 'delivery_fee' => 80]],
            ],
            'DL121224VS8TTJ',
        ],
        'RedX' => [
            CourierProviderCode::Redx,
            ['access_token' => 'redx-token-key', 'pickup_store_id' => ''],
            ['*/areas*' => ['areas' => [['id' => 7, 'name' => 'Mirpur']]], '*/parcel' => ['tracking_id' => '25A223SU17V6CH']],
            '25A223SU17V6CH',
        ],
        'Carrybee' => [
            CourierProviderCode::Carrybee,
            ['client_id' => 'cb-id', 'client_secret' => 'cb-secret-key', 'client_context' => 'cb-context-key', 'store_id' => 'S9'],
            [
                '*/api/v2/address-details' => ['data' => ['city_id' => 1, 'zone_id' => 3]],
                '*/api/v2/orders' => ['data' => ['order' => ['consignment_id' => 'CB2512040001', 'delivery_fee' => 70]]],
            ],
            'CB2512040001',
        ],
    ]);

    it('tells the courier what a wholesale parcel really weighs', function () {
        $this->stock->product->forceFill(['shipping_weight_grams' => 750])->save();
        $order = wholesaleCourierPaid(quantity: 10);
        wholesaleCourierDefault(CourierProviderCode::Redx, ['access_token' => 'redx-token-key', 'pickup_store_id' => '']);
        Http::fake(['*/areas*' => Http::response(['areas' => [['id' => 7, 'name' => 'Mirpur']]]), '*/parcel' => Http::response(['tracking_id' => 'RX-1'])]);

        app(BookWithDefaultCourier::class)->handle($order, $this->admin);

        // Ten units of 750 g: 7,500 g, not the half kilogram a small parcel is taken to weigh.
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/parcel') && (int) $request['parcel_weight'] === 7500);
    });

    it('refuses, saying why and calling nobody', function (Closure $prepare, string $message) {
        Http::fake();
        $order = $prepare->call($this);

        $this->actingAs($this->admin)
            ->post(route('admin.orders.courier-booking.store', $order->public_id))
            ->assertSessionHasErrors('courier');

        expect(session('errors')->first('courier'))->toContain($message)
            ->and(CourierBookingAttempt::query()->count())->toBe(0);
        Http::assertNothingSent();
    })->with([
        // Staff may confirm an order nobody has paid for; its goods never leave on that.
        'nobody has paid for it' => [function () {
            $order = wholesaleOpsOrder($this->account, $this->stock);
            $order->forceFill(['fulfillment_status' => OrderFulfillmentStatus::SourceAllocationPending])->save();

            return $order;
        }, 'has not been paid'],
        'it is kept at Banij Warehouse' => [fn () => wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2, [
            'wholesale_destination' => WholesaleDestination::Warehouse, 'shipping_address' => null,
        ])), 'kept at Banij Warehouse'],
        'it is on hold' => [function () {
            $order = wholesaleCourierPaid();
            app(HoldOrder::class)->handle($order, $this->admin, 'Checking the address first.');

            return $order->refresh();
        }, 'Confirm this order'],
        'it is another kind of order' => [fn () => Order::factory()->create(['source' => OrderSource::ManualEntry]), 'storefront and wholesale'],
    ]);

    it('never books the same order twice', function () {
        $order = wholesaleCourierPaid();
        wholesaleCourierSteadfastSays($order);

        app(BookSteadfastShipment::class)->handle($order, $this->admin);

        expect(fn () => app(BookSteadfastShipment::class)->handle($order->refresh(), $this->admin))
            ->toThrow(CourierBookingRefused::class, 'already booked')
            ->and(shipmentLabelBookingCalls())->toBe(1)
            ->and(Shipment::query()->where('order_id', $order->id)->count())->toBe(1);
    });

    it('may be tried again after a refusal, but not after an answer that was lost', function () {
        $order = wholesaleCourierPaid();
        $answers = [
            fn () => Http::response(['message' => 'The given data was invalid.'], 422),
            fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        ];
        Http::fake([SHIPMENT_LABEL_STEADFAST.'/create_order' => function () use (&$answers) {
            return array_shift($answers)();
        }]);

        $refused = app(BookSteadfastShipment::class)->handle($order, $this->admin);
        $lost = app(BookSteadfastShipment::class)->handle($order->refresh(), $this->admin);

        expect($refused->status)->toBe(CourierBookingStatus::Failed)
            ->and($refused->failure_message)->not->toBeEmpty()
            ->and($lost->status)->toBe(CourierBookingStatus::Uncertain)
            ->and(fn () => app(BookSteadfastShipment::class)->handle($order->refresh(), $this->admin))
            ->toThrow(CourierBookingRefused::class, 'unknown outcome');
    });
});

describe('the steps', function () {
    it('gives the order page what it needs to book on the way to Processing, then moves it', function () {
        $order = wholesaleCourierPaid();

        expect($order->stage)->toBe(OrderStage::Confirmed);

        $this->actingAs($this->admin)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order_steps.timeline.next_action.key', 'start_processing')
                ->where('order_steps.timeline.booking.may_book', true)
                ->where('order_steps.courier.can.book', true)
                ->where('order_steps.courier.enabled', true)
                ->where('order_steps.courier.urls.book', route('admin.orders.courier-booking.store', $order->public_id)));

        wholesaleCourierSteadfastSays($order);
        $this->post(route('admin.orders.courier-booking.store', $order->public_id))->assertSessionHasNoErrors();
        $this->post(route('admin.orders.steps.advance', [$order->public_id, 'start_processing']))->assertSessionHasNoErrors();

        expect($order->refresh()->stage)->toBe(OrderStage::Processing);
    });

    it('books and moves it from the orders list too', function () {
        $order = wholesaleCourierPaid();
        wholesaleCourierSteadfastSays($order);

        $this->actingAs($this->admin)
            ->post(route('admin.orders.bulk.steps'), ['steps' => [$order->public_id => 'start_processing']])
            ->assertInertiaFlash('bulk_result.changed', 1)
            ->assertInertiaFlash('bulk_result.refused', []);

        expect($order->refresh()->stage)->toBe(OrderStage::Processing);
    });

    it('offers no courier on an order kept at Banij Warehouse', function () {
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2, [
            'wholesale_destination' => WholesaleDestination::Warehouse, 'shipping_address' => null,
        ]));

        $this->actingAs($this->admin)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order_steps.courier', null));
    });
});

it('leaves an order whose parcel staff recorded by hand as it was: nothing to book, its steps go on', function () {
    $order = wholesaleCourierPaid();
    shipmentLabelManual($order, cod: null);

    $this->actingAs($this->admin)->get(route('admin.orders.show', $order->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('order_steps.courier', null)
            ->where('order_steps.timeline.booking.has_label', true));
    $this->post(route('admin.orders.steps.advance', [$order->public_id, 'start_processing']))->assertSessionHasNoErrors();

    expect($order->refresh()->stage)->toBe(OrderStage::Processing);
});

describe('following the parcel', function () {
    it('moves the order with the courier\'s own word, and shows the business where its parcel is', function () {
        $order = wholesaleCourierPaid();
        wholesaleCourierSteadfastSays($order);
        app(BookSteadfastShipment::class)->handle($order, $this->admin);

        foreach (['start_processing', 'mark_packed'] as $step) {
            $this->actingAs($this->admin)->post(route('admin.orders.steps.advance', [$order->public_id, $step]))->assertSessionHasNoErrors();
        }

        $shipment = Shipment::query()->where('order_id', $order->id)->sole();
        $says = fn (string $raw) => app(ApplyCourierStatus::class)->handle($shipment->refresh(), CourierProviderCode::Pathao, $raw, ShipmentStatusChangeSource::Webhook);

        $says('in-transit');
        expect($order->refresh()->stage)->toBe(OrderStage::Shipped);
        $says('assigned-for-delivery');
        expect($order->refresh()->stage)->toBe(OrderStage::OutForDelivery);
        $says('delivered');
        expect($order->refresh()->stage)->toBe(OrderStage::Delivered)
            // Told twice, moved once.
            ->and($says('delivered'))->toBeFalse();

        $page = $this->actingAs($this->account->owner)->get(route('wholesale.orders.show', $order->public_id));

        $page->assertInertia(fn (Assert $page) => $page
            ->where('courier.name', 'Steadfast Courier')
            ->where('courier.tracking_number', '15BAEB8A')
            ->where('courier.status', 'delivered')
            ->missing('courier.charge')
            ->missing('courier.raw_status'));
        expect(json_encode($page->viewData('page')))->not->toContain('Banij Tejgaon Hub');
    });
});
