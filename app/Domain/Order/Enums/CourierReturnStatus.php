<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Where a parcel coming back from the courier stands.
 *
 * Waiting until staff receive it; received once its units are back in stock or
 * set aside as damaged; cancelled when the order went out again or was
 * delivered after all, so nothing is coming back.
 */
enum CourierReturnStatus: string
{
    use HasTranslatedLabel;

    case WaitingForParcel = 'waiting_for_parcel';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function tone(): string
    {
        return match ($this) {
            self::WaitingForParcel => 'warning',
            self::Received => 'success',
            self::Cancelled => 'neutral',
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'courier_return';
    }
}
