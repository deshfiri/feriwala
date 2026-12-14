<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Learning\Actions\RecordLearningProgress;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\PrivateR2Videos;
use App\Domain\Learning\Queries\LearningLibrary;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The Learning Center in the Partner panel (decided 2026-12-14): every
 * published video, to every member of every business account alike — no
 * package, plan or audience restricts it. Progress is each person's own.
 */
class LearningCenterController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(protected LearningLibrary $library) {}

    public function index(Request $request): Response
    {
        $this->businessAccountFor($request);
        $filters = $this->filters($request);
        $user = $this->person($request);

        try {
            $videos = $this->library->page($user, $filters);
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

        return Inertia::render('learning/index', [
            ...$payload,
            'categories' => $this->library->categories(),
            'featured' => $unfiltered ? $this->library->featured($user) : null,
            'filters' => $filters,
            'more_url' => route('learning.more'),
        ]);
    }

    /** The next page of the same list, for "Load more". */
    public function more(Request $request): JsonResponse
    {
        $this->businessAccountFor($request);
        $page = max(1, (int) $request->integer('page', 2));
        $videos = $this->library->page($this->person($request), $this->filters($request), $page);

        return new JsonResponse([
            'data' => $videos->items(),
            'page' => $videos->currentPage(),
            'last_page' => $videos->lastPage(),
        ]);
    }

    public function show(Request $request, string $video): Response
    {
        $this->businessAccountFor($request);

        return Inertia::render('learning/show', [
            'video' => $this->library->detail($this->person($request), $this->visible($video)),
            'progress_url' => route('learning.progress', $video),
        ]);
    }

    /** What the player reports: playback started, where they are, and what they watched. */
    public function progress(Request $request, string $video, RecordLearningProgress $record): JsonResponse
    {
        $account = $this->businessAccountFor($request);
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
            $this->person($request),
            $account,
            $this->visible($video),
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

    /**
     * A private Cloudflare R2 video (decided 2026-12-15): a link signed at this
     * moment, for the signed-in Partner's player — never stored, never shown.
     * The player asks again when a link runs out mid-video.
     */
    public function stream(string $video, PrivateR2Videos $r2): RedirectResponse
    {
        $found = $this->visible($video);

        abort_unless($found->source === LearningVideoSource::R2 && $found->storage_key !== null, 404);

        $url = $r2->signedUrl($found->storage_key, $found->duration_seconds);

        abort_if($url === null, 503);

        return redirect()->away($url)->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    protected function visible(string $video): LearningVideo
    {
        /** @var LearningVideo $found */
        $found = LearningVideo::query()->visible()->with('category')->where('public_id', $video)->firstOrFail();

        return $found;
    }

    protected function person(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
