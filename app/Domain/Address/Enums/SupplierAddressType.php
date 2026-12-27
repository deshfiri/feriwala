<?php

namespace App\Domain\Address\Enums;

/**
 * Address kinds a Supplier may hold.
 */
enum SupplierAddressType: string
{
    case Registered = 'registered';
    case Pickup = 'pickup';
    case Return = 'return';

    /** The vendor's own home, in the Banij format, from the Personal card (D133). */
    case Residential = 'residential';

    public function label(): string
    {
        return match ($this) {
            self::Registered => 'Registered address',
            self::Pickup => 'Pickup address',
            self::Return => 'Return address',
            self::Residential => 'Residential address',
        };
    }
}
