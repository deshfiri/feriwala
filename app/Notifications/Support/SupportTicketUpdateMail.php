<?php

namespace App\Notifications\Support;

use App\Domain\SupportTicket\Data\SupportTicketUpdate;
use App\Domain\SupportTicket\Jobs\DeliverSupportTicketNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email a partner gets when something happens to their support ticket, in
 * Banij's own email design (resources/views/vendor/mail/html/message.blade.php).
 *
 * Sent, retried and logged by {@see DeliverSupportTicketNotification},
 * never queued by itself: one log row per email, and the job decides when it is done.
 * Always sent; there is no switch for it.
 */
class SupportTicketUpdateMail extends Notification
{
    public function __construct(public readonly SupportTicketUpdate $update) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->update->subjectLine)
            ->markdown('mail.support-ticket-update', ['update' => $this->update]);
    }
}
