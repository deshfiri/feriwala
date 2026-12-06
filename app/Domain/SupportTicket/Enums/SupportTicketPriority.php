<?php

namespace App\Domain\SupportTicket\Enums;

use App\Support\Status\HasTranslatedLabel;

/** Set by Banij staff only; a partner never chooses it. */
enum SupportTicketPriority: string
{
    use HasTranslatedLabel;

    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';

    public function tone(): string
    {
        return match ($this) {
            self::Low => 'neutral',
            self::Normal => 'info',
            self::High => 'warning',
            self::Urgent => 'danger',
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'support_priority';
    }
}
