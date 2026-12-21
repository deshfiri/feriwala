<?php

namespace App\Notifications\Website;

use App\Domain\Notification\Channels\SmsChannel;
use App\Domain\Notification\Enums\SmsEvent;
use App\Integrations\Sms\Data\SmsMessage;
use App\Support\Localization\Locale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A shop's word to somebody who left its checkout without ordering (D98): the
 * link that opens their basket again. By SMS only, charged to the shop's owner.
 */
class UnfinishedOrderReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $shop,
        public readonly string $url,
        public readonly int $businessAccountId,
        public readonly int $websiteId,
        public readonly string $dedupeKey,
        public readonly Locale $language,
    ) {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [SmsChannel::class];
    }

    public function toSms(object $notifiable): SmsMessage
    {
        return new SmsMessage(
            to: method_exists($notifiable, 'routeNotificationFor') ? (string) $notifiable->routeNotificationFor('sms') : '',
            body: (string) __('messaging.website.unfinished_order.sms', ['shop' => $this->shop, 'url' => $this->url], $this->language->value),
            locale: $this->language,
            event: SmsEvent::UnfinishedOrderReminder->value,
        );
    }

    public function smsDedupeKey(): string
    {
        return $this->dedupeKey;
    }

    /** @return array{business_account_id: int, website_id: int} */
    public function smsBilling(): array
    {
        return ['business_account_id' => $this->businessAccountId, 'website_id' => $this->websiteId];
    }
}
