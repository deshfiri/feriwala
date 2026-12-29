<?php

namespace App\Domain\Courier\Queries;

use App\Domain\Courier\Actions\EndCourierBooking;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\BoughtVendorGoods;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Order\Queries\OrderRevisionEligibility;

/**
 * What staff are told about an order's parcel before they cancel the order: whose
 * it is, whether the courier still has it on its books, and whether its goods
 * are expected back ({@see EndCourierBooking}).
 */
class ParcelBeforeCancelling
{
    /**
     * @return array{live: bool, unsure: bool, courier: string|null, tracking: string|null, status: string|null, asks: bool, goods: bool}|null
     *                                                                                                                                         null when no courier comes into it
     */
    public function for(Order $order): ?array
    {
        /** @var Shipment|null $shipment */
        $shipment = Shipment::query()->with('courierProvider')->where('order_id', $order->id)->orderByDesc('id')->first();
        $live = $shipment !== null && $shipment->status !== OrderCourierStatus::Cancelled;
        $unsure = ! $live && OrderRevisionEligibility::unsettledBookings($order)->exists();
        $returning = CourierReturn::query()
            ->where('order_id', $order->id)
            ->where('status', CourierReturnStatus::WaitingForParcel->value)
            ->exists();

        if (! $live && ! $unsure && ! $returning) {
            return null;
        }

        // Units already taken for it: where they are now decides when they are on sale again.
        $taken = $returning || ($live && $order->items()->with('stockReservation')->get()
            ->contains(fn (OrderItem $item) => OrderLineReservation::current($item)?->status === StockReservationStatus::Committed
                || BoughtVendorGoods::unitsWithParcel($item) > 0));

        return [
            'live' => $live,
            'unsure' => $unsure,
            // Null for a parcel staff recorded by hand: there is no courier's panel to cancel it in.
            'courier' => $shipment === null || $shipment->courierProvider->code === CourierProviderCode::Manual ? null : $shipment->courierProvider->code->label(),
            'tracking' => $shipment?->tracking_number,
            'status' => $shipment?->status->label(),
            // Banij asks this courier itself when the order is cancelled.
            'asks' => $live && $shipment->courierProvider->code === CourierProviderCode::Steadfast,
            'goods' => $taken,
        ];
    }
}
