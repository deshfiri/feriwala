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
 * What the player reports while a person watches (decided 2026-12-14; made
 * strict the same day: "make the video watching tracking strong").
 *
 *   - "play": playback actually started. A view is counted, at most one per
 *     person and video in half an hour, so pausing and playing again, or a
 *     refreshed page, is not another view.
 *   - "progress" / "ended": where they are, how long they watched since the
 *     last report, and which stretches of the video that was.
 *
 * What makes it hard to fake or to inflate:
 *
 *   - Completion counts each second of the video once. The stretches
 *     watched are kept and joined, and "90% watched" means 90% of the video
 *     was played — watching the first minute ten times is still one minute,
 *     and jumping to the end is nothing.
 *   - A report can only add what the clock allows: the time since this
 *     person's last report for the video, at the fastest speed a provider's
 *     player plays (2×), and never more than a minute. So reports sent
 *     faster than real time, or from two tabs at once, add no more than one
 *     person watching could.
 *   - The video's length is the one Banij has (staff's, or the provider's);
 *     a player's report is used only when there is none, so a report cannot
 *     make the video shorter to finish it sooner.
 *   - Completion is never taken back, and the percentage never goes down.
 *
 * One row per person and video, so progress follows them to any device.
 */
class RecordLearningProgress
{
    public const COMPLETE_PERCENT = 90;

    /** The fastest a provider's own player plays. */
    public const MAX_RATE = 2;

    /** The most one report may add, however long since the last one. */
    public const STEP_MAX = 60;

    public const VIEW_WINDOW_MINUTES = 30;

    /** Watched stretches this close together are one: players report whole seconds. */
    protected const JOIN_GAP = 1;

    public function __construct(protected DatabaseManager $database) {}

    /**
     * @param  list<array{0: float|int, 1: float|int}>  $segments  stretches of the video played since the last report, in seconds
     */
    public function handle(User $user, ?BusinessAccount $account, LearningVideo $video, string $event, int $position, ?int $duration, int $watched, array $segments = []): LearningVideoProgress
    {
        // Whole seconds, as the database keeps them, so the clock check compares like with like.
        $now = CarbonImmutable::now()->startOfSecond();
        $duration = $video->duration_seconds ?? ($duration !== null && $duration > 0 ? $duration : null);
        $position = max(0, $duration !== null ? min($position, $duration) : $position);

        // The first report makes the row; two tabs reporting at once meet on its unique key.
        LearningVideoProgress::query()->insertOrIgnore([
            'learning_video_id' => $video->id,
            'user_id' => $user->id,
            'business_account_id' => $account?->id,
            'watched_ranges' => '[]',
            'started_at' => $now,
            'last_watched_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->database->transaction(function () use ($user, $account, $video, $event, $position, $duration, $watched, $segments, $now): LearningVideoProgress {
            /** @var LearningVideoProgress $progress */
            $progress = LearningVideoProgress::query()
                ->where('learning_video_id', $video->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $allowance = $this->allowance($progress->last_watched_at, $now);

            if ($event === 'play') {
                $this->countView($user, $account, $video, $now);
            }

            $ranges = self::join([...$progress->watched_ranges, ...self::clip($segments, $duration, $allowance)]);

            $progress->business_account_id = $account?->id;
            $progress->position_seconds = $event === 'ended' && $duration !== null ? $duration : $position;
            $progress->watched_seconds = $progress->watched_seconds + min(max(0, $watched), $allowance);
            $progress->watched_ranges = $ranges;
            $progress->duration_seconds = $duration;
            $progress->last_watched_at = $now;

            if ($duration !== null && $duration > 0) {
                $covered = array_sum(array_map(fn (array $range) => $range[1] - $range[0], $ranges));
                $progress->percent = max($progress->percent, (int) min(100, floor($covered * 100 / $duration)));
            }

            if ($progress->completed_at === null && $progress->percent >= self::COMPLETE_PERCENT) {
                $progress->completed_at = $now;
            }

            $progress->save();

            // The player knows the length when Banij does not.
            if ($video->duration_seconds === null && $duration !== null && $duration > 0) {
                LearningVideo::query()->whereKey($video->id)->whereNull('duration_seconds')->update(['duration_seconds' => $duration]);
            }

            return $progress;
        });
    }

    /** How many seconds of watching the clock allows since the last report. */
    protected function allowance(CarbonImmutable $last, CarbonImmutable $now): int
    {
        $elapsed = max(0, $now->getTimestamp() - $last->getTimestamp());

        return (int) min(self::STEP_MAX, $elapsed * self::MAX_RATE);
    }

    /**
     * Reported stretches as whole seconds inside the video, no more of them
     * in all than the clock allows.
     *
     * @param  list<array{0: float|int, 1: float|int}>  $segments
     * @return list<array{0: int, 1: int}>
     */
    public static function clip(array $segments, ?int $duration, int $allowance): array
    {
        $clipped = [];
        $left = $allowance;

        foreach ($segments as [$from, $to]) {
            $from = max(0, (int) floor((float) $from));
            $to = (int) floor((float) $to);
            $to = $duration !== null ? min($to, $duration) : $to;
            $length = min($to - $from, $left);

            if ($length <= 0) {
                continue;
            }

            $clipped[] = [$from, $from + $length];
            $left -= $length;
        }

        return $clipped;
    }

    /**
     * Stretches in order, overlapping or touching ones made one.
     *
     * @param  array<int, array{0: int, 1: int}>  $ranges
     * @return list<array{0: int, 1: int}>
     */
    public static function join(array $ranges): array
    {
        usort($ranges, fn (array $a, array $b) => $a[0] <=> $b[0]);
        $joined = [];

        foreach ($ranges as [$from, $to]) {
            $last = count($joined) - 1;

            if ($last >= 0 && $from <= $joined[$last][1] + self::JOIN_GAP) {
                $joined[$last] = [$joined[$last][0], max($joined[$last][1], (int) $to)];

                continue;
            }

            $joined[] = [(int) $from, (int) $to];
        }

        return $joined;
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
