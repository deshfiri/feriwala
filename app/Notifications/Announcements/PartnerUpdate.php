<?php

namespace App\Notifications\Announcements;

use App\Domain\Notification\Channels\SmsChannel;
use App\Domain\Notification\Enums\SmsEvent;
use App\Integrations\Sms\Data\SmsMessage;
use App\Models\User;
use App\Support\Localization\Locale;
use App\Support\Security\SafeHtml;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An update Banij sends a partner (Admin → Partner updates), on one channel.
 *
 * Sent one channel at a time by DeliverPartnerAnnouncement, so each channel's
 * outcome is recorded on its own. The email is in Banij's own design (logo,
 * colours, company details) with the update's text in the middle; the SMS is
 * its own shorter wording; the bell shows the email's subject.
 */
class PartnerUpdate extends Notification
{
    /**
     * @param  'mail'|'sms'|'database'  $channel
     */
    public function __construct(
        public readonly string $announcementId,
        public readonly string $channel,
        public readonly ?string $subject,
        public readonly ?string $body,
        public readonly ?string $smsBody,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel === 'sms' ? SmsChannel::class : $this->channel];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) $this->subject)
            ->markdown('mail.partner-update', [
                // An update written before the editor arrived is plain text.
                'body' => SafeHtml::looksLikeHtml($this->body) ? (string) $this->body : SafeHtml::fromPlainText($this->body),
                'name' => $notifiable instanceof User ? $notifiable->name : null,
            ]);
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return new SmsMessage(
            to: '',
            body: (string) $this->smsBody,
            locale: Locale::default(),
            event: SmsEvent::PartnerAnnouncement->value,
        );
    }

    /** One SMS per update per person, however often the send is retried. */
    public function smsDedupeKey(): string
    {
        return 'partner-update:'.$this->announcementId;
    }

    /**
     * The bell: "Update from Banij", with the subject beneath.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'announcement.published',
            'announcement' => $this->announcementId,
            'note' => $this->subject,
        ];
    }
}
