<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Where the refund of an undelivered order stands (D56). It follows the refund
 * request it opened, which is the truth about the money.
 */
enum UndeliveredRefundStatus: string
{
    use HasTranslatedLabel;

    /** Waiting for an administrator to decide it, or for the gateway to send it. */
    case Requested = 'requested';
    /** The money went back to the customer. */
    case Completed = 'completed';
    /** An administrator refused it. The order can be sent again or refunded later. */
    case Rejected = 'rejected';
    /** The gateway could not send it. It can be sent again under the same decision. */
    case Failed = 'failed';

    public function tone(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Requested => 'warning',
            self::Rejected, self::Failed => 'danger',
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'undelivered_refund_status';
    }
}
