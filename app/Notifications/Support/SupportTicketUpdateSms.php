<?php

namespace App\Notifications\Support;

use App\Domain\Notification\Enums\SmsEvent;
use App\Integrations\Sms\Data\SmsMessage;
use App\Support\Localization\Locale;
use Illuminate\Notifications\Notification;

/**
 * The text a partner gets about their support ticket when SMS is switched on
 * under Admin → Support → Settings: one short line and a short link to the
 * ticket. Handed to the `sms` channel, which keeps one message per update and
 * retries the provider.
 */
class SupportTicketUpdateSms extends Notification
{
    public function __construct(
        public readonly string $body,
        public readonly Locale $smsLocale,
        public readonly string $dedupeKey,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['sms'];
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return new SmsMessage(
            to: '',
            body: $this->body,
            locale: $this->smsLocale,
            event: SmsEvent::SupportTicketUpdate->value,
        );
    }

    /** One text per update and person, however often the job runs. */
    public function smsDedupeKey(): string
    {
        return 'support_ticket_update:'.$this->dedupeKey;
    }
}
