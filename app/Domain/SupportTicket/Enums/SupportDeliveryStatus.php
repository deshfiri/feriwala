<?php

namespace App\Domain\SupportTicket\Enums;

/**
 * Where one email or SMS about a ticket stands.
 *
 *   pending → sending → sent
 *                     ↘ pending (a retry is coming) → … → failed
 *   skipped: nothing to send to (no email, no verified mobile), or switched off.
 */
enum SupportDeliveryStatus: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Sent = 'sent';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function tone(): string
    {
        return match ($this) {
            self::Pending, self::Sending => 'warning',
            self::Sent => 'success',
            self::Failed => 'danger',
            self::Skipped => 'neutral',
        };
    }
}
