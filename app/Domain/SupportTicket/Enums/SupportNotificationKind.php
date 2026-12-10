<?php

namespace App\Domain\SupportTicket\Enums;

/**
 * What happened to a ticket that its partner is told about, by email always
 * and by SMS when switched on. Each has its own subject, opening line and SMS
 * text (lang `support.notify.*`).
 */
enum SupportNotificationKind: string
{
    case Created = 'created';
    case Replied = 'replied';
    case InProgress = 'in_progress';
    case AwaitingReply = 'awaiting_reply';
    case Resolved = 'resolved';
    case Closed = 'closed';
    case Reopened = 'reopened';

    /** The status move a ticket made, as the update the partner hears about. */
    public static function forStatus(SupportTicketStatus $status): self
    {
        return match ($status) {
            SupportTicketStatus::Open => self::Reopened,
            SupportTicketStatus::InProgress => self::InProgress,
            SupportTicketStatus::AwaitingReply => self::AwaitingReply,
            SupportTicketStatus::Resolved => self::Resolved,
            SupportTicketStatus::Closed => self::Closed,
        };
    }

    /** Whether the partner can still write on the ticket, which decides the button's words. */
    public function invitesReply(): bool
    {
        return $this !== self::Closed;
    }
}
