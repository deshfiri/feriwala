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
 * The code a partner website's customer types to prove they own their number or
 * email (D53), sent in the shop's name. The SMS is charged to the shop's owner
 * like the website's other SMS (D42).
 */
class StorefrontVerificationCode extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $channel,
        public readonly string $shop,
        public readonly string $code,
        public readonly int $minutes,
        public readonly int $businessAccountId,
        public readonly int $websiteId,
        public readonly Locale $language,
        /** Unique per code, so a resent code is a new SMS. */
        public readonly string $requestId,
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
        $line = fn (string $key): string => (string) __('website.storefront_messages.verify.'.$key, ['shop' => $this->shop, 'code' => $this->code, 'minutes' => $this->minutes], $this->language->value);

        return (new MailMessage)
            // In the shop's name, logo and colours only (D53), through the storefront server.
            ->mailer(MailServer::Storefront->mailer())
            ->view(['html' => 'mail.storefront', 'text' => 'mail.storefront-text'], [
                'brand' => StorefrontMailBrand::forWebsiteId($this->websiteId, $this->shop),
                'badge' => null,
                'code' => $this->code,
                'summary' => null,
                'lang' => $this->language->value,
            ])
            ->from(MailSettings::storefrontFromAddress(), $this->shop)
            ->subject($line('subject'))
            ->line($line('intro'))
            ->line($line('expires'))
            ->line($line('ignore'))
            ->salutation($this->shop);
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return new SmsMessage(
            to: '',
            body: (string) __('sms.templates.storefront_customer_verification', [
                'shop' => $this->shop,
                'code' => $this->code,
                'minutes' => $this->minutes,
            ], $this->language->value),
            locale: $this->language,
            event: SmsEvent::StorefrontCustomerVerification->value,
        );
    }

    public function smsDedupeKey(): string
    {
        return SmsEvent::StorefrontCustomerVerification->value.'|'.$this->requestId;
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
}
