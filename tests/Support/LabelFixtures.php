<?php

use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Models\Order;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A booked, labelled parcel for an order, written straight to the tables —
 * what "Packed" waits for (D50).
 *
 * For tests about an order's steps, stock or money, which have no warehouse
 * allocations to book a real parcel from: it stands in for the booking and
 * the label so the step under test can go on. It touches no track of the
 * order's own. Tests about booking or labels build the real thing through
 * `CreateShipmentFromAllocations` instead.
 */
function testLabelledParcel(Order $order): Shipment
{
    $warehouse = Warehouse::query()->where('code', 'WH-TEST-LABEL')->first() ?? Warehouse::create([
        'code' => 'WH-TEST-LABEL',
        'name' => 'Test Hub',
        'is_active' => true,
        'courier_contact_name' => 'Test Dispatch',
        'courier_phone' => '01800000009',
        'return_address_line' => '1 Test Road',
        'return_area' => 'Tejgaon',
        'return_district' => 'Dhaka',
        'return_postcode' => '1208',
        'usable_for_courier_labels' => true,
    ]);
    $provider = CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->firstOrFail();
    $tracking = 'TEST-'.Str::upper(Str::random(8));

    $shipment = Shipment::create([
        'order_id' => $order->id,
        'courier_provider_id' => $provider->id,
        'warehouse_id' => $warehouse->id,
        'status' => OrderCourierStatus::Assigned,
        'tracking_number' => $tracking,
        'currency_code' => 'BDT',
        'delivery_charge' => Money::fromDecimal('80.00', Currency::BDT),
        'cod_amount' => Money::fromDecimal('0.00', Currency::BDT),
    ]);

    DB::table('shipment_labels')->insert([
        'public_id' => (string) Str::ulid(),
        'shipment_id' => $shipment->id,
        'order_id' => $order->id,
        'website_id' => $order->website_id,
        'warehouse_id' => $warehouse->id,
        'version' => 1,
        'courier_provider_code' => $provider->code->value,
        'courier_provider_name' => $provider->name,
        'tracking_code' => $tracking,
        'barcode_value' => $tracking,
        'store_name' => 'Test Store',
        'recipient_name' => 'Test Customer',
        'recipient_phone' => '01700000000',
        'delivery_address' => json_encode(['line1' => 'House 1']),
        'currency_code' => 'BDT',
        'cod_amount' => '0.00',
        'is_prepaid' => true,
        'parcel_number' => 1,
        'parcel_count' => 1,
        'package_count' => 1,
        'order_reference' => $order->reference,
        'order_placed_at' => $order->placed_at,
        'warehouse_code' => $warehouse->code,
        'warehouse_name' => $warehouse->name,
        'warehouse_contact_name' => 'Test Dispatch',
        'warehouse_phone' => '01800000009',
        'warehouse_return_address' => json_encode(['line' => '1 Test Road']),
        'issued_at' => now(),
    ]);

    return $shipment;
}
