<?php

namespace App\Domain\SupportTicket\Queries;

use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketAttachment;
use App\Domain\SupportTicket\Models\SupportTicketEvent;
use App\Domain\SupportTicket\Models\SupportTicketFeedback;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * One ticket as a conversation. The partner's view is built from public
 * messages and public events only, filtered in the query: an internal note is
 * never loaded for a partner, so it cannot leak through a forgotten check in a
 * page. Staff see everything, notes marked as such.
 */
class SupportTicketThread
{
    /** The newest messages shown; older ones are summarised as a count. */
    public const MESSAGE_LIMIT = 200;

    /**
     * `$attachmentRoute` names the route each file is opened through: the web's
     * by default, the mobile API's for the app, where the bearer token reaches it.
     *
     * @return array<string, mixed>
     */
    public function forPartner(SupportTicket $ticket, User|Supplier $reader, string $attachmentRoute = 'support.attachments.show'): array
    {
        $ticket->loadMissing(['category', 'website', 'assignee']);

        $feedback = SupportTicketFeedback::query()
            ->where('support_ticket_id', $ticket->id)
            ->where('resolution_cycle', $ticket->resolution_cycle)
            ->first();

        return [
            'ticket' => [
                ...$this->summary($ticket),
                'feedback' => $feedback === null ? null : ['rating' => $feedback->rating, 'comment' => $feedback->comment],
                'can' => [
                    'reply' => $ticket->status->isActive(),
                    'close' => $ticket->status !== SupportTicketStatus::Closed,
                    'reopen' => $ticket->canBeReopenedByPartner(),
                    'rate' => $feedback === null && $ticket->resolved_at !== null
                        && in_array($ticket->status, [SupportTicketStatus::Resolved, SupportTicketStatus::Closed], true),
                ],
            ],
            ...$this->conversation($ticket, staff: false, attachmentRoute: $attachmentRoute),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forStaff(SupportTicket $ticket): array
    {
        $ticket->loadMissing(['category', 'website', 'assignee', 'department', 'account', 'creator', 'supplier']);

        $feedback = SupportTicketFeedback::query()->where('support_ticket_id', $ticket->id)->orderBy('resolution_cycle')->get();

        return [
            'ticket' => [
                ...$this->summary($ticket),
                'priority' => $ticket->priority->value,
                'priority_label' => $ticket->priority->label(),
                'priority_tone' => $ticket->priority->tone(),
                'department' => $ticket->department === null ? null : ['id' => $ticket->department->public_id, 'name' => $ticket->department->name],
                'assignee_id' => $ticket->assignee?->public_id,
                // Whose ticket it is: a partner business or a vendor (D137).
                'partner' => $ticket->isVendors()
                    ? ['id' => (string) $ticket->supplier?->public_id, 'name' => $ticket->customerName(), 'kind' => 'vendor']
                    : ['id' => (string) $ticket->account?->public_id, 'name' => $ticket->customerName(), 'kind' => 'partner'],
                'opened_by' => $ticket->isVendors()
                    ? ['name' => (string) ($ticket->supplier?->contact_person_name ?: $ticket->supplier?->business_name), 'email' => $ticket->supplier?->email]
                    : ['name' => (string) $ticket->creator?->name, 'email' => $ticket->creator?->email],
                'first_response_at' => $ticket->first_response_at?->toIso8601String(),
                'transitions' => array_map(
                    fn (SupportTicketStatus $status) => ['value' => $status->value, 'label' => $status->label()],
                    $ticket->status->transitionsTo(),
                ),
                'feedback' => $feedback->map(fn (SupportTicketFeedback $row) => [
                    'cycle' => $row->resolution_cycle,
                    'rating' => $row->rating,
                    'comment' => $row->comment,
                ])->values()->all(),
            ],
            ...$this->conversation($ticket, staff: true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function summary(SupportTicket $ticket): array
    {
        return [
            'id' => $ticket->public_id,
            'reference' => $ticket->reference,
            'subject' => $ticket->subject,
            'status' => $ticket->status->value,
            'status_label' => $ticket->status->label(),
            'status_tone' => $ticket->status->tone(),
            'category' => $ticket->category->displayName(),
            'website' => $ticket->website?->name,
            'related' => $ticket->related_kind === null ? null : [
                'kind' => $ticket->related_kind,
                'label' => $ticket->related_label,
            ],
            'assignee' => $ticket->assignee?->name,
            'resolution_summary' => $ticket->resolution_summary,
            'resolved_at' => $ticket->resolved_at?->toIso8601String(),
            'closed_at' => $ticket->closed_at?->toIso8601String(),
            'created_at' => $ticket->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array{messages: list<array<string, mixed>>, older_messages: int, history: list<array<string, mixed>>}
     */
    protected function conversation(SupportTicket $ticket, bool $staff, string $attachmentRoute = 'support.attachments.show'): array
    {
        $messages = SupportTicketMessage::query()
            ->where('support_ticket_id', $ticket->id)
            ->when(! $staff, fn (Builder $q) => $q->where('visibility', SupportTicketMessage::PUBLIC))
            ->with(['author:id,name', 'attachments'])
            ->orderByDesc('id')
            ->limit(self::MESSAGE_LIMIT + 1)
            ->get();

        $older = $messages->count() > self::MESSAGE_LIMIT
            ? SupportTicketMessage::query()->where('support_ticket_id', $ticket->id)
                ->when(! $staff, fn (Builder $q) => $q->where('visibility', SupportTicketMessage::PUBLIC))
                ->count() - self::MESSAGE_LIMIT
            : 0;

        $events = SupportTicketEvent::query()
            ->where('support_ticket_id', $ticket->id)
            ->when(! $staff, fn (Builder $q) => $q->where('is_public', true))
            ->with('actor:id,name')
            ->orderBy('id')
            ->get();

        return [
            'messages' => array_values($messages->take(self::MESSAGE_LIMIT)->reverse()->map(fn (SupportTicketMessage $message) => [
                'id' => $message->public_id,
                // A vendor's message has no user: it is the vendor's own (D137).
                'author' => $message->author->name ?? ($message->author_type === SupportTicketMessage::BY_VENDOR ? $ticket->customerName() : ''),
                'from' => $message->author_type,
                'internal' => $message->isInternal(),
                'body' => $message->body,
                'created_at' => $message->created_at->toIso8601String(),
                'attachments' => $message->attachments->map(fn (SupportTicketAttachment $file) => [
                    'id' => $file->public_id,
                    'name' => $file->display_name,
                    'mime_type' => $file->mime_type,
                    'size_bytes' => $file->size_bytes,
                    'url' => $staff
                        ? route('admin.support.attachments.show', [$ticket->public_id, $file->public_id])
                        : route($attachmentRoute, [$ticket->public_id, $file->public_id]),
                ])->values()->all(),
            ])->all()),
            'older_messages' => max(0, $older),
            'history' => array_values($events->map(fn (SupportTicketEvent $event) => [
                'type' => $event->type,
                'from' => $this->eventValue($event, $event->from_value),
                'to' => $this->eventValue($event, $event->to_value),
                'reason' => $staff || $event->type === SupportTicketEvent::STATUS ? $event->reason : null,
                'actor' => $staff ? $event->actor?->name : null,
                'at' => $event->created_at->toIso8601String(),
            ])->all()),
        ];
    }

    protected function eventValue(SupportTicketEvent $event, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($event->type) {
            SupportTicketEvent::STATUS => SupportTicketStatus::tryFrom($value)?->label() ?? $value,
            SupportTicketEvent::PRIORITY => SupportTicketPriority::tryFrom($value)?->label() ?? $value,
            default => $value,
        };
    }
}
