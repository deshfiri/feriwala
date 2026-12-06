<?php

namespace App\Notifications\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;

/**
 * Something happened to a support ticket. In-app only: an ordinary ticket
 * update never costs an SMS. The bell builds the title and link at read time
 * from `event` and `ticket`.
 */
class SupportTicketActivity extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $event,
        public readonly string $reference,
        public readonly string $ticketId,
        public readonly string $subject,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->id === null || ! DatabaseNotification::query()->whereKey($this->id)->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->event,
            'reference' => $this->reference,
            'ticket' => $this->ticketId,
            'subject' => mb_substr($this->subject, 0, 120),
        ];
    }
}
