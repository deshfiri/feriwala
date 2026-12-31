<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketEvent;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;

/**
 * A message on a ticket: a partner's reply, an agent's public reply, or an
 * agent's internal note. The ticket row is locked so two replies at once both
 * land and the status moves once.
 *
 *   - A partner replying to Awaiting Reply moves it to In Progress.
 *   - A partner cannot write on a closed ticket; they reopen it first.
 *   - The first public agent reply sets the first-response time. An internal
 *     note never does, never notifies the partner, and never moves the status.
 */
class PostSupportMessage
{
    public function __construct(
        protected DatabaseManager $database,
        protected SupportTicketAccess $access,
        protected StoreSupportAttachments $attachments,
        protected AnnounceSupportTicketEvent $announce,
    ) {}

    /**
     * @param  list<UploadedFile>  $files
     */
    public function asPartner(User $author, SupportTicket $ticket, string $body, array $files = []): SupportTicketMessage
    {
        if (! $this->access->partnerOwns($author, $ticket)) {
            throw SupportTicketRefused::because('not_allowed');
        }

        $this->attachments->check($files);

        $message = $this->database->transaction(function () use ($author, $ticket, $body, $files) {
            $locked = $this->lock($ticket);

            if (in_array($locked->status, [SupportTicketStatus::Closed, SupportTicketStatus::Resolved], true)) {
                throw SupportTicketRefused::because('closed_reply', 'body');
            }

            $now = CarbonImmutable::now();
            $message = $this->write($locked, $author, SupportTicketMessage::BY_PARTNER, SupportTicketMessage::PUBLIC, $body, $files);

            if ($locked->status === SupportTicketStatus::AwaitingReply) {
                $this->move($locked, SupportTicketStatus::InProgress, $author, null);
            }

            $locked->forceFill(['last_activity_at' => $now, 'last_partner_message_at' => $now])->save();
            $this->markRead($locked, $author, $now);

            return $message;
        });

        $this->announce->partnerReplied($ticket->refresh(), $message->public_id);

        return $message;
    }

    /**
     * A vendor answering on its own ticket (D137), as a partner does.
     *
     * @param  list<UploadedFile>  $files
     */
    public function asVendor(Supplier $supplier, SupportTicket $ticket, string $body, array $files = []): SupportTicketMessage
    {
        if (! $this->access->vendorOwns($supplier, $ticket)) {
            throw SupportTicketRefused::because('not_allowed');
        }

        $this->attachments->check($files);

        $message = $this->database->transaction(function () use ($supplier, $ticket, $body, $files) {
            $locked = $this->lock($ticket);

            if (in_array($locked->status, [SupportTicketStatus::Closed, SupportTicketStatus::Resolved], true)) {
                throw SupportTicketRefused::because('closed_reply', 'body');
            }

            $now = CarbonImmutable::now();
            $message = $this->write($locked, $supplier, SupportTicketMessage::BY_VENDOR, SupportTicketMessage::PUBLIC, $body, $files);

            if ($locked->status === SupportTicketStatus::AwaitingReply) {
                $this->move($locked, SupportTicketStatus::InProgress, $supplier, null);
            }

            $locked->forceFill(['last_activity_at' => $now, 'last_partner_message_at' => $now])->save();
            $this->markRead($locked, $supplier, $now);

            return $message;
        });

        $this->announce->partnerReplied($ticket->refresh(), $message->public_id);

        return $message;
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function asStaff(User $author, SupportTicket $ticket, string $body, bool $internal, array $files = [], ?SupportTicketStatus $then = null): SupportTicketMessage
    {
        if (! $this->access->staffMayReply($author, $ticket)) {
            throw SupportTicketRefused::because('not_allowed');
        }

        if ($then !== null && ! in_array($then, [SupportTicketStatus::InProgress, SupportTicketStatus::AwaitingReply, SupportTicketStatus::Resolved], true)) {
            throw SupportTicketRefused::because('transition', 'status');
        }

        if ($then !== null && ($internal || ! $this->access->staffMayEdit($author, $ticket))) {
            throw SupportTicketRefused::because('not_allowed', 'status');
        }

        $this->attachments->check($files);

        $message = $this->database->transaction(function () use ($author, $ticket, $body, $internal, $files, $then) {
            $locked = $this->lock($ticket);
            $now = CarbonImmutable::now();

            $message = $this->write($locked, $author, SupportTicketMessage::BY_STAFF, $internal ? SupportTicketMessage::INTERNAL : SupportTicketMessage::PUBLIC, $body, $files);

            if (! $internal) {
                $locked->forceFill([
                    'last_activity_at' => $now,
                    'last_agent_message_at' => $now,
                    'first_response_at' => $locked->first_response_at ?? $now,
                ]);

                // An unassigned ticket is taken by whoever answers it.
                if ($locked->assigned_to === null) {
                    $locked->assigned_to = $author->id;
                    $this->event($locked, $author, SupportTicketEvent::ASSIGNED, null, $author->name, null, false);
                }

                $target = $then ?? ($locked->status === SupportTicketStatus::Open ? SupportTicketStatus::InProgress : null);

                if ($target !== null && $target !== $locked->status) {
                    if (! $locked->canTransitionTo($target)) {
                        throw SupportTicketRefused::because('transition', 'status');
                    }

                    $this->move($locked, $target, $author, null);

                    // Resolving with a reply: the reply is the resolution.
                    if ($target === SupportTicketStatus::Resolved) {
                        $locked->resolution_summary = self::asResolution($body);
                    }
                }

                $locked->save();
            }

            $this->markRead($locked, $author, $now);

            return $message;
        });

        if (! $internal) {
            $fresh = $ticket->refresh();
            $this->announce->agentReplied($fresh, $message->public_id, $author);

            // The same occurrence as the reply: the in-app bell gets both, the email only one (the reply, with the new status).
            if ($then !== null && in_array($then, [SupportTicketStatus::AwaitingReply, SupportTicketStatus::Resolved], true)) {
                $this->announce->statusChanged($fresh, $then->value, $message->public_id, $author);
            }
        }

        return $message;
    }

    /** A reply as the ticket's resolution, which is kept shorter than a message may be. */
    public static function asResolution(string $body): string
    {
        return mb_substr(trim($body), 0, 2000);
    }

    protected function lock(SupportTicket $ticket): SupportTicket
    {
        /** @var SupportTicket */
        return SupportTicket::query()->lockForUpdate()->findOrFail($ticket->id);
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    protected function write(SupportTicket $ticket, User|Supplier $author, string $authorType, string $visibility, string $body, array $files): SupportTicketMessage
    {
        $body = trim($body);

        if ($body === '' && $files === []) {
            throw SupportTicketRefused::because('empty', 'body');
        }

        /** @var SupportTicketMessage $message */
        $message = $ticket->messages()->create([
            'author_id' => $author instanceof User ? $author->id : null,
            'author_type' => $authorType,
            'visibility' => $visibility,
            'body' => $body,
        ]);

        $this->attachments->store($message, $author, $files);

        return $message;
    }

    protected function move(SupportTicket $ticket, SupportTicketStatus $to, User|Supplier $actor, ?string $reason): void
    {
        $from = $ticket->status;
        $ticket->transitionTo($to);

        if ($to === SupportTicketStatus::Resolved) {
            $ticket->resolved_at = CarbonImmutable::now();
        }

        $this->event($ticket, $actor, SupportTicketEvent::STATUS, $from->value, $to->value, $reason, true);
    }

    protected function event(SupportTicket $ticket, User|Supplier $actor, string $type, ?string $from, ?string $to, ?string $reason, bool $public): void
    {
        $ticket->events()->create([
            // A vendor's own move has no user behind it; the ticket says whose it is.
            'actor_id' => $actor instanceof User ? $actor->id : null,
            'type' => $type,
            'from_value' => $from,
            'to_value' => $to,
            'reason' => $reason,
            'is_public' => $public,
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    protected function markRead(SupportTicket $ticket, User|Supplier $reader, CarbonImmutable $at): void
    {
        $ticket->reads()->updateOrCreate(
            $reader instanceof User ? ['user_id' => $reader->id] : ['supplier_id' => $reader->id],
            ['last_read_at' => $at],
        );
    }
}
