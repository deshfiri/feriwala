<?php

namespace App\Notifications\Website;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A partner's website needs a person (2026-12-18): its store has not been heard
 * from while deliveries fail, or a domain or hosting term falls due or has ended.
 * For staff who look after websites, never the partner.
 */
class WebsiteNeedsAttention extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, scalar|null>  $details
     */
    public function __construct(
        public readonly string $website,
        public readonly string $websiteId,
        public readonly string $reason,
        public readonly array $details = [],
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $words = ['website' => $this->website] + array_map(fn ($value) => (string) $value, $this->details);

        if (isset($words['service'])) {
            $words['service'] = (string) __('website.attention.service.'.$words['service']);
        }

        return (new MailMessage)
            ->subject(__('website.attention.subject.'.$this->reason, $words))
            ->line(__('website.attention.body.'.$this->reason, $words))
            ->action(__('website.attention.action'), route('admin.websites.show', $this->websiteId));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'website.needs_attention',
            'website' => $this->website,
            'website_id' => $this->websiteId,
            'reason' => $this->reason,
            ...$this->details,
        ];
    }
}
