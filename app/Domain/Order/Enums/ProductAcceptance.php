<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/** Whether the customer took the goods at the door (D55). */
enum ProductAcceptance: string
{
    use HasTranslatedLabel;

    case Accepted = 'accepted';
    case Refused = 'refused';

    protected static function statusLabelGroup(): string
    {
        return 'product_acceptance';
    }
}
