<?php

namespace App\Domain\Learning\Queries;

use App\Domain\Learning\Models\LearningCategory;
use App\Domain\Learning\Models\LearningVideo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Learning Center's analytics (decided 2026-12-14), from playback the
 * player actually reported — never page loads. Percentages are worked out
 * here, so the screen shows figures the server stands behind.
 */
class LearningAnalytics
{
    /**
     * One person, partner or vendor (D112): a row holds a user or a vendor,
     * never both, and a vendor's id is told apart by its sign.
     */
    protected const VIEWER = 'coalesce(user_id, -supplier_id)';

    public const PERIODS = ['7', '30', '90', 'all'];

    /**
     * @return array<string, mixed>
     */
    public function report(string $period = '30'): array
    {
        $since = $period === 'all' ? null : CarbonImmutable::now()->subDays((int) $period);

        $views = DB::table('learning_video_views')->when($since !== null, fn (Builder $q) => $q->where('viewed_at', '>=', $since));
        $progress = DB::table('learning_video_progress')->when($since !== null, fn (Builder $q) => $q->where('last_watched_at', '>=', $since));

        $started = (int) (clone $progress)->count();
        $completed = (int) (clone $progress)->whereNotNull('completed_at')->count();
        $averageWatch = (int) round((float) ((clone $progress)->avg('watched_seconds') ?? 0));

        return [
            'period' => $period,
            'totals' => [
                'published' => LearningVideo::query()->visible()->count(),
                'views' => (int) (clone $views)->count(),
                'viewers' => (int) (clone $views)->count(DB::raw('distinct '.self::VIEWER)),
                'average_watch_seconds' => $averageWatch,
                'completion_rate' => $this->percent($completed, $started),
                'learners' => (int) (clone $progress)->count(DB::raw('distinct '.self::VIEWER)),
            ],
            'top_videos' => $this->topVideos($since),
            'partners' => $this->partners($since),
            'categories' => $this->categories($since),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function topVideos(?CarbonImmutable $since): array
    {
        $views = DB::table('learning_video_views')
            ->select('learning_video_id', DB::raw('count(*) as views'), DB::raw('count(distinct '.self::VIEWER.') as viewers'))
            ->when($since !== null, fn (Builder $q) => $q->where('viewed_at', '>=', $since))
            ->groupBy('learning_video_id');

        $progress = DB::table('learning_video_progress')
            ->select('learning_video_id', DB::raw('count(*) as started'), DB::raw('count(completed_at) as completed'), DB::raw('avg(watched_seconds) as average_watch'))
            ->when($since !== null, fn (Builder $q) => $q->where('last_watched_at', '>=', $since))
            ->groupBy('learning_video_id');

        return array_values(DB::table('learning_videos')
            ->joinSub($views, 'v', 'v.learning_video_id', '=', 'learning_videos.id')
            ->leftJoinSub($progress, 'p', 'p.learning_video_id', '=', 'learning_videos.id')
            ->whereNull('learning_videos.deleted_at')
            ->orderByDesc('v.views')
            ->limit(10)
            ->get(['learning_videos.public_id', 'learning_videos.title', 'v.views', 'v.viewers', 'p.started', 'p.completed', 'p.average_watch'])
            ->map(fn (object $row) => [
                'id' => $row->public_id,
                'title' => $row->title,
                'views' => (int) $row->views,
                'viewers' => (int) $row->viewers,
                'average_watch_seconds' => (int) round((float) ($row->average_watch ?? 0)),
                'completion_rate' => $this->percent((int) ($row->completed ?? 0), (int) ($row->started ?? 0)),
            ])
            ->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function partners(?CarbonImmutable $since): array
    {
        return array_values(DB::table('learning_video_progress')
            ->join('business_accounts', 'business_accounts.id', '=', 'learning_video_progress.business_account_id')
            ->when($since !== null, fn (Builder $q) => $q->where('learning_video_progress.last_watched_at', '>=', $since))
            ->groupBy('business_accounts.id', 'business_accounts.name', 'business_accounts.partner_number')
            ->orderByDesc(DB::raw('sum(learning_video_progress.watched_seconds)'))
            ->limit(50)
            ->get([
                'business_accounts.name',
                'business_accounts.partner_number',
                DB::raw('count(*) as started'),
                DB::raw('count(learning_video_progress.completed_at) as completed'),
                DB::raw('sum(learning_video_progress.watched_seconds) as watched'),
                DB::raw('count(distinct learning_video_progress.user_id) as people'),
                DB::raw('max(learning_video_progress.last_watched_at) as last_active'),
            ])
            ->map(fn (object $row) => [
                'name' => $row->name,
                'number' => $row->partner_number,
                'started' => (int) $row->started,
                'completed' => (int) $row->completed,
                'people' => (int) $row->people,
                'watched_seconds' => (int) $row->watched,
                'last_active' => CarbonImmutable::parse($row->last_active)->toIso8601String(),
            ])
            ->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function categories(?CarbonImmutable $since): array
    {
        $views = DB::table('learning_video_views')
            ->join('learning_videos', 'learning_videos.id', '=', 'learning_video_views.learning_video_id')
            ->when($since !== null, fn (Builder $q) => $q->where('learning_video_views.viewed_at', '>=', $since))
            ->groupBy('learning_videos.learning_category_id')
            ->get(['learning_videos.learning_category_id', DB::raw('count(*) as views')])
            ->mapWithKeys(fn (object $row) => [(int) $row->learning_category_id => (int) $row->views]);

        $progress = DB::table('learning_video_progress')
            ->join('learning_videos', 'learning_videos.id', '=', 'learning_video_progress.learning_video_id')
            ->when($since !== null, fn (Builder $q) => $q->where('learning_video_progress.last_watched_at', '>=', $since))
            ->groupBy('learning_videos.learning_category_id')
            ->get(['learning_videos.learning_category_id', DB::raw('count(*) as started'), DB::raw('count(learning_video_progress.completed_at) as completed')])
            ->keyBy('learning_category_id');

        return array_values(LearningCategory::query()
            ->ordered()
            ->withCount(['videos' => fn (EloquentBuilder $videos) => LearningVideo::constrainVisible($videos)])
            ->get()
            ->map(function (LearningCategory $category) use ($views, $progress): array {
                $row = $progress->get($category->id);

                return [
                    'id' => $category->public_id,
                    'name' => $category->localName(),
                    'videos' => (int) $category->videos_count,
                    'views' => (int) ($views[$category->id] ?? 0),
                    'started' => (int) ($row->started ?? 0),
                    'completion_rate' => $this->percent((int) ($row->completed ?? 0), (int) ($row->started ?? 0)),
                ];
            })
            ->all());
    }

    /** "45.5%", worked out exactly; "—" when nothing was started. */
    protected function percent(int $part, int $whole): string
    {
        return $whole === 0 ? '—' : bcdiv(bcmul((string) $part, '100', 4), (string) $whole, 1).'%';
    }
}
