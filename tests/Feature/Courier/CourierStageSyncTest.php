<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Courier\Actions\ApplyCourierStatus;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Enums\ShipmentStatusChangeSource;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStage;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Storage;

/*
 * A courier's own word reaching the order's stage (D50): "out for delivery"
 * and "partly delivered" are recorded on the courier and delivery tracks and
 * shown as the order's stage; a partial delivery is still a person's to finish.
 */

require_once __DIR__.'/ShipmentLabelFixtures.php';

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('private');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::CourierManager);
    shipmentLabelEnableSteadfast();

    $this->warehouse = shipmentLabelWarehouse();
    $this->order = shipmentLabelOrder();
    shipmentLabelLine($this->order, $this->warehouse);
    $this->shipment = shipmentLabelManual($this->order, tracking: 'PATHAO-1');
});

function courierStageSay(Shipment $shipment, string $raw, CourierProviderCode $courier = CourierProviderCode::Pathao): bool
{
    return app(ApplyCourierStatus::class)->handle($shipment, $courier, $raw, ShipmentStatusChangeSource::Webhook);
}

it('shows the order out for delivery when the courier hands the parcel to its rider', function () {
    courierStageSay($this->shipment, 'in-transit');
    courierStageSay($this->shipment, 'assigned-for-delivery');

    $order = $this->order->refresh();

    expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::OutForDelivery)
        ->and($order->courier_status)->toBe(OrderCourierStatus::OutForDelivery)
        ->and($order->delivery_status)->toBe(OrderDeliveryStatus::OutForDelivery)
        ->and($order->stage)->toBe(OrderStage::OutForDelivery);

    // Delivered from there, the usual way.
    courierStageSay($this->shipment, 'delivered');

    expect($this->order->refresh()->stage)->toBe(OrderStage::Delivered);
});

it('records a partial delivery, shows it as the stage, and flags the parcel for a person', function () {
    courierStageSay($this->shipment, 'in-transit');
    courierStageSay($this->shipment, 'partial-delivered', CourierProviderCode::Redx);

    $order = $this->order->refresh();

    expect($this->shipment->refresh()->status)->toBe(OrderCourierStatus::PartiallyDelivered)
        ->and($this->shipment->needs_review)->toBeTrue()
        ->and($order->delivery_status)->toBe(OrderDeliveryStatus::PartiallyDelivered)
        ->and($order->stage)->toBe(OrderStage::PartiallyDelivered);
});

it('keeps a late "in transit" after "out for delivery" as news, moving nothing back', function () {
    courierStageSay($this->shipment, 'in-transit');
    courierStageSay($this->shipment, 'assigned-for-delivery');

    expect(courierStageSay($this->shipment, 'in-transit'))->toBeFalse()
        ->and($this->shipment->refresh()->status)->toBe(OrderCourierStatus::OutForDelivery);
});
