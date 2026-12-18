<?php

namespace App\Notifications\Website;

use App\Domain\Website\Actions\NotifyStaffAboutWebsite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\DatabaseNotification;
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

    /**
     * Its id is made from the website, reason, day and recipient, so a second
     * send keeps the one bell row instead of failing on the duplicate id. Only
     * the bell is checked: the email goes in a job of its own and would find
     * the row its own bell job had just written. {@see NotifyStaffAboutWebsite}
     * keeps the email to once a day.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $channel !== 'database' || $this->id === null || ! DatabaseNotification::query()->whereKey($this->id)->exists();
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
            ->action(__('website.attention.action'), self::whereToGo($this->websiteId, $this->reason));
    }

    /**
     * The part of the website's admin page where this is put right: its terms,
     * or its connection; the connection page only for those who may open it.
     */
    public static function whereToGo(string $websiteId, string $reason, bool $mayEdit = true): string
    {
        return match (true) {
            in_array($reason, [NotifyStaffAboutWebsite::TERM_DUE, NotifyStaffAboutWebsite::TERM_ENDED], true) => route('admin.websites.section', ['website' => $websiteId, 'section' => 'domain-and-hosting']),
            $mayEdit => route('admin.websites.integration.show', $websiteId),
            default => route('admin.websites.show', $websiteId),
        };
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
