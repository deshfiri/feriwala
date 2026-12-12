<?php

namespace App\Notifications\Website;

use App\Domain\Notification\Channels\SmsChannel;
use App\Domain\Notification\Enums\MailServer;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\MailSettings;
use App\Domain\Notification\Website\StorefrontMailBrand;
use App\Integrations\Sms\Data\SmsMessage;
use App\Support\Localization\Locale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A website asking its customer to pay an order the Partner took for them
 * (D68): the link, the amount and the time it stays open. By email in the
 * shop's name (free) and by SMS charged to the shop owner's wallet, as every
 * other message a website sends its customer (D42).
 *
 * Queued, and only once the order is committed: placing an order or pressing
 * "Send link again" never waits on the mail server or the SMS provider, and a
 * slow or failing one cannot turn a placed order into an error on screen.
 */
class OrderPaymentRequest extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $channels  'mail' and/or 'sms', as the Partner chose
     * @param  array<string, mixed>|null  $summary  the order as the email lists it, already formatted
     */
    public function __construct(
        public readonly string $shop,
        public readonly string $orderReference,
        public readonly string $customerName,
        public readonly string $amount,
        public readonly string $deadline,
        public readonly string $url,
        public readonly array $channels,
        public readonly int $businessAccountId,
        public readonly int $websiteId,
        /** Unique per link sent, so sending the link again is a new message. */
        public readonly string $dedupeKey,
        public readonly Locale $language,
        public readonly ?array $summary = null,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return array_values(array_filter([
            in_array('mail', $this->channels, true) ? 'mail' : null,
            in_array('sms', $this->channels, true) ? SmsChannel::class : null,
        ]));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $line = fn (string $key): string => (string) __('messaging.website.payment_link.'.$key, $this->replace(), $this->language->value);

        return (new MailMessage)
            ->mailer(MailServer::Storefront->mailer())
            ->view(['html' => 'mail.storefront', 'text' => 'mail.storefront-text'], [
                'brand' => StorefrontMailBrand::forWebsiteId($this->websiteId, $this->shop),
                'badge' => [
                    'label' => (string) __('messaging.storefront_mail.badges.payment_link', [], $this->language->value),
                    'tone' => 'info',
                ],
                'summary' => $this->summary,
                'lang' => $this->language->value,
            ])
            ->from(MailSettings::storefrontFromAddress(), $this->shop)
            ->subject($line('subject'))
            ->greeting((string) __('messaging.website.greeting', ['name' => $this->customerName], $this->language->value))
            ->line($line('body'))
            ->action($line('button'), $this->url)
            ->line($line('deadline'))
            ->salutation((string) __('messaging.website.signature', ['shop' => $this->shop], $this->language->value));
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return new SmsMessage(
            to: method_exists($notifiable, 'routeNotificationFor') ? (string) $notifiable->routeNotificationFor('sms') : '',
            body: (string) __('messaging.website.payment_link.sms', $this->replace(), $this->language->value),
            locale: $this->language,
            event: SmsEvent::WebsitePaymentLink->value,
        );
    }

    public function smsDedupeKey(): string
    {
        return $this->dedupeKey;
    }

    /**
     * Who pays for the SMS: the website's owner (read by SmsChannel).
     *
     * @return array{business_account_id: int, website_id: int}
     */
    public function smsBilling(): array
    {
        return ['business_account_id' => $this->businessAccountId, 'website_id' => $this->websiteId];
    }

    /**
     * @return array<string, string>
     */
    protected function replace(): array
    {
        return [
            'shop' => $this->shop,
            'order' => $this->orderReference,
            'name' => $this->customerName,
            'amount' => $this->amount,
            'deadline' => $this->deadline,
            'url' => $this->url,
        ];
    }
}
