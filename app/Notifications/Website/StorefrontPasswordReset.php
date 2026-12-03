<?php

namespace App\Notifications\Website;

use App\Domain\Notification\Enums\SmsEvent;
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
            ->from((string) config('mail.from.address'), $this->shop)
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
}
