<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * An agent changes the words of a message they sent (D157): a reply or an
 * internal note, their own only. Its files, its place in the conversation and
 * who may see it stay as they were.
 *
 * Everybody on the ticket sees that it was edited, and the audit log keeps what
 * it said before. Nobody is notified again, and an email or SMS already sent
 * keeps the old words.
 */
class EditSupportMessage
{
    public function __construct(
        protected DatabaseManager $database,
        protected SupportTicketAccess $access,
        protected RecordAuditLog $audit,
    ) {}

    public function handle(User $editor, SupportTicketMessage $message, string $body): SupportTicketMessage
    {
        return $this->database->transaction(function () use ($editor, $message, $body): SupportTicketMessage {
            // The ticket first, as every other change to it does.
            $ticket = SupportTicket::query()->lockForUpdate()->findOrFail($message->support_ticket_id);
            $locked = SupportTicketMessage::query()->lockForUpdate()->findOrFail($message->id);

            if (! $this->access->staffMayEditMessage($editor, $ticket, $locked)) {
                throw SupportTicketRefused::because('not_allowed', 'body');
            }

            $before = $locked->body;
            $after = trim($body);

            if ($after === '' && ! $locked->attachments()->exists()) {
                throw SupportTicketRefused::because('empty', 'body');
            }

            if ($after === $before) {
                return $locked;
            }

            $locked->forceFill(['body' => $after, 'edited_at' => CarbonImmutable::now()])->save();
            $this->followInResolution($ticket, $locked, $before);

            $this->audit->handle(new AuditEntry(
                action: 'support.message_edited',
                actorId: $editor->id,
                auditableType: SupportTicketMessage::class,
                auditableId: $locked->id,
                before: ['body' => $before],
                after: ['body' => $after, 'ticket' => $ticket->reference],
                module: 'support',
            ));

            return $locked;
        });
    }

    /**
     * A reply that resolved the ticket is also its resolution
     * ({@see PostSupportMessage::asStaff()}), so the two keep saying the same.
     */
    protected function followInResolution(SupportTicket $ticket, SupportTicketMessage $message, string $before): void
    {
        if ($message->isInternal() || $before === '' || $message->body === '') {
            return;
        }

        if ($ticket->resolution_summary === PostSupportMessage::asResolution($before)) {
            $ticket->forceFill(['resolution_summary' => PostSupportMessage::asResolution($message->body)])->save();
        }
    }
}
