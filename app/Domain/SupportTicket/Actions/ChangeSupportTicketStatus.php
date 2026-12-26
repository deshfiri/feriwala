<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketEvent;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Every status move, enforced here and recorded with actor, old and new status,
 * reason and time. The legal moves are {@see SupportTicketStatus::transitionsTo()}.
 *
 *   - Staff: any legal move. Resolving needs a resolution summary. Starting work
 *     on an unassigned ticket takes it.
 *   - Partner: close an active or resolved ticket (with a reason), and reopen a
 *     resolved or closed one inside the reopen window. Reopening starts a new
 *     resolution cycle; the previous resolution stays in the history.
 */
class ChangeSupportTicketStatus
{
    public function __construct(
        protected DatabaseManager $database,
        protected SupportTicketAccess $access,
        protected AnnounceSupportTicketEvent $announce,
    ) {}

    public function byStaff(User $actor, SupportTicket $ticket, SupportTicketStatus $to, ?string $reason = null, ?string $resolution = null): SupportTicket
    {
        if (! $this->access->staffMayEdit($actor, $ticket)) {
            throw SupportTicketRefused::because('not_allowed', 'status');
        }

        if ($to === SupportTicketStatus::Resolved && blank($resolution)) {
            throw SupportTicketRefused::because('resolution_required', 'resolution_summary');
        }

        $occurrence = (string) Str::ulid();

        $moved = $this->database->transaction(function () use ($actor, $ticket, $to, $reason, $resolution) {
            $locked = $this->lock($ticket);

            if ($locked->status === $to || ! $locked->canTransitionTo($to)) {
                throw SupportTicketRefused::because('transition', 'status');
            }

            if ($to === SupportTicketStatus::InProgress && $locked->assigned_to === null) {
                $locked->assigned_to = $actor->id;
                $this->event($locked, $actor, SupportTicketEvent::ASSIGNED, null, $actor->name, null, false);
            }

            if ($to === SupportTicketStatus::Resolved) {
                $locked->resolution_summary = trim((string) $resolution);
            }

            $this->move($locked, $to, $actor, $reason);
            $locked->save();

            return $locked;
        });

        if ($to === SupportTicketStatus::Open) {
            $this->announce->reopened($moved, $occurrence, $actor);
        } else {
            $this->announce->statusChanged($moved, $to->value, $occurrence, $actor);
        }

        return $moved;
    }

    public function closeByPartner(User|Supplier $actor, SupportTicket $ticket, string $reason): SupportTicket
    {
        if (! $this->access->customerOwns($actor, $ticket)) {
            throw SupportTicketRefused::because('not_allowed');
        }

        if (trim($reason) === '') {
            throw SupportTicketRefused::because('reason_required', 'reason');
        }

        $occurrence = (string) Str::ulid();

        $closed = $this->database->transaction(function () use ($actor, $ticket, $reason) {
            $locked = $this->lock($ticket);

            if ($locked->status === SupportTicketStatus::Closed) {
                throw SupportTicketRefused::because('transition', 'reason');
            }

            $this->move($locked, SupportTicketStatus::Closed, $actor, trim($reason));
            $locked->save();

            return $locked;
        });

        $this->announce->statusChanged($closed, 'closed_by_partner', $occurrence);

        return $closed;
    }

    public function reopenByPartner(User|Supplier $actor, SupportTicket $ticket, ?string $reason = null): SupportTicket
    {
        if (! $this->access->customerOwns($actor, $ticket)) {
            throw SupportTicketRefused::because('not_allowed');
        }

        $occurrence = (string) Str::ulid();

        $reopened = $this->database->transaction(function () use ($actor, $ticket, $reason) {
            $locked = $this->lock($ticket);

            if (! $locked->canBeReopenedByPartner()) {
                throw SupportTicketRefused::because('reopen_window', 'reason', ['days' => (int) config('support.reopen_window_days', 7)]);
            }

            $this->move($locked, SupportTicketStatus::Open, $actor, filled($reason) ? trim((string) $reason) : null);
            $locked->last_activity_at = CarbonImmutable::now();
            $locked->save();

            return $locked;
        });

        $this->announce->reopened($reopened, $occurrence);

        return $reopened;
    }

    protected function lock(SupportTicket $ticket): SupportTicket
    {
        /** @var SupportTicket */
        return SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);
    }

    protected function move(SupportTicket $ticket, SupportTicketStatus $to, User|Supplier $actor, ?string $reason): void
    {
        $from = $ticket->status;
        $now = CarbonImmutable::now();

        $ticket->transitionTo($to);

        match ($to) {
            SupportTicketStatus::Resolved => $ticket->resolved_at = $now,
            SupportTicketStatus::Closed => $ticket->closed_at = $now,
            SupportTicketStatus::Open => $ticket->forceFill([
                'resolution_cycle' => $ticket->resolution_cycle + 1,
                'resolved_at' => null,
                'closed_at' => null,
            ]),
            default => null,
        };

        $this->event($ticket, $actor, SupportTicketEvent::STATUS, $from->value, $to->value, $reason, true);
    }

    protected function event(SupportTicket $ticket, User|Supplier $actor, string $type, ?string $from, ?string $to, ?string $reason, bool $public): void
    {
        $ticket->events()->create([
            'actor_id' => $actor instanceof User ? $actor->id : null,
            'type' => $type,
            'from_value' => $from,
            'to_value' => $to,
            'reason' => $reason,
            'is_public' => $public,
            'created_at' => CarbonImmutable::now(),
        ]);
    }
}
