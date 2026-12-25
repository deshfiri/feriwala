<?php

namespace App\Domain\Learning\Queries;

use App\Domain\Learning\Enums\LearningAudience;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\LearningCache;
use App\Domain\Learning\LearningViewer;
use App\Domain\Learning\LessonNotes;
use App\Domain\Learning\Models\LearningCategory;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Models\LearningVideoProgress;
use App\Domain\Learning\VideoLinks;
use App\Support\Search\Field;
use App\Support\Search\Search;
use Illuminate\Contracts\Database\Query\Builder as AnyBuilder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The Learning Center as a Partner sees it (decided 2026-12-14): every
 * published video, to every Partner alike, with that person's own progress.
 * What everyone sees the same is cached ({@see LearningCache}); a person's
 * progress never is.
 */
class LearningLibrary
{
    public const PER_PAGE = 12;

    /** The most lessons listed beside a lesson. */
    public const MAX_LESSONS = 200;

    public const SORTS = ['newest', 'oldest', 'popular'];

    public const LEARNING = ['all', 'continue', 'completed', 'not_started'];

    public function __construct(protected LearningCache $cache) {}

    /**
     * Enabled categories with how many videos this viewer's side can watch in
     * each (D112).
     *
     * @return list<array{id: string, name: string, videos: int}>
     */
    public function categories(LearningViewer $viewer): array
    {
        $locale = app()->getLocale();

        return array_values($this->cache->remember('categories:'.$viewer->side->value.':'.$locale, fn () => LearningCategory::query()
            ->where('is_enabled', true)
            ->ordered()
            ->withCount(['videos' => fn (Builder $videos) => LearningVideo::constrainVisible($videos)->whereIn('audience', LearningAudience::seenBy($viewer->side))])
            ->get()
            ->map(fn (LearningCategory $category) => [
                'id' => $category->public_id,
                'name' => $category->localName($locale),
                'videos' => (int) $category->videos_count,
            ])
            ->values()
            ->all()));
    }

    /**
     * Where a search for a video looks: its title, description and keywords.
     *
     * @return list<Field>
     */
    public static function searchFields(): array
    {
        return [
            Search::text('learning_videos.title'),
            Search::text('learning_videos.description'),
            Search::custom(word: fn (AnyBuilder $any, string $word) => $any->orWhereRaw('learning_videos.keywords::text ilike ?', [Search::contains($word)])),
        ];
    }

    /**
     * @param  array{search?: string|null, category?: string|null, sort?: string|null, learning?: string|null}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function page(LearningViewer $viewer, array $filters, int $page = 1): LengthAwarePaginator
    {
        $query = LearningVideo::query()->visible()->for($viewer->side)->with(['category', 'thumbnailFile']);

        Search::in($query, $filters['search'] ?? null, self::searchFields());

        if (is_string($filters['category'] ?? null) && $filters['category'] !== '') {
            $query->whereHas('category', fn (Builder $category) => $category->where('public_id', $filters['category']));
        }

        $mine = $viewer->own(LearningVideoProgress::query());

        match ($filters['learning'] ?? 'all') {
            'continue' => $query->whereIn('id', (clone $mine)->whereNull('completed_at')->select('learning_video_id')),
            'completed' => $query->whereIn('id', (clone $mine)->whereNotNull('completed_at')->select('learning_video_id')),
            'not_started' => $query->whereNotIn('id', (clone $mine)->select('learning_video_id')),
            default => null,
        };

        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('published_at')->orderBy('id'),
            'popular' => $query->orderByDesc('views_count')->orderByDesc('published_at'),
            // Newest, with what staff gave priority first.
            default => $query->orderByDesc('priority')->orderByDesc('published_at')->orderByDesc('id'),
        };

        $videos = $query->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));
        $progress = $this->progressFor($viewer, $videos->getCollection());

        return $videos->through(fn (LearningVideo $video) => $this->card($video, $progress->get($video->id), $viewer->routes()));
    }

    /**
     * The newest videos staff chose for the dashboard, with this person's progress.
     *
     * @return list<array<string, mixed>>
     */
    public function dashboard(LearningViewer $viewer, int $count = 4): array
    {
        $ids = $this->cache->remember('dashboard:'.$viewer->side->value.':'.$count, fn () => LearningVideo::query()
            ->visible()
            ->for($viewer->side)
            ->where('show_on_dashboard', true)
            ->orderByDesc('priority')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit($count)
            ->pluck('id')
            ->all());

        return $this->cards($viewer, array_values(array_map('intval', (array) $ids)));
    }

    /**
     * The video staff featured, for the top of the Learning Center.
     *
     * @return array<string, mixed>|null
     */
    public function featured(LearningViewer $viewer): ?array
    {
        $id = $this->cache->remember('featured:'.$viewer->side->value, fn () => LearningVideo::query()
            ->visible()
            ->for($viewer->side)
            ->where('is_featured', true)
            ->orderByDesc('priority')
            ->orderByDesc('published_at')
            ->value('id'));

        return $id === null ? null : ($this->cards($viewer, [(int) $id])[0] ?? null);
    }

    /**
     * One video as its page shows it: the player, the person's progress and the
     * lesson's notes. The other lessons beside it come from {@see lessons()}.
     *
     * @return array<string, mixed>
     */
    public function detail(LearningViewer $viewer, LearningVideo $video): array
    {
        $video->loadMissing(['category', 'thumbnailFile']);
        $progress = $viewer->own(LearningVideoProgress::query())->where('learning_video_id', $video->id)->first();

        return [
            ...$this->card($video, $progress, $viewer->routes()),
            'notes' => LessonNotes::html($video->description),
            'posters' => $this->posters($video),
            'player' => $this->player($video, $viewer->routes()),
        ];
    }

    /**
     * Every lesson this viewer's side can watch, for the list beside a lesson:
     * category by category in the order staff set, and within one as the
     * Learning Center lists them. The same for everyone on a side, so cached;
     * nobody's progress is in it ({@see watched()}).
     *
     * @return list<array{id: string, title: string, category: array{id: string, name: string}, thumbnail: string|null, duration_seconds: int|null, url: string}>
     */
    public function lessons(LearningViewer $viewer): array
    {
        $locale = app()->getLocale();

        return array_values($this->cache->remember('lessons:'.$viewer->side->value.':'.$locale, fn () => LearningVideo::query()
            ->visible()
            ->for($viewer->side)
            ->with(['category', 'thumbnailFile'])
            ->join('learning_categories', 'learning_categories.id', '=', 'learning_videos.learning_category_id')
            ->select('learning_videos.*')
            ->orderBy('learning_categories.sort_order')
            ->orderBy('learning_categories.id')
            ->orderByDesc('learning_videos.priority')
            ->orderByDesc('learning_videos.published_at')
            ->orderByDesc('learning_videos.id')
            ->limit(self::MAX_LESSONS)
            ->get()
            ->map(fn (LearningVideo $video) => [
                'id' => $video->public_id,
                'title' => $video->title,
                'category' => ['id' => $video->category->public_id, 'name' => $video->category->localName($locale)],
                'thumbnail' => $video->thumbnail(),
                'duration_seconds' => $video->duration_seconds,
                'url' => route($viewer->routes().'show', $video->public_id),
            ])
            ->values()
            ->all()));
    }

    /**
     * How far this viewer is with each lesson they have started, by the
     * lesson's public id.
     *
     * @return array<string, array{percent: int, completed: bool}>
     */
    public function watched(LearningViewer $viewer): array
    {
        return $viewer->own(LearningVideoProgress::query())
            ->join('learning_videos', 'learning_videos.id', '=', 'learning_video_progress.learning_video_id')
            ->get(['learning_videos.public_id', 'learning_video_progress.percent', 'learning_video_progress.completed_at'])
            ->mapWithKeys(fn (LearningVideoProgress $progress) => [(string) $progress->getAttribute('public_id') => [
                'percent' => (int) $progress->percent,
                'completed' => $progress->completed_at !== null,
            ]])
            ->all();
    }

    /** A name for the lesson list that changes whenever any lesson or category does. */
    public function lessonsKey(LearningViewer $viewer): string
    {
        return 'learning-lessons-'.$viewer->side->value.'-'.app()->getLocale().'-'.$this->cache->version();
    }

    /**
     * The large picture shown before play, best first: an uploaded thumbnail
     * as it is, else the provider's at the largest size it may have (a card's
     * is small and blurs when stretched). YouTube has full size only for some
     * videos, so the page tries each in turn, then the card's thumbnail.
     *
     * @return list<string>
     */
    public function posters(LearningVideo $video): array
    {
        if ($video->thumbnail_file_id !== null) {
            return array_filter([$video->thumbnail()]);
        }

        $stream = $video->source === LearningVideoSource::CloudflareStream ? VideoLinks::cloudflareStream($video->url) : null;

        return match ($video->source) {
            LearningVideoSource::Youtube => array_map(
                fn (string $size) => 'https://i.ytimg.com/vi/'.$video->provider_id.'/'.$size.'.jpg',
                ['maxresdefault', 'sddefault', 'hqdefault'],
            ),
            LearningVideoSource::Vimeo => $video->thumbnail_url === null
                ? []
                : [(string) preg_replace('/-d_\d+(x\d+)?(?=\?|$)/', '-d_1280x720', $video->thumbnail_url)],
            LearningVideoSource::CloudflareStream => $stream === null ? [] : [VideoLinks::cloudflareThumbnail($stream['id'], $stream['customer'], 720)],
            // Bunny Stream and file links have no picture to find; staff upload one.
            LearningVideoSource::Bunny, LearningVideoSource::R2, LearningVideoSource::Url => [],
        };
    }

    /**
     * How the page plays it (decided 2026-12-15): in the provider's own player
     * by its id (and, for Bunny and Cloudflare Stream, its embed link), or in
     * the browser's from a file link. A private R2 file plays through Banij's
     * own address, which never says where the file is.
     *
     * @return array{source: string, provider_id: string|null, embed_url: string|null, src: string|null, hls: bool, private: bool}
     */
    public function player(LearningVideo $video, string $routes = 'learning.'): array
    {
        $embed = $video->source->isEmbed();
        $private = $video->source === LearningVideoSource::R2 && $video->storage_key !== null;

        return [
            'source' => $video->source->value,
            'provider_id' => $video->provider_id,
            'embed_url' => in_array($video->source, [LearningVideoSource::Bunny, LearningVideoSource::CloudflareStream], true) ? $video->url : null,
            'src' => $embed ? null : ($private ? route($routes.'stream', $video->public_id) : $video->url),
            'hls' => ! $embed && VideoLinks::isHls($video->url),
            'private' => $private,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    protected function cards(LearningViewer $viewer, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $videos = LearningVideo::query()->visible()->for($viewer->side)->with(['category', 'thumbnailFile'])->whereIn('id', $ids)->get()->keyBy('id');
        $progress = $this->progressFor($viewer, $videos->values());

        return array_values(collect($ids)
            ->map(fn (int $id) => $videos->get($id))
            ->filter()
            ->map(fn (LearningVideo $video) => $this->card($video, $progress->get($video->id), $viewer->routes()))
            ->all());
    }

    /**
     * @param  Collection<int, LearningVideo>  $videos
     * @return Collection<int, LearningVideoProgress>
     */
    protected function progressFor(LearningViewer $viewer, Collection $videos): Collection
    {
        return $viewer->own(LearningVideoProgress::query())
            ->whereIn('learning_video_id', $videos->pluck('id'))
            ->get()
            ->keyBy('learning_video_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function card(LearningVideo $video, ?LearningVideoProgress $progress, string $routes = 'learning.'): array
    {
        return [
            'id' => $video->public_id,
            'title' => $video->title,
            'category' => ['id' => $video->category->public_id, 'name' => $video->category->localName()],
            'thumbnail' => $video->thumbnail(),
            'duration_seconds' => $video->duration_seconds,
            'published_at' => $video->published_at?->toIso8601String(),
            'views' => $video->views_count,
            'featured' => $video->is_featured,
            'progress' => $progress === null ? null : [
                'percent' => $progress->percent,
                'position_seconds' => $progress->position_seconds,
                'completed' => $progress->completed_at !== null,
            ],
            'url' => route($routes.'show', $video->public_id),
        ];
    }
}
