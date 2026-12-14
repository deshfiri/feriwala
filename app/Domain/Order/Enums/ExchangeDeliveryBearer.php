<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Who pays the delivery an exchange's replacement is sent by (D35, amended
 * 2027-01-16). The customer's is added to what they pay; the Partner's is
 * charged to their wallet; Banij's is Banij's. A Partner chooses the customer
 * or themselves; only staff put it on Banij.
 */
enum ExchangeDeliveryBearer: string
{
    use HasTranslatedLabel;

    case Customer = 'customer';
    case Partner = 'partner';
    case Banij = 'banij';

    /** The bearers a Partner may choose on their own request. */
    public const PARTNER_CHOICES = [self::Customer, self::Partner];

    /** The case party who is charged, or null when the customer pays it. */
    public function party(): ?ReturnParty
    {
        return match ($this) {
            self::Customer => null,
            self::Partner => ReturnParty::Partner,
            self::Banij => ReturnParty::Banij,
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $bearer) => $bearer->value, self::cases());
    }

    protected static function statusLabelGroup(): string
    {
        return 'exchange_delivery_bearer';
    }
}
