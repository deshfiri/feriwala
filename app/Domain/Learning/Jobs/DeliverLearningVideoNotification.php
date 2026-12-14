<?php

namespace App\Domain\Learning\Jobs;

use App\Domain\Learning\Models\LearningVideo;
use App\Models\User;
use App\Notifications\Learning\LearningVideoPublished;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tell one batch of Partners of a new learning video (decided 2026-12-14).
 * Each person is claimed in learning_video_notifications before being told, so
 * a retried batch tells nobody twice, and one person's failure is let go —
 * logged — rather than holding the rest back.
 */
class DeliverLearningVideoNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /**
     * @param  list<int>  $userIds
     */
    public function __construct(
        public readonly int $videoId,
        public readonly array $userIds,
    ) {}

    public function handle(): void
    {
        $video = LearningVideo::query()->find($this->videoId);

        if ($video === null || ! $video->isVisible()) {
            return;
        }

        foreach (User::query()->whereIn('id', $this->userIds)->get() as $user) {
            $claimed = DB::table('learning_video_notifications')->insertOrIgnore([
                'learning_video_id' => $video->id,
                'user_id' => $user->id,
                'created_at' => now(),
            ]);

            if ($claimed === 0) {
                continue;
            }

            try {
                $user->notifyNow(new LearningVideoPublished($video->public_id, $video->title));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
