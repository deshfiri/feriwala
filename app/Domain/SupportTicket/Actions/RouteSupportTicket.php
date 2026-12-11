<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketEvent;
use App\Domain\SupportTicket\SupportAutoAssign;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Who is responsible for a ticket, and how urgent it is. A supervisor
 * (`support.assign`) routes any ticket and may unassign; an agent hands on
 * their own (SupportTicketAccess::staffMayTransfer). Priority needs
 * `support.edit`. Every change is a staff-only event; a partner never sees
 * routing.
 */
class RouteSupportTicket
{
    public function __construct(
        protected DatabaseManager $database,
        protected SupportTicketAccess $access,
        protected AnnounceSupportTicketEvent $announce,
        protected SupportAutoAssign $autoAssign,
    ) {}

    /**
     * Put the ticket in a department and/or with an agent. An agent must be
     * staff who may work tickets. Moving department without naming an agent
     * gives it to that department's least busy agent when automatic
     * assignment is on, and otherwise leaves it unassigned in the new queue.
     */
    public function assign(User $actor, SupportTicket $ticket, ?SupportDepartment $department, ?User $agent, ?string $reason = null): SupportTicket
    {
        if (! $this->access->staffMayTransfer($actor, $ticket)) {
            throw SupportTicketRefused::because('not_allowed', 'assigned_to');
        }

        if ($agent !== null && ! $this->access->isStaff($agent)) {
            throw SupportTicketRefused::because('agent', 'assigned_to');
        }

        // An agent handing a ticket on gives it to someone who can answer it.
        if ($agent !== null && ! $this->access->staffMayAssign($actor, $ticket) && ! $agent->can('support.create')) {
            throw SupportTicketRefused::because('agent', 'assigned_to');
        }

        if ($department !== null && ! $department->is_active) {
            throw SupportTicketRefused::because('department', 'department');
        }

        if ($department !== null && $agent === null && $department->id !== $ticket->support_department_id) {
            $agent = $this->autoAssign->pick($department, except: [$actor->id]);
        }

        $routed = $this->database->transaction(function () use ($actor, $ticket, $department, $agent, $reason) {
            /** @var SupportTicket $locked */
            $locked = SupportTicket::query()->lockForUpdate()->with(['department', 'assignee'])->findOrFail($ticket->id);
            $changed = false;

            if ($department !== null && $department->id !== $locked->support_department_id) {
                $this->event($locked, $actor, SupportTicketEvent::TRANSFERRED, $locked->department?->name, $department->name, $reason);
                $locked->support_department_id = $department->id;
                $changed = true;

                if ($agent === null) {
                    $locked->assigned_to = null;
                }
            }

            if ($agent !== null && $agent->id !== $locked->assigned_to) {
                $this->event($locked, $actor, SupportTicketEvent::ASSIGNED, $locked->assignee?->name, $agent->name, $reason);
                $locked->assigned_to = $agent->id;
                $changed = true;
            }

            if (! $changed) {
                throw SupportTicketRefused::because('no_change', 'assigned_to');
            }

            $locked->save();

            return $locked;
        });

        $this->announce->routed($routed, $actor, (string) Str::ulid());

        return $routed;
    }

    public function unassign(User $actor, SupportTicket $ticket, ?string $reason = null): SupportTicket
    {
        if (! $this->access->staffMayAssign($actor, $ticket)) {
            throw SupportTicketRefused::because('not_allowed', 'assigned_to');
        }

        return $this->database->transaction(function () use ($actor, $ticket, $reason) {
            /** @var SupportTicket $locked */
            $locked = SupportTicket::query()->lockForUpdate()->with('assignee')->findOrFail($ticket->id);

            if ($locked->assigned_to === null) {
                throw SupportTicketRefused::because('no_change', 'assigned_to');
            }

            $this->event($locked, $actor, SupportTicketEvent::ASSIGNED, $locked->assignee?->name, null, $reason);
            $locked->assigned_to = null;
            $locked->save();

            return $locked;
        });
    }

    public function priority(User $actor, SupportTicket $ticket, SupportTicketPriority $priority, ?string $reason = null): SupportTicket
    {
        if (! $this->access->staffMayEdit($actor, $ticket)) {
            throw SupportTicketRefused::because('not_allowed', 'priority');
        }

        return $this->database->transaction(function () use ($actor, $ticket, $priority, $reason) {
            /** @var SupportTicket $locked */
            $locked = SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);

            if ($locked->priority === $priority) {
                throw SupportTicketRefused::because('no_change', 'priority');
            }

            $this->event($locked, $actor, SupportTicketEvent::PRIORITY, $locked->priority->value, $priority->value, $reason);
            $locked->priority = $priority;
            $locked->save();

            return $locked;
        });
    }

    protected function event(SupportTicket $ticket, User $actor, string $type, ?string $from, ?string $to, ?string $reason): void
    {
        $ticket->events()->create([
            'actor_id' => $actor->id,
            'type' => $type,
            'from_value' => $from,
            'to_value' => $to,
            'reason' => filled($reason) ? trim((string) $reason) : null,
            'is_public' => false,
            'created_at' => CarbonImmutable::now(),
        ]);
    }
}
