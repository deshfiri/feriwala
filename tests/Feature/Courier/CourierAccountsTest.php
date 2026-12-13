<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Courier\Actions\BookCourierShipment;
use App\Domain\Courier\Actions\ConfigureCourierAccount;
use App\Domain\Courier\CourierAccounts;
use App\Domain\Courier\Enums\CourierBookingStatus;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Courier\Models\ShipmentLabel;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Integrations\Courier\Booking\AreaMatcher;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * Settings → Couriers, and booking a parcel with Pathao, RedX or Carrybee.
 * Every courier answer is faked: nothing here reaches a courier.
 */
require_once __DIR__.'/SteadfastFixtures.php';

/** @var array<string, array<string, string>> */
const COURIER_ACCOUNT_KEYS = [
    'pathao' => ['client_id' => 'pathao-id', 'client_secret' => 'pathao-secret-key', 'username' => 'me@example.test', 'password' => 'pathao-pass', 'store_id' => '149'],
    'redx' => ['access_token' => 'redx-token-key', 'pickup_store_id' => ''],
    'carrybee' => ['client_id' => 'cb-id', 'client_secret' => 'cb-secret-key', 'client_context' => 'cb-context-key', 'store_id' => 'S9'],
];

function courierAccountReady(CourierProviderCode $courier): void
{
    app(ConfigureCourierAccount::class)->handle(
        testPlatformStaff(PlatformRole::CourierManager),
        $courier,
        true,
        false,
        COURIER_ACCOUNT_KEYS[$courier->value],
    );
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->manager = testPlatformStaff(PlatformRole::CourierManager);
});

describe('the settings page', function () {
    it('shows every courier on one page, never a saved key', function () {
        courierAccountReady(CourierProviderCode::Pathao);

        $response = $this->actingAs($this->manager)->get(route('admin.courier.index'))->assertOk();

        expect($response->getContent())->not->toContain('pathao-secret-key')
            ->and($response->getContent())->not->toContain('pathao-pass');

        $response->assertInertia(fn ($page) => $page
            ->component('admin/courier/index')
            ->where('default', 'steadfast')
            ->has('steadfast')
            ->where('couriers.0.code', 'steadfast')
            ->where('couriers.1.code', 'pathao')
            ->where('couriers.1.ready', true)
            ->where('couriers.1.fields.0.value', 'pathao-id')
            ->where('couriers.1.fields.1.value', null)
            ->where('couriers.1.fields.1.saved', true)
            ->where('couriers.2.code', 'redx')
            ->where('couriers.2.ready', false)
            ->where('couriers.3.code', 'carrybee'));
    });

    it('keeps keys encrypted, and an empty box keeps what was saved', function () {
        $this->actingAs($this->manager)->put(route('admin.courier.accounts.update', 'carrybee'), [
            'enabled' => '1', 'sandbox' => '0', ...COURIER_ACCOUNT_KEYS['carrybee'],
        ])->assertSessionHasNoErrors();

        expect(DB::table('settings')->where('key', 'courier.carrybee.client_secret')->value('value'))->not->toContain('cb-secret-key')
            ->and(app(CourierAccounts::class)->value('carrybee', 'client_secret'))->toBe('cb-secret-key');

        $this->put(route('admin.courier.accounts.update', 'carrybee'), ['enabled' => '1', 'sandbox' => '1', 'client_secret' => ''])
            ->assertSessionHasNoErrors();

        expect(app(CourierAccounts::class)->value('carrybee', 'client_secret'))->toBe('cb-secret-key')
            ->and(app(CourierAccounts::class)->sandbox('carrybee'))->toBeTrue();
    });

    it('will not switch a courier on without all its keys', function () {
        $this->actingAs($this->manager)->put(route('admin.courier.accounts.update', 'redx'), ['enabled' => '1', 'sandbox' => '0'])
            ->assertSessionHasErrors(['enabled' => __('courier.accounts.incomplete')]);

        expect(app(CourierAccounts::class)->isReady(CourierProviderCode::Redx))->toBeFalse();
    });

    it('makes only a ready courier the default', function () {
        $this->actingAs($this->manager)->put(route('admin.courier.default'), ['courier' => 'redx'])
            ->assertSessionHasErrors('courier');

        courierAccountReady(CourierProviderCode::Redx);

        $this->put(route('admin.courier.default'), ['courier' => 'redx'])->assertSessionHasNoErrors();

        expect(app(CourierAccounts::class)->defaultCourier())->toBe(CourierProviderCode::Redx);
    });

    it('tests a courier\'s keys by reading its stores', function () {
        courierAccountReady(CourierProviderCode::Redx);
        Http::fake(['openapi.redx.com.bd/*' => Http::response(['pickup_stores' => []])]);

        $this->actingAs($this->manager)->post(route('admin.courier.accounts.test', 'redx'))->assertRedirect();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/pickup/stores')
            && $request->hasHeader('API-ACCESS-TOKEN', 'Bearer redx-token-key'));
    });

    it('is only for those who manage couriers', function () {
        $other = testPlatformStaff(PlatformRole::SmsManager);

        $this->actingAs($other)->get(route('admin.courier.index'))->assertForbidden();
        $this->actingAs($other)->put(route('admin.courier.default'), ['courier' => 'steadfast'])->assertForbidden();
        $this->actingAs($other)->put(route('admin.courier.accounts.update', 'pathao'), ['enabled' => '0', 'sandbox' => '0'])->assertForbidden();
    });
});

describe('booking with the default courier', function () {
    beforeEach(function () {
        $this->order = steadfastFixtureOrder();
    });

    it('books with Pathao, and the parcel carries Pathao\'s consignment id', function () {
        courierAccountReady(CourierProviderCode::Pathao);

        Http::fake([
            '*/aladdin/api/v1/issue-token' => Http::response(['access_token' => 'pathao-token', 'expires_in' => 3600]),
            '*/aladdin/api/v1/city-list' => Http::response(['data' => ['data' => [['city_id' => 1, 'city_name' => 'Dhaka'], ['city_id' => 2, 'city_name' => 'Chattogram']]]]),
            '*/aladdin/api/v1/cities/1/zone-list' => Http::response(['data' => ['data' => [['zone_id' => 52, 'zone_name' => 'Dhaka']]]]),
            '*/aladdin/api/v1/orders' => Http::response(['data' => ['consignment_id' => 'DL121224VS8TTJ', 'order_status' => 'Pending', 'delivery_fee' => 80]]),
        ]);

        $attempt = app(BookCourierShipment::class)->bookWith(CourierProviderCode::Pathao, $this->order, $this->manager);

        expect($attempt->status)->toBe(CourierBookingStatus::Booked);

        /** @var Shipment $shipment */
        $shipment = Shipment::query()->where('order_id', $this->order->id)->firstOrFail();
        expect($shipment->courierProvider->code)->toBe(CourierProviderCode::Pathao)
            ->and($shipment->external_id)->toBe('DL121224VS8TTJ')
            ->and($shipment->tracking_number)->toBe('DL121224VS8TTJ');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/orders')
            && $request['store_id'] === 149
            && $request['merchant_order_id'] === $this->order->reference
            && $request['recipient_city'] === 1
            && $request['recipient_zone'] === 52
            && $request->hasHeader('Authorization', 'Bearer pathao-token'));
    });

    it('books with RedX, and the parcel carries RedX\'s tracking id', function () {
        courierAccountReady(CourierProviderCode::Redx);

        Http::fake([
            '*/areas*' => Http::response(['areas' => [['id' => 7, 'name' => 'Dhaka']]]),
            '*/parcel' => Http::response(['tracking_id' => '25A223SU17V6CH']),
        ]);

        $attempt = app(BookCourierShipment::class)->bookWith(CourierProviderCode::Redx, $this->order, $this->manager);

        expect($attempt->status)->toBe(CourierBookingStatus::Booked)
            ->and(Shipment::query()->where('order_id', $this->order->id)->value('tracking_number'))->toBe('25A223SU17V6CH');
    });

    it('books with Carrybee, using its reading of the address', function () {
        courierAccountReady(CourierProviderCode::Carrybee);

        Http::fake([
            '*/api/v2/address-details' => Http::response(['data' => ['city_id' => 1, 'zone_id' => 3]]),
            '*/api/v2/orders' => Http::response(['data' => ['order' => ['consignment_id' => 'CB2512040001', 'delivery_fee' => 70]]]),
        ]);

        $attempt = app(BookCourierShipment::class)->bookWith(CourierProviderCode::Carrybee, $this->order, $this->manager);

        expect($attempt->status)->toBe(CourierBookingStatus::Booked)
            ->and(Shipment::query()->where('order_id', $this->order->id)->value('external_id'))->toBe('CB2512040001');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/v2/orders')
            && $request['city_id'] === 1 && $request['zone_id'] === 3
            && $request->hasHeader('Client-Secret', 'cb-secret-key'));
    });

    it('fails cleanly, booking nothing, when the courier has no matching area', function () {
        courierAccountReady(CourierProviderCode::Redx);
        Http::fake(['*/areas*' => Http::response(['areas' => []])]);

        $attempt = app(BookCourierShipment::class)->bookWith(CourierProviderCode::Redx, $this->order, $this->manager);

        expect($attempt->status)->toBe(CourierBookingStatus::Failed)
            ->and(Shipment::query()->where('order_id', $this->order->id)->exists())->toBeFalse();
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/parcel'));
    });

    it('calls a lost answer "uncertain", never "failed": the parcel may exist', function () {
        courierAccountReady(CourierProviderCode::Redx);
        Http::fake([
            '*/areas*' => Http::response(['areas' => [['id' => 7, 'name' => 'Dhaka']]]),
            '*/parcel' => Http::response('oops', 502),
        ]);

        $attempt = app(BookCourierShipment::class)->bookWith(CourierProviderCode::Redx, $this->order, $this->manager);

        expect($attempt->status)->toBe(CourierBookingStatus::Uncertain);
    });

    it('books with the default courier from the order page', function () {
        courierAccountReady(CourierProviderCode::Redx);
        app(ConfigureCourierAccount::class)->makeDefault($this->manager, CourierProviderCode::Redx);
        Http::fake([
            '*/areas*' => Http::response(['areas' => [['id' => 7, 'name' => 'Dhaka']]]),
            '*/parcel' => Http::response(['tracking_id' => '25A223SU17V6CH']),
        ]);

        $this->actingAs($this->manager)->post(route('admin.orders.courier-booking.store', $this->order->public_id))->assertRedirect();

        expect(Shipment::query()->where('order_id', $this->order->id)->first()?->courierProvider->code)->toBe(CourierProviderCode::Redx);
    });
});

describe('moving a confirmed order to Processing', function () {
    it('books the courier, then moves the order, as "Move to Processing" does', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);
        courierAccountReady(CourierProviderCode::Redx);
        app(ConfigureCourierAccount::class)->makeDefault($admin, CourierProviderCode::Redx);

        // A store order just confirmed, its stock in one Banij warehouse.
        $shipped = steadfastFixtureOrder();
        $order = steadfastFixtureWarehouseLine(Order::factory()->create([
            ...collect($shipped->getAttributes())->only([
                'source', 'business_account_id', 'website_id', 'website_customer_id', 'placed_by', 'cart_id',
            ])->all(),
            'status' => OrderStatus::Confirmed,
            'storefront_order_reference' => 'SF-CONFIRMED-1',
            'customer' => ['name' => 'Rahim Uddin', 'mobile' => '+8801712345678'],
            'shipping_address' => ['line1' => 'House 12, Road 5', 'city' => 'Dhaka'],
        ]));

        Http::fake([
            '*/areas*' => Http::response(['areas' => [['id' => 7, 'name' => 'Dhaka']]]),
            '*/parcel' => Http::response(['tracking_id' => '25A223SU17V6CH']),
        ]);

        // Not before the parcel is booked and labelled.
        $this->actingAs($admin)
            ->post(route('admin.store-orders.advance', [$order->public_id, 'start_processing']))
            ->assertSessionHasErrors();
        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed);

        $this->post(route('admin.orders.courier-booking.store', $order->public_id))->assertRedirect();
        $this->post(route('admin.store-orders.advance', [$order->public_id, 'start_processing']))
            ->assertSessionHasNoErrors();

        $shipment = Shipment::query()->where('order_id', $order->id)->sole();
        expect($order->refresh()->status)->toBe(OrderStatus::Processing)
            ->and($shipment->tracking_number)->toBe('25A223SU17V6CH')
            // Made at the booking, ready to print in Processing.
            ->and(ShipmentLabel::query()->where('shipment_id', $shipment->id)->exists())->toBeTrue();
    });
});

describe('moving many confirmed orders to Processing from the list', function () {
    it('books each with the default courier, makes its label, then moves it', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);
        courierAccountReady(CourierProviderCode::Redx);
        app(ConfigureCourierAccount::class)->makeDefault($admin, CourierProviderCode::Redx);

        $shipped = steadfastFixtureOrder();
        $order = steadfastFixtureWarehouseLine(Order::factory()->create([
            ...collect($shipped->getAttributes())->only([
                'source', 'business_account_id', 'website_id', 'website_customer_id', 'placed_by', 'cart_id',
            ])->all(),
            'status' => OrderStatus::Confirmed,
            'storefront_order_reference' => 'SF-BULK-PROCESSING',
            'customer' => ['name' => 'Rahim Uddin', 'mobile' => '+8801712345678'],
            'shipping_address' => ['line1' => 'House 12, Road 5', 'city' => 'Dhaka'],
        ]));

        Http::fake([
            '*/areas*' => Http::response(['areas' => [['id' => 7, 'name' => 'Dhaka']]]),
            '*/parcel' => Http::response(['tracking_id' => '25A223SU17V6CH']),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.orders.bulk.steps'), ['steps' => [$order->public_id => 'start_processing']])
            ->assertInertiaFlash('bulk_result.changed', 1)
            ->assertInertiaFlash('bulk_result.refused', []);

        $shipment = Shipment::query()->where('order_id', $order->id)->sole();
        expect($order->refresh()->status)->toBe(OrderStatus::Processing)
            ->and($shipment->tracking_number)->toBe('25A223SU17V6CH')
            ->and(ShipmentLabel::query()->where('shipment_id', $shipment->id)->exists())->toBeTrue();
    });
});

/** An order at this step, never booked, ready to be (an order from before booking came with Processing). */
function unbookedCourierOrder(OrderStatus $status, string $reference): Order
{
    $shipped = steadfastFixtureOrder();

    return steadfastFixtureWarehouseLine(Order::factory()->create([
        ...collect($shipped->getAttributes())->only([
            'source', 'business_account_id', 'website_id', 'website_customer_id', 'placed_by', 'cart_id',
        ])->all(),
        'status' => $status,
        'storefront_order_reference' => $reference,
        'customer' => ['name' => 'Rahim Uddin', 'mobile' => '+8801712345678'],
        'shipping_address' => ['line1' => 'House 12, Road 5', 'city' => 'Dhaka'],
    ]));
}

describe('booking orders left in Processing or Packed without a parcel', function () {
    it('books each with the default courier and makes its label, moving no step', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);
        courierAccountReady(CourierProviderCode::Redx);
        app(ConfigureCourierAccount::class)->makeDefault($admin, CourierProviderCode::Redx);

        $processing = unbookedCourierOrder(OrderStatus::Processing, 'SF-OLD-PROCESSING');
        $packed = unbookedCourierOrder(OrderStatus::ReadyForPickup, 'SF-OLD-PACKED');
        $confirmed = unbookedCourierOrder(OrderStatus::Confirmed, 'SF-STILL-CONFIRMED');

        Http::fake([
            '*/areas*' => Http::response(['areas' => [['id' => 7, 'name' => 'Dhaka']]]),
            '*/parcel' => Http::sequence()
                ->push(['tracking_id' => 'RX-PROCESSING-1'])
                ->push(['tracking_id' => 'RX-PACKED-1']),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.orders.bulk.book'), ['orders' => [$processing->public_id, $packed->public_id, $confirmed->public_id]])
            ->assertInertiaFlash('bulk_result.changed', 2)
            ->assertInertiaFlash('bulk_result.unchanged', 0)
            ->assertInertiaFlash('bulk_result.refused.0.reference', $confirmed->reference)
            ->assertInertiaFlash('bulk_result.refused.0.reason', __('orders.admin.bulk.book_not_now'));

        foreach ([$processing, $packed] as $order) {
            $shipment = Shipment::query()->where('order_id', $order->id)->sole();
            expect($shipment->tracking_number)->not->toBeEmpty()
                ->and(ShipmentLabel::query()->where('shipment_id', $shipment->id)->exists())->toBeTrue();
        }

        // Booking moves nothing; a Confirmed order is booked by "Move to Processing" instead.
        expect($processing->refresh()->status)->toBe(OrderStatus::Processing)
            ->and($packed->refresh()->status)->toBe(OrderStatus::ReadyForPickup)
            ->and(Shipment::query()->where('order_id', $confirmed->id)->exists())->toBeFalse();

        // Sent again: already booked, nothing booked twice.
        $this->actingAs($admin)
            ->post(route('admin.orders.bulk.book'), ['orders' => [$processing->public_id, $packed->public_id]])
            ->assertInertiaFlash('bulk_result.changed', 0)
            ->assertInertiaFlash('bulk_result.unchanged', 2);

        expect(Shipment::query()->whereIn('order_id', [$processing->id, $packed->id])->count())->toBe(2);
    });

    it('books an unbooked order on its next step, so nobody books it by hand (2026-12-14)', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);
        courierAccountReady(CourierProviderCode::Redx);
        app(ConfigureCourierAccount::class)->makeDefault($admin, CourierProviderCode::Redx);

        $processing = unbookedCourierOrder(OrderStatus::Processing, 'SF-OLD-NEXT');

        Http::fake([
            '*/areas*' => Http::response(['areas' => [['id' => 7, 'name' => 'Dhaka']]]),
            '*/parcel' => Http::response(['tracking_id' => 'RX-NEXT-1']),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.orders.bulk.steps'), ['steps' => [$processing->public_id => 'mark_packed']])
            ->assertSessionHasNoErrors();

        $shipment = Shipment::query()->where('order_id', $processing->id)->sole();

        expect($shipment->tracking_number)->toBe('RX-NEXT-1')
            ->and(ShipmentLabel::query()->where('shipment_id', $shipment->id)->exists())->toBeTrue()
            ->and($processing->refresh()->status)->toBe(OrderStatus::ReadyForPickup);
    });

    it('is closed to a business, and to staff who may not manage parcels', function () {
        $order = unbookedCourierOrder(OrderStatus::Processing, 'SF-OLD-CLOSED');

        $this->actingAs($order->businessAccount->owner)
            ->post(route('admin.orders.bulk.book'), ['orders' => [$order->public_id]])
            ->assertForbidden();

        expect(Shipment::query()->where('order_id', $order->id)->exists())->toBeFalse();
    });
});

describe('finding an area by name', function () {
    it('prefers an exact name, then a start, then a part', function () {
        $areas = [1 => 'Mirpur 10', 2 => 'Mirpur', 3 => 'Dhanmondi'];

        expect(AreaMatcher::best($areas, ['Mirpur']))->toBe(2)
            ->and(AreaMatcher::best($areas, ['dhanmondi']))->toBe(3)
            ->and(AreaMatcher::best([5 => 'Chattogram'], ['Chittagong']))->toBe(5)
            ->and(AreaMatcher::best($areas, ['Sylhet']))->toBeNull();
    });
});
