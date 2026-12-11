<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/** Whether the customer took the goods at the door (D55). */
enum ProductAcceptance: string
{
    use HasTranslatedLabel;

    case Accepted = 'accepted';
    case Refused = 'refused';

    /** Some units kept, the rest refused: a partial delivery (D65). */
    case Partial = 'partial';

    protected static function statusLabelGroup(): string
    {
        return 'product_acceptance';
    }
}
