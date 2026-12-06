<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Account\Enums\AccountPermission;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Models\User;
use App\Notifications\Support\SupportTicketActivity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Ramsey\Uuid\Uuid;

/**
 * Who hears about what happened to a ticket, sent after the transaction
 * commits. Each notification's id is derived from the event, the occurrence
 * and the recipient, so a retry writes the same row once.
 *
 * Internal notes never reach here: nothing partner-facing is built from them.
 */
class AnnounceSupportTicketEvent
{
    /** A partner opened a ticket: the department (or assignee) hears, the partner gets an acknowledgement. */
    public function opened(SupportTicket $ticket): void
    {
        $this->after(function () use ($ticket) {
            $this->send($this->staffFor($ticket), 'support.ticket.opened', $ticket, 'opened');
            $this->send(collect([$ticket->creator]), 'support.ticket.received', $ticket, 'opened');
        });
    }

    public function partnerReplied(SupportTicket $ticket, string $messageId): void
    {
        $this->after(fn () => $this->send($this->staffFor($ticket), 'support.ticket.partner_replied', $ticket, $messageId));
    }

    public function agentReplied(SupportTicket $ticket, string $messageId): void
    {
        $this->after(fn () => $this->send($this->partnersFor($ticket), 'support.ticket.agent_replied', $ticket, $messageId));
    }

    /** Resolved, closed, awaiting the partner's reply: the partner side hears. */
    public function statusChanged(SupportTicket $ticket, string $status, string $occurrence): void
    {
        $this->after(fn () => $this->send($this->partnersFor($ticket), 'support.ticket.'.$status, $ticket, $occurrence));
    }

    public function reopened(SupportTicket $ticket, string $occurrence): void
    {
        $this->after(fn () => $this->send($this->staffFor($ticket), 'support.ticket.reopened', $ticket, $occurrence));
    }

    /** Assigned to someone, or moved to another department: whoever is now responsible hears. */
    public function routed(SupportTicket $ticket, User $actor, string $occurrence): void
    {
        $this->after(fn () => $this->send(
            $this->staffFor($ticket)->reject(fn (User $user) => $user->id === $actor->id),
            'support.ticket.assigned',
            $ticket,
            $occurrence,
        ));
    }

    /**
     * The assignee if there is one, otherwise everyone in the department.
     *
     * @return Collection<int, User>
     */
    protected function staffFor(SupportTicket $ticket): Collection
    {
        if ($ticket->assigned_to !== null) {
            return User::query()->whereKey($ticket->assigned_to)->get();
        }

        if ($ticket->support_department_id === null) {
            return collect();
        }

        return User::query()
            ->whereIn('id', DB::table('support_department_members')
                ->where('support_department_id', $ticket->support_department_id)
                ->select('user_id'))
            ->get();
    }

    /**
     * The person who opened it, and every member of the business who may manage
     * support, without repeats.
     *
     * @return Collection<int, User>
     */
    protected function partnersFor(SupportTicket $ticket): Collection
    {
        $members = User::query()
            ->whereIn('id', DB::table('business_account_members')
                ->where('business_account_id', $ticket->business_account_id)
                ->select('user_id'))
            ->get()
            ->filter(fn (User $user) => $user->accountRole()?->hasPermission(AccountPermission::ManageSupport) ?? false);

        return $members->push($ticket->creator)->unique('id')->values();
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    protected function send(Collection $recipients, string $event, SupportTicket $ticket, string $occurrence): void
    {
        foreach ($recipients as $recipient) {
            $notification = new SupportTicketActivity($event, $ticket->reference, $ticket->public_id, $ticket->subject);
            $notification->id = Uuid::uuid5(Uuid::NAMESPACE_URL, "feriwala:{$event}:{$ticket->public_id}:{$occurrence}:{$recipient->public_id}")->toString();

            Notification::send($recipient, $notification);
        }
    }

    protected function after(callable $announce): void
    {
        DB::afterCommit($announce);
    }
}
