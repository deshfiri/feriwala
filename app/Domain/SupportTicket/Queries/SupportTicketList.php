<?php

namespace App\Domain\SupportTicket\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Models\User;
use App\Support\Search\Search;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The ticket lists. A partner's starts from their own account; staff's starts
 * from {@see SupportTicketAccess::scopeForStaff()}. Unread is per reader: the
 * other side wrote after this person last opened it.
 */
class SupportTicketList
{
    public const PER_PAGE = 20;

    public function __construct(protected SupportTicketAccess $access) {}

    /**
     * @param  array{search?: string|null, status?: string|null, category?: string|null, priority?: string|null, unread?: bool, from?: string|null, to?: string|null}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function forPartner(BusinessAccount $account, User $reader, array $filters): LengthAwarePaginator
    {
        // The same narrowing the staff list offers, on the partner's own tickets.
        $query = SupportTicket::query()
            ->where('business_account_id', $account->id)
            ->when($filters['category'] ?? null, fn (Builder $q, string $category) => $q->whereHas('category', fn ($c) => $c->where('public_id', $category)))
            ->when(SupportTicketPriority::tryFrom((string) ($filters['priority'] ?? '')), fn (Builder $q, SupportTicketPriority $priority) => $q->where('priority', $priority))
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->whereDate('created_at', '<=', $to));

        return $this->filtered($query, $filters, $reader, 'last_agent_message_at', staff: false)
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (SupportTicket $ticket) => $this->row($ticket, staff: false));
    }

    /**
     * A vendor's own tickets (D137), narrowed the way a partner's are.
     *
     * @param  array{search?: string|null, status?: string|null, category?: string|null, priority?: string|null, unread?: bool, from?: string|null, to?: string|null}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function forVendor(Supplier $supplier, array $filters): LengthAwarePaginator
    {
        $query = SupportTicket::query()
            ->where('supplier_id', $supplier->id)
            ->when($filters['category'] ?? null, fn (Builder $q, string $category) => $q->whereHas('category', fn ($c) => $c->where('public_id', $category)))
            ->when(SupportTicketPriority::tryFrom((string) ($filters['priority'] ?? '')), fn (Builder $q, SupportTicketPriority $priority) => $q->where('priority', $priority))
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->whereDate('created_at', '<=', $to));

        return $this->filtered($query, $filters, $supplier, 'last_agent_message_at', staff: false)
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (SupportTicket $ticket) => $this->row($ticket, staff: false));
    }

    /**
     * Counts per status for a vendor's summary (D137).
     *
     * @return array<string, int>
     */
    public function vendorCounts(Supplier $supplier): array
    {
        $counts = SupportTicket::query()
            ->where('supplier_id', $supplier->id)
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return collect(SupportTicketStatus::cases())
            ->mapWithKeys(fn (SupportTicketStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])
            ->all();
    }

    /**
     * Counts per status for the partner's summary, across their whole account.
     *
     * @return array<string, int>
     */
    public function partnerCounts(BusinessAccount $account): array
    {
        $counts = SupportTicket::query()
            ->where('business_account_id', $account->id)
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return collect(SupportTicketStatus::cases())
            ->mapWithKeys(fn (SupportTicketStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])
            ->all();
    }

    /**
     * @param  array{search?: string|null, status?: string|null, category?: string|null, department?: string|null, assignee?: string|null, priority?: string|null, unread?: bool, from?: string|null, to?: string|null, sort?: string|null}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function forStaff(User $reader, array $filters): LengthAwarePaginator
    {
        $query = $this->access->scopeForStaff(SupportTicket::query(), $reader);

        $query
            ->when($filters['category'] ?? null, fn (Builder $q, string $category) => $q->whereHas('category', fn ($c) => $c->where('public_id', $category)))
            ->when($filters['department'] ?? null, fn (Builder $q, string $department) => $department === 'none'
                ? $q->whereNull('support_department_id')
                : $q->whereHas('department', fn ($d) => $d->where('public_id', $department)))
            ->when($filters['assignee'] ?? null, fn (Builder $q, string $assignee) => match ($assignee) {
                'me' => $q->where('assigned_to', $reader->id),
                'none' => $q->whereNull('assigned_to'),
                default => $q->whereHas('assignee', fn ($u) => $u->where('public_id', $assignee)),
            })
            ->when(SupportTicketPriority::tryFrom((string) ($filters['priority'] ?? '')), fn (Builder $q, SupportTicketPriority $priority) => $q->where('priority', $priority))
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->whereDate('created_at', '<=', $to));

        $sort = ($filters['sort'] ?? null) === 'created' ? 'created_at' : 'last_activity_at';

        return $this->filtered($query, $filters, $reader, 'last_partner_message_at', staff: true, sort: $sort)
            ->with(['account:id,public_id,name', 'supplier:id,public_id,business_name', 'category', 'department', 'assignee:id,public_id,name'])
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (SupportTicket $ticket) => $this->row($ticket, staff: true));
    }

    /**
     * @return array<string, int>
     */
    public function staffCounts(User $reader): array
    {
        $base = fn () => $this->access->scopeForStaff(SupportTicket::query(), $reader);

        $counts = $base()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            ...collect(SupportTicketStatus::cases())
                ->mapWithKeys(fn (SupportTicketStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])
                ->all(),
            'unassigned' => $base()->whereNull('assigned_to')->whereIn('status', $this->activeValues())->count(),
            'mine' => $base()->where('assigned_to', $reader->id)->whereIn('status', $this->activeValues())->count(),
        ];
    }

    /**
     * @param  Builder<SupportTicket>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<SupportTicket>
     */
    protected function filtered(Builder $query, array $filters, User|Supplier $reader, string $otherSideColumn, bool $staff, string $sort = 'last_activity_at'): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = (string) ($filters['status'] ?? '');
        // What a vendor read is kept against the vendor, a person's against them (D137).
        $readerColumn = $reader instanceof Supplier ? 'support_ticket_reads.supplier_id' : 'support_ticket_reads.user_id';

        return $query
            ->select('support_tickets.*')
            ->selectSub(
                fn ($sub) => $sub->from('support_ticket_reads')
                    ->select('last_read_at')
                    ->whereColumn('support_ticket_reads.support_ticket_id', 'support_tickets.id')
                    ->where($readerColumn, $reader->id)
                    ->limit(1),
                'reader_last_read_at',
            )
            // The newest message, for the line under the subject: a partner's
            // list only ever reads what the partner may see, never a note.
            ->selectSub(
                fn ($sub) => $sub->from('support_ticket_messages')
                    ->selectRaw("json_build_object('body', left(support_ticket_messages.body, 300), 'from', support_ticket_messages.author_type, 'visibility', support_ticket_messages.visibility)")
                    ->whereColumn('support_ticket_messages.support_ticket_id', 'support_tickets.id')
                    ->when(! $staff, fn ($q) => $q->where('support_ticket_messages.visibility', SupportTicketMessage::PUBLIC))
                    ->orderByDesc('support_ticket_messages.id')
                    ->limit(1),
                'latest_message',
            )
            ->with(['category', 'assignee:id,public_id,name'])
            ->when($search !== '', fn (Builder $q) => Search::in($q, $search, [
                Search::code('support_tickets.reference'),
                Search::text('support_tickets.subject'),
                // A partner's list is their own tickets: only staff look across partners.
                ...($staff ? [Search::partner('support_tickets.business_account_id'), Search::vendor('support_tickets.supplier_id')] : []),
            ]))
            ->when($status === 'active', fn (Builder $q) => $q->whereIn('status', $this->activeValues()))
            ->when(SupportTicketStatus::tryFrom($status), fn (Builder $q, SupportTicketStatus $s) => $q->where('status', $s))
            ->when(($filters['unread'] ?? false) === true, fn (Builder $q) => $q->whereNotNull($otherSideColumn)
                ->where(fn (Builder $inner) => $inner
                    ->whereNotExists(fn ($r) => $r->from('support_ticket_reads')
                        ->whereColumn('support_ticket_reads.support_ticket_id', 'support_tickets.id')
                        ->where($readerColumn, $reader->id))
                    ->orWhereExists(fn ($r) => $r->from('support_ticket_reads')
                        ->whereColumn('support_ticket_reads.support_ticket_id', 'support_tickets.id')
                        ->where($readerColumn, $reader->id)
                        ->whereColumn('support_ticket_reads.last_read_at', '<', 'support_tickets.'.$otherSideColumn))))
            ->orderByDesc($sort)
            ->orderByDesc('id');
    }

    /**
     * @return list<string>
     */
    protected function activeValues(): array
    {
        return [SupportTicketStatus::Open->value, SupportTicketStatus::InProgress->value, SupportTicketStatus::AwaitingReply->value];
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(SupportTicket $ticket, bool $staff): array
    {
        $other = $staff ? $ticket->last_partner_message_at : $ticket->last_agent_message_at;
        $readAt = $ticket->getAttribute('reader_last_read_at');
        /** @var array{body?: string|null, from?: string|null, visibility?: string|null}|null $latest */
        $latest = json_decode((string) $ticket->getAttribute('latest_message'), true);
        $latest = is_array($latest) ? $latest : null;

        return [
            'id' => $ticket->public_id,
            'reference' => $ticket->reference,
            'subject' => $ticket->subject,
            'category' => $ticket->category->displayName(),
            'status' => $ticket->status->value,
            'status_label' => $ticket->status->label(),
            'status_tone' => $ticket->status->tone(),
            'assignee' => $ticket->assignee?->name,
            'created_at' => $ticket->created_at->toIso8601String(),
            'last_activity_at' => $ticket->last_activity_at->toIso8601String(),
            'unread' => $other !== null && ($readAt === null || $other->greaterThan(CarbonImmutable::parse((string) $readAt))),
            'preview' => $latest === null ? null : Str::of((string) ($latest['body'] ?? ''))->squish()->limit(140)->value(),
            'preview_from' => $latest['from'] ?? null,
            'preview_internal' => $staff && ($latest['visibility'] ?? null) === SupportTicketMessage::INTERNAL,
            ...($staff ? [
                'partner' => $ticket->customerName(),
                // Whose it is, so the queue can say "Vendor" beside the name (D137).
                'customer_kind' => $ticket->isVendors() ? 'vendor' : 'partner',
                'department' => $ticket->department?->name,
                'priority' => $ticket->priority->value,
                'priority_label' => $ticket->priority->label(),
                'priority_tone' => $ticket->priority->tone(),
                'waiting_since' => $this->waitingSince($ticket)?->toIso8601String(),
            ] : []),
        ];
    }

    /**
     * Since when the partner has waited for Banij's reply: their last message,
     * while the ticket is still Banij's to answer (open or in progress) and no
     * agent has written since. Null when Banij is waiting on the partner, or the
     * ticket is resolved or closed.
     */
    protected function waitingSince(SupportTicket $ticket): ?CarbonImmutable
    {
        $partner = $ticket->last_partner_message_at;
        $agent = $ticket->last_agent_message_at;

        if (! in_array($ticket->status, [SupportTicketStatus::Open, SupportTicketStatus::InProgress], true) || $partner === null) {
            return null;
        }

        return $agent === null || $partner->greaterThan($agent) ? $partner : null;
    }
}
