<?php

namespace App\Domain\Notification\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Where a notification stands: a draft is edited freely; scheduled, it goes out
 * by itself at its time; published, it is sending and then sent; archived, it
 * has left the bell. An email or SMS already sent cannot be called back.
 */
enum AnnouncementStatus: string
{
    use HasTranslatedLabel;

    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Sending = 'sending';
    case Sent = 'sent';
    case Archived = 'archived';

    /** Still the writer's: it can be changed, published or deleted. */
    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Scheduled;
    }

    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::Scheduled => 'info',
            self::Sending => 'warning',
            self::Sent => 'success',
            self::Archived => 'neutral',
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'announcement';
    }
}
