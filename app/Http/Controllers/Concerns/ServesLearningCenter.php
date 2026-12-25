<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Learning\Actions\RecordLearningProgress;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\LearningViewer;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\PrivateR2Videos;
use App\Domain\Learning\Queries\LearningLibrary;
use App\Http\Responses\PrivateVideo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as StreamResponse;
use Throwable;

/**
 * A Learning Center: the list, "Load more", a video's page, its private stream
 * and the player's progress reports. The partner panel and the vendor panel
 * each have one (D112); each sees only the videos meant for them, and each
 * person's or vendor's progress is their own.
 */
trait ServesLearningCenter
{
    /** Who is watching, after checking they may. */
    abstract protected function viewer(Request $request): LearningViewer;

    /** The folder of this panel's pages: `learning` or `supplier/learning`. */
    abstract protected function pages(): string;

    protected function library(): LearningLibrary
    {
        return app(LearningLibrary::class);
    }

    public function index(Request $request): Response
    {
        $viewer = $this->viewer($request);
        $filters = $this->filters($request);

        try {
            $videos = $this->library()->page($viewer, $filters);
            $payload = [
                'videos' => $videos->items(),
                'pagination' => ['page' => $videos->currentPage(), 'last_page' => $videos->lastPage(), 'total' => $videos->total()],
                'error' => false,
            ];
        } catch (Throwable $exception) {
            report($exception);
            $payload = ['videos' => [], 'pagination' => ['page' => 1, 'last_page' => 1, 'total' => 0], 'error' => true];
        }

        $unfiltered = $filters['search'] === null && $filters['category'] === null && $filters['learning'] === 'all';

        return Inertia::render($this->pages().'/index', [
            ...$payload,
            'categories' => $this->library()->categories($viewer),
            'featured' => $unfiltered ? $this->library()->featured($viewer) : null,
            'filters' => $filters,
            'more_url' => route($viewer->routes().'more'),
            'index_url' => route($viewer->routes().'index'),
        ]);
    }

    /** The next page of the same list, for "Load more". */
    public function more(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->integer('page', 2));
        $videos = $this->library()->page($this->viewer($request), $this->filters($request), $page);

        return new JsonResponse([
            'data' => $videos->items(),
            'page' => $videos->currentPage(),
            'last_page' => $videos->lastPage(),
        ]);
    }

    public function show(Request $request, string $video): Response
    {
        $viewer = $this->viewer($request);

        return Inertia::render($this->pages().'/show', [
            'video' => $this->library()->detail($viewer, $this->visible($viewer, $video)),
            // The list beside the lesson is the same on every lesson: sent once,
            // and again only after a lesson or category changes.
            'lessons' => Inertia::once(fn () => $this->library()->lessons($viewer))->as($this->library()->lessonsKey($viewer)),
            'watched' => $this->library()->watched($viewer),
            'progress_url' => route($viewer->routes().'progress', $video),
            'index_url' => route($viewer->routes().'index'),
        ]);
    }

    /** What the player reports: playback started, where they are, and what they watched. */
    public function progress(Request $request, string $video, RecordLearningProgress $record): JsonResponse
    {
        $viewer = $this->viewer($request);
        $validated = $request->validate([
            'event' => ['required', Rule::in(['play', 'progress', 'ended'])],
            'position' => ['required', 'integer', 'min:0', 'max:86400'],
            'duration' => ['nullable', 'integer', 'min:1', 'max:86400'],
            'watched' => ['required', 'integer', 'min:0', 'max:600'],
            // The stretches of the video played since the last report.
            'segments' => ['nullable', 'array', 'max:50'],
            'segments.*' => ['array', 'size:2'],
            'segments.*.0' => ['required', 'numeric', 'min:0', 'max:86400'],
            'segments.*.1' => ['required', 'numeric', 'min:0', 'max:86400'],
        ]);

        $progress = $record->handle(
            $viewer,
            $this->visible($viewer, $video),
            $validated['event'],
            (int) $validated['position'],
            isset($validated['duration']) ? (int) $validated['duration'] : null,
            (int) $validated['watched'],
            array_values(array_map(fn (array $segment) => [(float) $segment[0], (float) $segment[1]], $validated['segments'] ?? [])),
        );

        return new JsonResponse(['data' => [
            'percent' => $progress->percent,
            'position_seconds' => $progress->position_seconds,
            'completed' => $progress->completed_at !== null,
        ]]);
    }

    /**
     * A private Cloudflare R2 video, played through Banij to the signed-in
     * viewer's player, a part at a time ({@see PrivateR2Videos}).
     */
    public function stream(Request $request, string $video, PrivateR2Videos $r2): StreamResponse
    {
        $found = $this->visible($this->viewer($request), $video);

        abort_unless($found->source === LearningVideoSource::R2 && $found->storage_key !== null, 404);

        return PrivateVideo::play($request, $r2, $found->storage_key);
    }

    /**
     * @return array{search: string|null, category: string|null, sort: string, learning: string}
     */
    protected function filters(Request $request): array
    {
        $sort = $request->string('sort')->toString();
        $learning = $request->string('learning')->toString();
        $search = trim($request->string('search')->toString());
        $category = trim($request->string('category')->toString());

        return [
            'search' => $search === '' ? null : mb_substr($search, 0, 100),
            'category' => $category === '' ? null : $category,
            'sort' => in_array($sort, LearningLibrary::SORTS, true) ? $sort : 'newest',
            'learning' => in_array($learning, LearningLibrary::LEARNING, true) ? $learning : 'all',
        ];
    }

    /** A live video meant for this viewer's side; anything else is not found. */
    protected function visible(LearningViewer $viewer, string $video): LearningVideo
    {
        /** @var LearningVideo $found */
        $found = LearningVideo::query()->visible()->for($viewer->side)->with('category')->where('public_id', $video)->firstOrFail();

        return $found;
    }
}
