<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportNotificationKind;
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
 * The partner side hears twice over: in the app, and by email — always — and
 * SMS when switched on ({@see NotifySupportTicketPartners}). The email carries
 * the agent's reply and is signed by the agent whose action it was; an update
 * the partner made themselves is signed by the company.
 *
 * Internal notes never reach here: nothing partner-facing is built from them.
 */
class AnnounceSupportTicketEvent
{
    public function __construct(protected NotifySupportTicketPartners $partners) {}

    /** A partner opened a ticket: the department (or assignee) hears, the partner gets an acknowledgement. */
    public function opened(SupportTicket $ticket): void
    {
        $this->after(function () use ($ticket) {
            $this->send($this->staffFor($ticket), 'support.ticket.opened', $ticket, 'opened');
            $this->send($this->openerOf($ticket), 'support.ticket.received', $ticket, 'opened');
            $this->partners->handle($ticket, SupportNotificationKind::Created, 'opened', $this->partnersFor($ticket));
        });
    }

    public function partnerReplied(SupportTicket $ticket, string $messageId): void
    {
        // Staff are told who it was: a partner or a vendor (D137).
        $event = $ticket->isVendors() ? 'support.ticket.vendor_replied' : 'support.ticket.partner_replied';

        $this->after(fn () => $this->send($this->staffFor($ticket), $event, $ticket, $messageId));
    }

    /** An agent's public reply: the partner side hears, with the reply itself in the email. */
    public function agentReplied(SupportTicket $ticket, string $messageId, ?User $agent = null): void
    {
        $this->after(function () use ($ticket, $messageId, $agent) {
            $partners = $this->partnersFor($ticket);
            $this->send($partners, 'support.ticket.agent_replied', $ticket, $messageId);
            $this->partners->handle($ticket, SupportNotificationKind::Replied, $messageId, $partners, $agent, $messageId);
        });
    }

    /**
     * In progress, awaiting the partner's reply, resolved, closed: the partner side hears.
     * `closed_by_partner` is the partner's own doing, confirmed and signed by the company.
     */
    public function statusChanged(SupportTicket $ticket, string $status, string $occurrence, ?User $agent = null): void
    {
        $this->after(function () use ($ticket, $status, $occurrence, $agent) {
            $partners = $this->partnersFor($ticket);
            $this->send($partners, 'support.ticket.'.$status, $ticket, $occurrence);
            $this->partners->handle($ticket, SupportNotificationKind::forStatus($ticket->status), $occurrence, $partners, $agent);
        });
    }

    /** Reopened, by staff or by the partner: the team hears, and the partner side is told it is open again. */
    public function reopened(SupportTicket $ticket, string $occurrence, ?User $agent = null): void
    {
        $this->after(function () use ($ticket, $occurrence, $agent) {
            $this->send($this->staffFor($ticket), 'support.ticket.reopened', $ticket, $occurrence);
            $this->partners->handle($ticket, SupportNotificationKind::Reopened, $occurrence, $this->partnersFor($ticket), $agent);
        });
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
     * Who opened it: the partner's member, or the vendor itself.
     *
     * @return Collection<int, User|Supplier>
     */
    protected function openerOf(SupportTicket $ticket): Collection
    {
        $opener = $ticket->isVendors() ? $ticket->supplier : $ticket->creator;

        return $opener === null ? collect() : collect([$opener]);
    }

    /**
     * The person who opened it, and every member of the business who may manage
     * support, without repeats. A vendor's ticket has the vendor alone (D137).
     *
     * @return Collection<int, User|Supplier>|Collection<int, User>
     */
    protected function partnersFor(SupportTicket $ticket): Collection
    {
        if ($ticket->isVendors()) {
            return $this->openerOf($ticket);
        }

        $members = User::query()
            ->whereIn('id', DB::table('business_account_members')
                ->where('business_account_id', $ticket->business_account_id)
                ->select('user_id'))
            ->get()
            ->filter(fn (User $user) => $user->accountRole()?->hasPermission(AccountPermission::ManageSupport) ?? false);

        $people = array_values($members->all());

        if ($ticket->creator !== null) {
            $people[] = $ticket->creator;
        }

        return collect($people)->unique('id')->values();
    }

    /**
     * @param  Collection<int, User|Supplier>|Collection<int, User>  $recipients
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
