<?php

namespace App\Notifications\Website;

use App\Domain\Notification\Channels\SmsChannel;
use App\Domain\Notification\Enums\MailServer;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\Enums\WebsiteNotificationEvent;
use App\Domain\Notification\MailSettings;
use App\Domain\Notification\Website\StorefrontMailBrand;
use App\Integrations\Sms\Data\SmsMessage;
use App\Support\Localization\Locale;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A website telling its customer where their order stands (D42): by email
 * (free) and, where the shop pays for it, by SMS charged to the shop owner's
 * wallet. Signed with the shop's name; Banij is never the sender the
 * customer sees.
 */
class WebsiteOrderUpdate extends Notification
{
    /**
     * @param  list<string>  $channels  'mail' and/or 'sms', as the shop chose
     */
    public function __construct(
        public readonly WebsiteNotificationEvent $event,
        public readonly string $shop,
        public readonly string $orderReference,
        public readonly string $orderPublicId,
        public readonly string $customerName,
        public readonly ?string $trackingUrl,
        public readonly array $channels,
        public readonly int $businessAccountId,
        public readonly int $websiteId,
        public readonly Locale $language,
        /**
         * The order as the email lists it — lines, charges, address, payment —
         * already formatted ({@see SendWebsiteOrderNotification::summary()}).
         *
         * @var array<string, mixed>|null
         */
        public readonly ?array $summary = null,
    ) {}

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
        $line = fn (string $key): string => (string) __('messaging.website.'.$this->event->value.'.'.$key, $this->replace(), $this->language->value);

        $mail = (new MailMessage)
            // In the shop's name, logo and colours only: no Banij header or
            // footer (D53), sent through the storefront mail server.
            ->mailer(MailServer::Storefront->mailer())
            ->view(['html' => 'mail.storefront', 'text' => 'mail.storefront-text'], [
                'brand' => StorefrontMailBrand::forWebsiteId($this->websiteId, $this->shop),
                'badge' => [
                    'label' => (string) __('messaging.storefront_mail.badges.'.$this->event->value, [], $this->language->value),
                    'tone' => match ($this->event) {
                        WebsiteNotificationEvent::PaymentReceived, WebsiteNotificationEvent::OrderDelivered => 'success',
                        WebsiteNotificationEvent::OrderCancelled => 'danger',
                        default => 'info',
                    },
                ],
                'summary' => $this->summary,
                'lang' => $this->language->value,
            ])
            ->from(MailSettings::storefrontFromAddress(), $this->shop)
            ->subject($line('subject'))
            ->greeting((string) __('messaging.website.greeting', ['name' => $this->customerName], $this->language->value))
            ->line($line('body'));

        if ($this->trackingUrl !== null) {
            $mail->action((string) __('messaging.website.view_order', [], $this->language->value), $this->trackingUrl);
        }

        return $mail->salutation((string) __('messaging.website.signature', ['shop' => $this->shop], $this->language->value));
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return new SmsMessage(
            to: method_exists($notifiable, 'routeNotificationFor') ? (string) $notifiable->routeNotificationFor('sms') : '',
            body: (string) __('messaging.website.'.$this->event->value.'.sms', $this->replace(), $this->language->value),
            locale: $this->language,
            event: SmsEvent::WebsiteOrderUpdate->value,
        );
    }

    /** One SMS per order and moment, however often the move is announced. */
    public function smsDedupeKey(): string
    {
        return 'website-order:'.$this->orderPublicId.':'.$this->event->value;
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
        return ['shop' => $this->shop, 'order' => $this->orderReference, 'name' => $this->customerName];
    }
}
