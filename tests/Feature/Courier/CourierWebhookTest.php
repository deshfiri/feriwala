<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Courier\Actions\CreateShipmentFromAllocations;
use App\Domain\Courier\Actions\RotateCourierWebhookSecret;
use App\Domain\Courier\CourierAccounts;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * Status callbacks from Pathao, RedX and Carrybee. The bodies are the shapes
 * their merchant panels and published plugins send.
 */
require_once __DIR__.'/SteadfastFixtures.php';

const COURIER_HOOK_PATHAO_ACK = 'f3992ecc-59da-4cbe-a049-a13da2018d51';
const COURIER_HOOK_CARRYBEE_ACK = '40489fe0-9386-4fc9-8e92-2b2fcb9d451c';

/**
 * A parcel booked with this courier, as booking leaves it: assigned.
 */
function courierHookShipment(CourierProviderCode $courier, string $parcelId = 'DL121224VS8TTJ'): Shipment
{
    CourierProvider::query()->where('code', $courier->value)->update(['is_enabled' => true]);

    $shipment = app(CreateShipmentFromAllocations::class)->handle(
        steadfastFixtureOrder(),
        $courier,
        Money::fromDecimal('70.00', Currency::BDT),
        [[]],
        testPlatformStaff(PlatformRole::CourierManager),
        $parcelId,
        Money::fromDecimal('1000.00', Currency::BDT),
    );

    $shipment->forceFill(['external_id' => $parcelId])->save();

    return $shipment->refresh();
}

function courierHookSecret(CourierProviderCode $courier): string
{
    return app(RotateCourierWebhookSecret::class)->handle(testPlatformStaff(PlatformRole::CourierManager), $courier);
}

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function courierHookPost(string $courier, array $body, array $headers = [], array $query = []): TestResponse
{
    return test()->postJson(route('webhooks.courier', ['courier' => $courier, ...$query]), $body, $headers);
}

/**
 * @return array<string, mixed>
 */
function courierHookPathao(Shipment $shipment, string $event, string $at = '2026-12-04 10:00:00'): array
{
    return [
        'consignment_id' => $shipment->external_id,
        'merchant_order_id' => $shipment->order->reference,
        'event' => $event,
        'updated_at' => $at,
        'store_id' => 12345,
    ];
}

/**
 * @return array<string, mixed>
 */
function courierHookRedx(Shipment $shipment, string $status, string $at): array
{
    return [
        'tracking_number' => $shipment->external_id,
        'invoice_number' => $shipment->order->reference,
        'status' => $status,
        'message_en' => 'Parcel update',
        'message_bn' => 'পার্সেল আপডেট',
        'timestamp' => $at,
    ];
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

describe('Pathao', function () {
    beforeEach(function () {
        $this->shipment = courierHookShipment(CourierProviderCode::Pathao);
        $this->secret = courierHookSecret(CourierProviderCode::Pathao);
        $this->headers = ['X-Pathao-Signature' => $this->secret];
    });

    it('answers Pathao\'s link check with 202 and its header, changing nothing', function () {
        courierHookPost('pathao', ['event' => 'webhook_integration'])
            ->assertStatus(202)
            ->assertHeader('X-Pathao-Merchant-Webhook-Integration-Secret', COURIER_HOOK_PATHAO_ACK);

        expect(DB::table('courier_webhook_receipts')->count())->toBe(0);
    });

    it('refuses an update without the secret, or with a wrong one', function () {
        courierHookPost('pathao', courierHookPathao($this->shipment, 'order.delivered'))->assertUnauthorized();
        courierHookPost('pathao', courierHookPathao($this->shipment, 'order.delivered'), ['X-Pathao-Signature' => 'wrong'])->assertUnauthorized();

        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::Assigned)
            ->and(DB::table('courier_webhook_receipts')->count())->toBe(0);
    });

    it('moves the parcel and the order step by step, to delivered', function () {
        courierHookPost('pathao', courierHookPathao($this->shipment, 'order.picked', '2026-12-04 10:00'), $this->headers)
            ->assertStatus(202)
            ->assertHeader('X-Pathao-Merchant-Webhook-Integration-Secret', COURIER_HOOK_PATHAO_ACK);
        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::PickedUp);

        courierHookPost('pathao', courierHookPathao($this->shipment, 'order.in-transit', '2026-12-04 12:00'), $this->headers)->assertStatus(202);
        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::InTransit);

        courierHookPost('pathao', courierHookPathao($this->shipment, 'order.delivered', '2026-12-04 15:00'), $this->headers)->assertStatus(202);

        $shipment = $this->shipment->refresh();
        expect($shipment->status)->toBe(OrderCourierStatus::Delivered)
            ->and($shipment->provider_status)->toBe('order.delivered')
            ->and($shipment->needs_review)->toBeFalse()
            ->and($shipment->order->refresh()->courier_status)->toBe(OrderCourierStatus::Delivered);
    });

    it('applies the same update once, however often it comes', function () {
        $body = courierHookPathao($this->shipment, 'order.picked');

        courierHookPost('pathao', $body, $this->headers)->assertStatus(202);
        courierHookPost('pathao', $body, $this->headers)->assertStatus(202);

        expect(DB::table('courier_webhook_receipts')->count())->toBe(1)
            ->and($this->shipment->trackingEvents()->where('event_code', 'pathao.picked')->count())->toBe(1);
    });

    it('keeps a late update as news without moving the parcel back', function () {
        courierHookPost('pathao', courierHookPathao($this->shipment, 'order.delivered', '2026-12-04 15:00'), $this->headers);
        courierHookPost('pathao', courierHookPathao($this->shipment, 'order.in-transit', '2026-12-04 12:00'), $this->headers)->assertStatus(202);

        $shipment = $this->shipment->refresh();
        expect($shipment->status)->toBe(OrderCourierStatus::Delivered)
            ->and($shipment->needs_review)->toBeFalse();
    });

    it('flags a status it does not know, and moves nothing', function () {
        courierHookPost('pathao', courierHookPathao($this->shipment, 'order.teleported'), $this->headers)->assertStatus(202);

        $shipment = $this->shipment->refresh();
        expect($shipment->status)->toBe(OrderCourierStatus::Assigned)
            ->and($shipment->needs_review)->toBeTrue()
            ->and($shipment->provider_status)->toBe('order.teleported');
    });

    it('reads Pathao\'s order_status when there is no event', function () {
        $body = courierHookPathao($this->shipment, 'x');
        unset($body['event']);
        $body['order_status'] = 'Delivered';

        courierHookPost('pathao', $body, $this->headers)->assertStatus(202);

        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::Delivered);
    });

    it('gives the same answer for a parcel Banij does not know, and moves nothing', function () {
        courierHookPost('pathao', ['consignment_id' => 'NOPE123', 'merchant_order_id' => 'ORD-NOPE', 'event' => 'order.delivered', 'updated_at' => 'now'], $this->headers)
            ->assertStatus(202);

        expect(DB::table('courier_webhook_receipts')->value('outcome'))->toBe('unmatched')
            ->and($this->shipment->refresh()->status)->toBe(OrderCourierStatus::Assigned);
    });

    it('does not trust a known order sent with someone else\'s parcel id', function () {
        $body = courierHookPathao($this->shipment, 'order.delivered');
        $body['consignment_id'] = 'SOMEONE-ELSE';

        courierHookPost('pathao', $body, $this->headers)->assertStatus(202);

        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::Assigned);
    });

    it('says which fields are wrong, never what they held', function () {
        courierHookPost('pathao', ['consignment_id' => 'bad id!', 'event' => 'order.delivered'], $this->headers)
            ->assertStatus(400)
            ->assertJsonPath('fields', ['consignment_id']);
    });
});

describe('RedX', function () {
    beforeEach(function () {
        $this->shipment = courierHookShipment(CourierProviderCode::Redx, '25A223SU17V6CH');
        $this->secret = courierHookSecret(CourierProviderCode::Redx);
    });

    it('takes the secret from the link, as RedX cannot send it another way', function () {
        courierHookPost('redx', courierHookRedx($this->shipment, 'delivered', '1'))->assertUnauthorized();

        courierHookPost('redx', courierHookRedx($this->shipment, 'delivery-in-progress', '1'), [], ['token' => $this->secret])->assertOk();
        // With the rider today (D50).
        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::OutForDelivery);

        courierHookPost('redx', courierHookRedx($this->shipment, 'delivered', '2'), [], ['token' => $this->secret])->assertOk();
        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::Delivered);
    });

    it('records a parcel coming back: failed, then returned', function () {
        courierHookPost('redx', courierHookRedx($this->shipment, 'delivery-in-progress', '1'), [], ['token' => $this->secret]);
        courierHookPost('redx', courierHookRedx($this->shipment, 'agent-returning', '2'), [], ['token' => $this->secret]);
        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::FailedDelivery);

        courierHookPost('redx', courierHookRedx($this->shipment, 'returned', '3'), [], ['token' => $this->secret])->assertOk();
        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::ReturnedToOrigin);
    });
});

describe('Carrybee', function () {
    beforeEach(function () {
        $this->shipment = courierHookShipment(CourierProviderCode::Carrybee, 'CB2512040001');
        $this->secret = courierHookSecret(CourierProviderCode::Carrybee);
    });

    it('answers its link check, then takes updates signed with the secret', function () {
        courierHookPost('carrybee', ['event' => 'webhook_integration'])
            ->assertStatus(202)
            ->assertHeader('X-CB-Webhook-Integration-Header', COURIER_HOOK_CARRYBEE_ACK);

        $body = [
            'event' => 'order.delivered',
            'consignment_id' => $this->shipment->external_id,
            'merchant_order_id' => $this->shipment->order->reference,
            'collected_amount' => 1000,
            'timestamp' => '2026-12-04T15:00:00Z',
        ];

        courierHookPost('carrybee', $body, ['X-Carrybee-Webhook-Signature' => 'wrong'])->assertUnauthorized();
        courierHookPost('carrybee', $body, ['X-Carrybee-Webhook-Signature' => $this->secret])
            ->assertStatus(202)
            ->assertHeader('X-CB-Webhook-Integration-Header', COURIER_HOOK_CARRYBEE_ACK);

        expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::Delivered);
    });
});

describe('the secret', function () {
    it('is refused until one is made', function () {
        $shipment = courierHookShipment(CourierProviderCode::Pathao);

        courierHookPost('pathao', courierHookPathao($shipment, 'order.delivered'), ['X-Pathao-Signature' => ''])->assertUnauthorized();
    });

    it('is shown once, kept encrypted, and a new one ends the old one', function () {
        $manager = testPlatformStaff(PlatformRole::CourierManager);
        $shipment = courierHookShipment(CourierProviderCode::Pathao);
        $old = courierHookSecret(CourierProviderCode::Pathao);

        $response = $this->actingAs($manager)->postJson(route('admin.courier.accounts.webhook-secret', 'pathao'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $new = $response->json('token');

        expect($new)->toBe(app(CourierAccounts::class)->webhookSecret(CourierProviderCode::Pathao))
            ->and($response->json('url'))->toBe(route('webhooks.courier', ['courier' => 'pathao', 'token' => $new]))
            ->and(DB::table('settings')->where('key', 'courier.pathao.webhook_secret')->value('value'))->not->toContain($new);

        $page = $this->get(route('admin.courier.index'))->assertOk();
        expect($page->getContent())->not->toContain($new);
        $page->assertInertia(fn ($inertia) => $inertia
            ->where('couriers.1.code', 'pathao')
            ->where('couriers.1.callback.url', route('webhooks.courier', 'pathao'))
            ->where('couriers.1.callback.has_secret', true));

        courierHookPost('pathao', courierHookPathao($shipment, 'order.picked'), ['X-Pathao-Signature' => $old])->assertUnauthorized();
        courierHookPost('pathao', courierHookPathao($shipment, 'order.picked'), ['X-Pathao-Signature' => $new])->assertStatus(202);
    });

    it('counts the link as working only once the courier sends the right secret', function () {
        $accounts = app(CourierAccounts::class);
        $shipment = courierHookShipment(CourierProviderCode::Pathao);
        $secret = courierHookSecret(CourierProviderCode::Pathao);

        courierHookPost('pathao', courierHookPathao($shipment, 'order.picked'), ['X-Pathao-Signature' => 'wrong']);
        courierHookPost('pathao', ['event' => 'webhook_integration']);
        expect($accounts->webhookSeenAt(CourierProviderCode::Pathao))->toBeNull();

        courierHookPost('pathao', ['event' => 'webhook_integration'], ['X-Pathao-Signature' => $secret])->assertStatus(202);
        expect($accounts->webhookSeenAt(CourierProviderCode::Pathao))->not->toBeNull();

        // A new secret is not at Pathao yet.
        courierHookSecret(CourierProviderCode::Pathao);
        expect($accounts->webhookSeenAt(CourierProviderCode::Pathao))->toBeNull();
    });

    it('is made only by those who manage couriers', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))
            ->postJson(route('admin.courier.accounts.webhook-secret', 'redx'))
            ->assertForbidden();
    });
});
