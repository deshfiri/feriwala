<?php

namespace App\Integrations\Courier\Booking;

use App\Domain\Courier\Enums\CourierProviderCode;

/**
 * A courier Banij books parcels with through its own API: Pathao, RedX or
 * Carrybee. (Steadfast has its own, older path.)
 */
interface ParcelBooker
{
    public function code(): CourierProviderCode;

    /**
     * Books one parcel. The courier's own place numbers are found from the
     * order's district and area.
     *
     * @throws ParcelBookingFailed
     */
    public function book(ParcelOrder $parcel): BookedParcel;

    /**
     * Signs in and reads something small, to show the saved keys work.
     *
     * @throws ParcelBookingFailed
     */
    public function test(): void;
}
