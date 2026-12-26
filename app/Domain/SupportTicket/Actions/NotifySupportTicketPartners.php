<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportDeliveryStatus;
use App\Domain\SupportTicket\Enums\SupportNotificationKind;
use App\Domain\SupportTicket\Jobs\DeliverSupportTicketNotification;
use App\Domain\SupportTicket\Models\SupportNotificationDelivery;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Domain\SupportTicket\SupportNotificationSettings;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Tells a ticket's partner side what happened: an email to each person, always,
 * and a text as well while SMS is switched on under Admin → Support → Settings.
 *
 * One log row per person and channel, written before anything is sent, so the
 * log shows pending, sent, failed and skipped alike. Each row's dedupe key is
 * the ticket, the occurrence, the person and the channel — not what happened —
 * so a reply that also resolves the ticket sends one email (the reply, showing
 * the new status), and a retried event adds nothing.
 *
 * Sending is the queue's job ({@see DeliverSupportTicketNotification}), each row
 * on its own: a text that fails never holds up an email, and neither holds up
 * the ticket.
 */
class NotifySupportTicketPartners
{
    public function __construct(
        protected DatabaseManager $database,
        protected SupportNotificationSettings $settings,
    ) {}

    /**
     * @param  Collection<int, User|Supplier>|Collection<int, User>  $recipients  a partner's members, or the vendor (D137)
     */
    public function handle(
        SupportTicket $ticket,
        SupportNotificationKind $kind,
        string $occurrence,
        Collection $recipients,
        ?User $agent = null,
        ?string $messageId = null,
    ): void {
        $channels = [SupportNotificationDelivery::MAIL];

        if ($this->settings->smsEnabled()) {
            $channels[] = SupportNotificationDelivery::SMS;
        }

        $messageKey = $messageId === null ? null : SupportTicketMessage::query()
            ->where('public_id', $messageId)
            ->where('support_ticket_id', $ticket->id)
            ->value('id');

        $now = CarbonImmutable::now();

        foreach ($recipients->unique(fn (User|Supplier $who) => $who::class.$who->id) as $recipient) {
            foreach ($channels as $channel) {
                $address = $channel === SupportNotificationDelivery::MAIL
                    ? (filled($recipient->email) ? $recipient->email : null)
                    : $recipient->routeNotificationForSms();

                $delivery = $this->record([
                    'support_ticket_id' => $ticket->id,
                    'user_id' => $recipient instanceof User ? $recipient->id : null,
                    'supplier_id' => $recipient instanceof Supplier ? $recipient->id : null,
                    'agent_id' => $agent?->id,
                    'support_ticket_message_id' => $messageKey,
                    'kind' => $kind,
                    'channel' => $channel,
                    'recipient' => $address,
                    'ticket_status' => $ticket->status,
                    'status' => $address === null ? SupportDeliveryStatus::Skipped : SupportDeliveryStatus::Pending,
                    'error' => $address === null ? __('support.deliveries.no_'.$channel) : null,
                    'dedupe_key' => hash('sha256', "support:{$ticket->public_id}:{$occurrence}:{$recipient->public_id}:{$channel}"),
                    'occurred_at' => $now,
                ]);

                if ($delivery?->status === SupportDeliveryStatus::Pending) {
                    DeliverSupportTicketNotification::dispatch($delivery->id)->afterCommit();
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function record(array $attributes): ?SupportNotificationDelivery
    {
        try {
            // A savepoint, so the duplicate we expect cannot abort a surrounding transaction.
            return $this->database->transaction(fn () => SupportNotificationDelivery::query()->create($attributes));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }
}
