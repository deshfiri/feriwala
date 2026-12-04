<?php

namespace App\Integrations\Courier\Drivers;

use App\Domain\Courier\Actions\BookCourierShipment;
use App\Domain\Courier\Exceptions\UnsupportedCourierOperation;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Integrations\Courier\Contracts\CourierProvider;
use Illuminate\Http\Request;

/**
 * A courier whose parcel is booked through its API before Banij's shipment row
 * exists ({@see BookCourierShipment}), the way
 * Steadfast's is. So nothing is left to call when the row is made, and Banij
 * takes no webhook from it yet: staff move its status by hand.
 */
abstract class ApiBookedCourierDriver implements CourierProvider
{
    public function createShipment(Shipment $shipment): void
    {
        // Booked before this row existed.
    }

    public function requestPickup(Shipment $shipment): void
    {
        throw UnsupportedCourierOperation::for($this->code(), 'pickup request');
    }

    public function fetchTrackingStatus(Shipment $shipment): ?OrderCourierStatus
    {
        return null;
    }

    public function cancelShipment(Shipment $shipment): void
    {
        throw UnsupportedCourierOperation::for($this->code(), 'cancellation');
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        return false;
    }
}
