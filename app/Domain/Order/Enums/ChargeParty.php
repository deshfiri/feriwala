<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Who a delivery charge is put on (D55).
 *
 * Only the Partner has a wallet here. Banij's share is accounting only; a
 * customer's or a courier's is recoverable from them and never taken from the
 * Partner.
 */
enum ChargeParty: string
{
    use HasTranslatedLabel;

    case Partner = 'partner';
    case Banij = 'banij';
    case Customer = 'customer';
    case Courier = 'courier';

    /** Where a charge on this party starts. */
    public function initialStatus(): DeliveryChargeStatus
    {
        return match ($this) {
            self::Partner => DeliveryChargeStatus::Posted,
            self::Banij => DeliveryChargeStatus::Recorded,
            self::Customer, self::Courier => DeliveryChargeStatus::Recoverable,
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'charge_party';
    }
}
