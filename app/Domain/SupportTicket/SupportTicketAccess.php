<?php

namespace App\Domain\SupportTicket;

use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who may reach a support ticket, asked by every controller, query and action.
 *
 * A partner reaches a ticket only through their own business account and only
 * with `support:manage`. Staff need `support.view` and reach a ticket in one
 * of their departments or assigned to them; `support.assign` (supervisors)
 * reaches every ticket. An agent may hand on their own tickets. A business identity never gets the staff side, even
 * if it was handed a platform permission.
 */
class SupportTicketAccess
{
    public function partnerMay(User $user, BusinessAccount $account): bool
    {
        return $user->businessAccount?->id === $account->id
            && ($user->accountRole()?->hasPermission(AccountPermission::ManageSupport) ?? false);
    }

    public function partnerOwns(User $user, SupportTicket $ticket): bool
    {
        $account = $user->businessAccount;

        return $account !== null
            && $account->id === $ticket->business_account_id
            && $this->partnerMay($user, $account);
    }

    /**
     * A vendor reaches only its own tickets (D137). Any vendor that can sign
     * in may ask for help, approved or not: that is when help is needed most.
     */
    public function vendorOwns(Supplier $supplier, SupportTicket $ticket): bool
    {
        return $ticket->supplier_id !== null && $ticket->supplier_id === $supplier->id;
    }

    /** The partner's or the vendor's own ticket, whichever is asking. */
    public function customerOwns(User|Supplier $who, SupportTicket $ticket): bool
    {
        return $who instanceof Supplier ? $this->vendorOwns($who, $ticket) : $this->partnerOwns($who, $ticket);
    }

    public function isStaff(User $user): bool
    {
        return ! CatalogPolicy::isBusinessIdentity($user) && $user->can('support.view');
    }

    public function seesEverything(User $user): bool
    {
        return $this->isStaff($user) && $user->can('support.assign');
    }

    public function staffSees(User $user, SupportTicket $ticket): bool
    {
        if (! $this->isStaff($user)) {
            return false;
        }

        if ($this->seesEverything($user) || $ticket->assigned_to === $user->id) {
            return true;
        }

        return $ticket->support_department_id !== null
            && in_array($ticket->support_department_id, $this->departmentIds($user), true);
    }

    public function staffMayReply(User $user, SupportTicket $ticket): bool
    {
        return $this->staffSees($user, $ticket) && $user->can('support.create');
    }

    /**
     * An agent changes only what they wrote themselves, a supervisor included,
     * and only while they may still answer on the ticket (D157).
     */
    public function staffMayEditMessage(User $user, SupportTicket $ticket, SupportTicketMessage $message): bool
    {
        return $message->support_ticket_id === $ticket->id
            && $message->author_type === SupportTicketMessage::BY_STAFF
            && $message->author_id === $user->id
            && $this->staffMayReply($user, $ticket);
    }

    public function staffMayEdit(User $user, SupportTicket $ticket): bool
    {
        return $this->staffSees($user, $ticket) && $user->can('support.edit');
    }

    public function staffMayAssign(User $user, SupportTicket $ticket): bool
    {
        return $this->staffSees($user, $ticket) && $user->can('support.assign');
    }

    /**
     * Handing a ticket on to a colleague or another department. A supervisor
     * routes any ticket; an agent who answers tickets hands on one that is
     * theirs, or takes or hands on one still unclaimed in their queue.
     */
    public function staffMayTransfer(User $user, SupportTicket $ticket): bool
    {
        if ($this->staffMayAssign($user, $ticket)) {
            return true;
        }

        return $this->staffMayReply($user, $ticket)
            && ($ticket->assigned_to === null || $ticket->assigned_to === $user->id);
    }

    /**
     * Narrow a ticket query to what this member of staff may see.
     *
     * @param  Builder<SupportTicket>  $query
     * @return Builder<SupportTicket>
     */
    public function scopeForStaff(Builder $query, User $user): Builder
    {
        if (! $this->isStaff($user)) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->seesEverything($user)) {
            return $query;
        }

        $departments = $this->departmentIds($user);

        return $query->where(fn (Builder $q) => $q
            ->where('assigned_to', $user->id)
            ->when($departments !== [], fn (Builder $inner) => $inner->orWhereIn('support_department_id', $departments)));
    }

    /**
     * @return list<int>
     */
    public function departmentIds(User $user): array
    {
        /** @var list<int> */
        return DB::table('support_department_members')
            ->join('support_departments', 'support_departments.id', '=', 'support_department_members.support_department_id')
            ->where('support_department_members.user_id', $user->id)
            ->where('support_departments.is_active', true)
            ->pluck('support_departments.id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
