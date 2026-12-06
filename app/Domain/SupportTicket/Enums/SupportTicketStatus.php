<?php

namespace App\Domain\SupportTicket\Enums;

use App\Support\StateMachine\TransitionableState;
use App\Support\Status\HasTranslatedLabel;

/**
 * Where a support ticket stands. Assignment, escalation and unread are not
 * statuses; they live beside it.
 *
 *   Open → In Progress → Awaiting Reply ⇄ In Progress → Resolved → Closed
 *
 * A partner's reply to Awaiting Reply moves it back to In Progress. Resolved
 * and Closed reopen to Open within the reopen window.
 */
enum SupportTicketStatus: string implements TransitionableState
{
    use HasTranslatedLabel;

    case Open = 'open';
    case InProgress = 'in_progress';
    case AwaitingReply = 'awaiting_reply';
    case Resolved = 'resolved';
    case Closed = 'closed';

    /**
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::Open => [self::InProgress, self::AwaitingReply, self::Resolved, self::Closed],
            self::InProgress => [self::AwaitingReply, self::Resolved, self::Closed],
            self::AwaitingReply => [self::InProgress, self::Resolved, self::Closed],
            self::Resolved => [self::Closed, self::Open],
            self::Closed => [self::Open],
        };
    }

    /**
     * Closed can still be reopened within the window, so nothing is terminal
     * for the state machine; "finished" is a question for {@see isActive()}.
     */
    public function isTerminal(): bool
    {
        return false;
    }

    /** Still being worked: not yet resolved or closed. */
    public function isActive(): bool
    {
        return in_array($this, [self::Open, self::InProgress, self::AwaitingReply], true);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::InProgress => 'info',
            self::AwaitingReply => 'warning',
            self::Resolved => 'success',
            self::Closed => 'neutral',
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'support_ticket';
    }
}
