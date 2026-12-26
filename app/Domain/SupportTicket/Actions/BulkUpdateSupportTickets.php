<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Models\User;

/**
 * One change to many tickets at once, from the support queue: their status,
 * the agent they are assigned to, or their priority.
 *
 * Each ticket goes through exactly the step a change to it alone takes, with
 * its own permission, its own legal moves and its own history entry and
 * notification; nothing here decides anything those steps do not. A ticket
 * already that way is counted as unchanged; one the rules refuse is named with
 * the reason, and the others still change. A ticket the person may not see is
 * refused as not found, never named.
 */
class BulkUpdateSupportTickets
{
    /** The most tickets one bulk change takes: a page of the queue at its largest. */
    public const MAX = 100;

    public function __construct(
        protected SupportTicketAccess $access,
        protected ChangeSupportTicketStatus $statuses,
        protected RouteSupportTicket $routes,
    ) {}

    /**
     * @param  list<string>  $ids  the tickets' public ids
     * @return array{changed: int, unchanged: int, refused: list<array{name: string|null, reason: string}>}
     */
    public function status(User $actor, array $ids, SupportTicketStatus $to, ?string $reason = null, ?string $resolution = null): array
    {
        return $this->each($actor, $ids, function (SupportTicket $ticket) use ($actor, $to, $reason, $resolution): bool {
            if ($ticket->status === $to) {
                return false;
            }

            $this->statuses->byStaff($actor, $ticket, $to, $reason, $resolution);

            return true;
        });
    }

    /**
     * Give the tickets to one agent, or to nobody.
     *
     * @param  list<string>  $ids
     * @return array{changed: int, unchanged: int, refused: list<array{name: string|null, reason: string}>}
     */
    public function assign(User $actor, array $ids, ?User $agent, ?string $reason = null): array
    {
        return $this->each($actor, $ids, function (SupportTicket $ticket) use ($actor, $agent, $reason): bool {
            if ($ticket->assigned_to === $agent?->id) {
                return false;
            }

            if (! $this->access->staffMayTransfer($actor, $ticket)) {
                throw SupportTicketRefused::because('not_allowed', 'assigned_to');
            }

            $agent === null
                ? $this->routes->unassign($actor, $ticket, $reason)
                : $this->routes->assign($actor, $ticket, null, $agent, $reason);

            return true;
        });
    }

    /**
     * @param  list<string>  $ids
     * @return array{changed: int, unchanged: int, refused: list<array{name: string|null, reason: string}>}
     */
    public function priority(User $actor, array $ids, SupportTicketPriority $priority, ?string $reason = null): array
    {
        return $this->each($actor, $ids, function (SupportTicket $ticket) use ($actor, $priority, $reason): bool {
            if ($ticket->priority === $priority) {
                return false;
            }

            $this->routes->priority($actor, $ticket, $priority, $reason);

            return true;
        });
    }

    /**
     * @param  list<string>  $ids
     * @param  callable(SupportTicket): bool  $change  whether it changed the ticket
     * @return array{changed: int, unchanged: int, refused: list<array{name: string|null, reason: string}>}
     */
    protected function each(User $actor, array $ids, callable $change): array
    {
        $ids = array_values(array_unique($ids));
        $tickets = $this->access->scopeForStaff(SupportTicket::query(), $actor)
            ->whereIn('public_id', $ids)
            ->get()
            ->keyBy('public_id');

        $result = ['changed' => 0, 'unchanged' => 0, 'refused' => []];

        foreach ($ids as $id) {
            $ticket = $tickets->get($id);

            if (! $ticket instanceof SupportTicket) {
                $result['refused'][] = ['name' => null, 'reason' => __('support.errors.not_found')];

                continue;
            }

            try {
                $change($ticket) ? $result['changed']++ : $result['unchanged']++;
            } catch (SupportTicketRefused $refused) {
                $result['refused'][] = ['name' => $ticket->reference, 'reason' => $refused->getMessage()];
            }
        }

        return $result;
    }
}
