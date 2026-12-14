<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Models\LearningVideoProgress;
use App\Domain\Learning\Models\LearningVideoView;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * What the player reports while a person watches (decided 2026-12-14).
 *
 *   - "play": playback actually started. A view is counted, at most one per
 *     person and video in half an hour, so pausing and playing again, or a
 *     refreshed page, is not another view.
 *   - "progress" / "ended": where they are, and how much they watched since
 *     the last report. The watched time only grows by real playback (at most
 *     WATCH_STEP_MAX seconds a report), so jumping to the end is never
 *     watching it. A video is completed once 90% of it was watched; that is
 *     never taken back.
 *
 * One row per person and video, so progress follows them to any device.
 */
class RecordLearningProgress
{
    public const COMPLETE_PERCENT = 90;

    /** The most a single report may add: the player reports every few seconds. */
    public const WATCH_STEP_MAX = 30;

    public const VIEW_WINDOW_MINUTES = 30;

    public function __construct(protected DatabaseManager $database) {}

    public function handle(User $user, ?BusinessAccount $account, LearningVideo $video, string $event, int $position, ?int $duration, int $watched): LearningVideoProgress
    {
        $now = CarbonImmutable::now();
        $duration = $duration !== null && $duration > 0 ? $duration : $video->duration_seconds;
        $position = max(0, $duration !== null ? min($position, $duration) : $position);
        $watched = max(0, min($watched, self::WATCH_STEP_MAX));

        return $this->database->transaction(function () use ($user, $account, $video, $event, $position, $duration, $watched, $now): LearningVideoProgress {
            /** @var LearningVideoProgress|null $progress */
            $progress = LearningVideoProgress::query()
                ->where('learning_video_id', $video->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            $progress ??= new LearningVideoProgress([
                'learning_video_id' => $video->id,
                'user_id' => $user->id,
                'started_at' => $now,
                'watched_seconds' => 0,
                'position_seconds' => 0,
                'percent' => 0,
            ]);

            if ($event === 'play') {
                $this->countView($user, $account, $video, $now);
            }

            $progress->business_account_id = $account?->id;
            $progress->position_seconds = $event === 'ended' && $duration !== null ? $duration : $position;
            $progress->watched_seconds = $progress->watched_seconds + $watched;
            $progress->duration_seconds = $duration;
            $progress->last_watched_at = $now;

            if ($duration !== null && $duration > 0) {
                $progress->percent = (int) min(100, floor(min($progress->watched_seconds, $duration) * 100 / $duration));
            }

            if ($progress->completed_at === null && $progress->percent >= self::COMPLETE_PERCENT) {
                $progress->completed_at = $now;
            }

            $progress->save();

            // The player knows the length when staff did not enter it.
            if ($video->duration_seconds === null && $duration !== null && $duration > 0) {
                LearningVideo::query()->whereKey($video->id)->whereNull('duration_seconds')->update(['duration_seconds' => $duration]);
            }

            return $progress;
        });
    }

    protected function countView(User $user, ?BusinessAccount $account, LearningVideo $video, CarbonImmutable $now): void
    {
        $recent = LearningVideoView::query()
            ->where('user_id', $user->id)
            ->where('learning_video_id', $video->id)
            ->where('viewed_at', '>=', $now->subMinutes(self::VIEW_WINDOW_MINUTES))
            ->exists();

        if ($recent) {
            return;
        }

        LearningVideoView::create([
            'learning_video_id' => $video->id,
            'user_id' => $user->id,
            'business_account_id' => $account?->id,
            'viewed_at' => $now,
        ]);

        LearningVideo::query()->whereKey($video->id)->increment('views_count');
    }
}
