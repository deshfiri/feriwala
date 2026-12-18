<?php

namespace App\Domain\Notification\Enums;

/**
 * Whom a notification is for: Banij's partners or its vendors. Each has its own
 * list under Admin → Notifications, managed independently.
 */
enum AnnouncementPanel: string
{
    case Partner = 'partner';
    case Vendor = 'vendor';

    /** The SMS event its text goes out under, switched on and off on the SMS screen. */
    public function smsEvent(): SmsEvent
    {
        return match ($this) {
            self::Partner => SmsEvent::PartnerAnnouncement,
            self::Vendor => SmsEvent::VendorAnnouncement,
        };
    }
}
