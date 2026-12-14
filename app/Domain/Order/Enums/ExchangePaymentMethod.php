<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * How the customer pays what they owe for an exchange (D35, amended
 * 2027-01-16): the courier collects it with the replacement, or they pay a
 * link online first and the replacement waits for it.
 */
enum ExchangePaymentMethod: string
{
    use HasTranslatedLabel;

    case Cod = 'cod';
    case Online = 'online';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $method) => $method->value, self::cases());
    }

    protected static function statusLabelGroup(): string
    {
        return 'exchange_payment_method';
    }
}
