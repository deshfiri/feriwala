<?php

namespace App\Notifications\ContentLibrary;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * New content for a Product, in the header bell (D92): one for each release,
 * never one for each file. It holds counts and names; the sentence and the link
 * are made when the bell is read (RecentNotifications), in the reader's language.
 */
class ContentReleased extends Notification
{
    use Queueable;

    public const EVENT = 'content_library.released';

    /**
     * @param  array<string, int>  $counts  by content group
     */
    public function __construct(
        public readonly string $releaseId,
        public readonly string $productSlug,
        public readonly string $productName,
        public readonly array $counts,
        /** Products it was released for beside this one. */
        public readonly int $others = 0,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => self::EVENT,
            'release' => $this->releaseId,
            'product' => $this->productSlug,
            'product_name' => $this->productName,
            'counts' => $this->counts,
            'others' => $this->others,
        ];
    }
}
