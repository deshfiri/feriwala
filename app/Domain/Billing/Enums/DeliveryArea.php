<?php

namespace App\Domain\Billing\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * The three customer delivery zones (D37, D46), frozen as `orders.delivery_area`.
 *
 * Which zone a place is in is staff's decision, kept in `address_districts` and
 * `address_areas` and changed under Admin → Delivery settings. Never decided by
 * address text, postcode or division.
 */
enum DeliveryArea: string
{
    use HasTranslatedLabel;

    case InsideDhaka = 'inside_dhaka';
    case SubDhaka = 'sub_dhaka';
    case OutsideDhaka = 'outside_dhaka';

    /** Where a district nobody has classified is: the zone furthest from Dhaka. */
    public static function unclassified(): self
    {
        return self::OutsideDhaka;
    }

    /** The fee rule each area is priced by. */
    public function feeType(): FeeType
    {
        return match ($this) {
            self::InsideDhaka => FeeType::CustomerDeliveryInsideDhaka,
            self::SubDhaka => FeeType::CustomerDeliverySubDhaka,
            self::OutsideDhaka => FeeType::WebsiteDelivery,
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'delivery_area';
    }
}
