<?php

namespace App\Integrations\Courier\Booking;

use App\Support\Money\Money;

/**
 * One parcel as every courier is asked for it: who gets it, where, and how much
 * to collect. Place names are the clean English names Banij knows, used to
 * find the courier's own city, zone and area numbers.
 */
final readonly class ParcelOrder
{
    /**
     * @param  list<string>  $areaNames  the area first, then other names it may go by
     */
    public function __construct(
        public string $invoice,
        public string $recipientName,
        public string $recipientPhone,
        public string $recipientAddress,
        public ?string $district,
        public array $areaNames,
        public ?string $postcode,
        public Money $codAmount,
        public int $itemCount,
        public float $weightKg,
        public string $description,
        public ?string $note,
    ) {}
}
