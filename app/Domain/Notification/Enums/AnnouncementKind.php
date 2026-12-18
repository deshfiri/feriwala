<?php

namespace App\Domain\Notification\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * What a notification is, shown as its label (owner, 2026-12-18: "same
 * delivery, just a label"). Each kind reaches the bell under its own event, so
 * the bell and the Vendor's notifications say which it is.
 */
enum AnnouncementKind: string
{
    use HasTranslatedLabel;

    case Announcement = 'announcement';
    case Notice = 'notice';
    case General = 'general';

    /** The bell's event, titled in `notification.events`. */
    public function event(): string
    {
        return match ($this) {
            self::Announcement => 'announcement.published',
            self::Notice => 'notice.published',
            self::General => 'notification.published',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Announcement => 'info',
            self::Notice => 'warning',
            self::General => 'neutral',
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'announcement_kind';
    }
}
