<?php

namespace App\Notifications\Learning;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * A new learning video, in the header bell (decided 2026-12-14). The link to
 * the video is worked out when the bell is read (RecentNotifications), never
 * stored, so a video taken down later simply opens the Learning Center.
 */
class LearningVideoPublished extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $videoId,
        public readonly string $title,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, string>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'learning.video_published',
            'video' => $this->videoId,
            'note' => $this->title,
        ];
    }
}
