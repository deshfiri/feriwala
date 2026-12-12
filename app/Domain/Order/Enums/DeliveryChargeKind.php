<?php

namespace App\Domain\Order\Enums;

use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Support\Status\HasTranslatedLabel;

/** What a delivery charge is for (D55). */
enum DeliveryChargeKind: string
{
    use HasTranslatedLabel;

    /** The part of the original delivery charge the customer did not pay. */
    case DeliveryShortfall = 'delivery_shortfall';
    /** The configured share of the original delivery charge, for the parcel coming back. */
    case ReturnCharge = 'return_charge';
    /** What a reduced COD collection left the Partner owing once Banij's share was covered. */
    case CodShortfall = 'cod_shortfall';
    /** The extra trip when an undelivered order is sent again (D56). */
    case Redelivery = 'redelivery';

    /** A returned unit found damaged, on whoever is responsible for it (D65). */
    case ReturnDamage = 'return_damage';

    public function ledgerType(): LedgerTransactionType
    {
        return match ($this) {
            self::DeliveryShortfall => LedgerTransactionType::DeliveryChargeDebit,
            self::ReturnCharge => LedgerTransactionType::ReturnChargeDebit,
            self::CodShortfall => LedgerTransactionType::CodShortfallDebit,
            self::Redelivery => LedgerTransactionType::DeliveryChargeDebit,
            self::ReturnDamage => LedgerTransactionType::DamageLossDebit,
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'delivery_charge_kind';
    }
}
