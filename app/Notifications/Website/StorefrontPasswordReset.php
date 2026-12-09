<?php

namespace App\Notifications\Website;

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
 * A partner website's customer asked to reset their password; the ERP sends
 * the link for the shop, by email or by SMS (storefront API `POST messages`).
 *
 * The link was made by the storefront and checked to point at the website's
 * own address before this was built. Written in the shop's name: the customer
 * knows the shop, not the platform behind it.
 */
class StorefrontPasswordReset extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $channel,
        public readonly string $shop,
        public readonly string $url,
        public readonly int $minutes,
        public readonly ?string $name,
        public readonly Locale $language,
        /** Unique per request, so a second reset link is a second SMS. */
        public readonly string $requestId,
        /** The shop's owner, who pays for the SMS like the shop's other SMS (D53). */
        public readonly ?int $businessAccountId = null,
        public readonly ?int $websiteId = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $lang = $this->language->value;
        $line = fn (string $key, array $replace = []): string => (string) __('website.storefront_messages.reset.'.$key, ['shop' => $this->shop, ...$replace], $lang);

        return (new MailMessage)
            // In the shop's name, logo and colours only (D53), through the storefront server.
            ->mailer(MailServer::Storefront->mailer())
            ->view(['html' => 'mail.storefront', 'text' => 'mail.storefront-text'], [
                'brand' => StorefrontMailBrand::forWebsiteId($this->websiteId, $this->shop),
                'badge' => null,
                'summary' => null,
                'lang' => $lang,
            ])
            ->from(MailSettings::storefrontFromAddress(), $this->shop)
            ->subject($line('subject'))
            ->greeting($this->name !== null && $this->name !== '' ? $line('greeting', ['name' => $this->name]) : $line('greeting_plain'))
            ->line($line('intro'))
            ->action($line('action'), $this->url)
            ->line($line('expires', ['minutes' => $this->minutes]))
            ->line($line('ignore'))
            ->salutation($this->shop);
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return new SmsMessage(
            to: '',
            body: (string) __('sms.templates.storefront_password_reset', [
                'shop' => $this->shop,
                'url' => $this->url,
                'minutes' => $this->minutes,
            ], $this->language->value),
            locale: $this->language,
            event: SmsEvent::StorefrontPasswordReset->value,
        );
    }

    public function smsDedupeKey(): string
    {
        return SmsEvent::StorefrontPasswordReset->value.'|'.$this->requestId;
    }

    /**
     * Who pays for the SMS: the website's owner (read by SmsChannel). A
     * message queued before this existed has nobody to charge.
     *
     * @return array{business_account_id: int, website_id: int}|null
     */
    public function smsBilling(): ?array
    {
        if (! isset($this->businessAccountId, $this->websiteId)) {
            return null;
        }

        return ['business_account_id' => $this->businessAccountId, 'website_id' => $this->websiteId];
    }
}
