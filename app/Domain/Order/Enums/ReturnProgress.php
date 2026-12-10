<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Where the parcel's way back stands (D55). The return charge is payable only
 * once the return is confirmed.
 */
enum ReturnProgress: string
{
    use HasTranslatedLabel;

    case NotApplicable = 'not_applicable';
    case Pending = 'pending';
    case Confirmed = 'confirmed';

    protected static function statusLabelGroup(): string
    {
        return 'return_progress';
    }
}
