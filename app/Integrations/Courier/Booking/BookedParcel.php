<?php

namespace App\Integrations\Courier\Booking;

/**
 * What the courier answered for a booked parcel. Some couriers have one number
 * for both: then the tracking code is the consignment id.
 */
final readonly class BookedParcel
{
    public function __construct(
        public string $consignmentId,
        public ?string $trackingCode,
        public ?string $status,
        public ?string $charge,
    ) {}
}
