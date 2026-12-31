<?php

namespace App\Notifications\Announcements;

use App\Domain\Notification\Channels\SmsChannel;
use App\Domain\Notification\Enums\AnnouncementKind;
use App\Domain\Notification\Enums\AnnouncementPanel;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Supplier\Models\Supplier;
use App\Integrations\Sms\Data\SmsMessage;
use App\Models\User;
use App\Support\Localization\Locale;
use App\Support\Security\SafeHtml;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A notification from Admin → Notifications on one channel: the email, the SMS
 * or the bell, to a partner's owner or to a vendor. Its kind is its label: the
 * bell titles it by kind (`notification.events`), and the email says it above
 * the message.
 *
 * Everything around the message is in the language its writer chose, whatever
 * the reader's own is (D157): the label, the greeting, the sign-off and the
 * footer of the email, and the bell's title, which is worded from `locale` when
 * it is read ({@see RecentNotifications}).
 */
class AnnouncementMessage extends Notification
{
    public function __construct(
        public readonly string $announcementId,
        public readonly AnnouncementPanel $panel,
        public readonly AnnouncementKind $kind,
        public readonly string $channel,
        public readonly ?string $subject,
        public readonly ?string $body,
        public readonly ?string $smsBody,
        public readonly Locale $language = Locale::English,
    ) {
        $this->locale($language->value);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel === 'sms' ? SmsChannel::class : $this->channel];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) $this->subject)
            ->markdown('mail.announcement', [
                // A message written before the editor arrived is plain text.
                'body' => SafeHtml::looksLikeHtml($this->body) ? (string) $this->body : SafeHtml::fromPlainText($this->body),
                'name' => match (true) {
                    $notifiable instanceof User => $notifiable->name,
                    $notifiable instanceof Supplier => $notifiable->contact_person_name,
                    default => null,
                },
                'kind' => $this->kind->label(),
            ]);
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return new SmsMessage(
            to: '',
            body: (string) $this->smsBody,
            locale: $this->language,
            event: $this->panel->smsEvent()->value,
        );
    }

    public function smsDedupeKey(): string
    {
        return 'announcement:'.$this->announcementId;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->kind->event(),
            'announcement' => $this->announcementId,
            'locale' => $this->language->value,
            'note' => $this->subject,
        ];
    }
}
