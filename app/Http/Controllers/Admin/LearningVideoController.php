<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Learning\Actions\ChangeLearningVideoStatus;
use App\Domain\Learning\Actions\DeleteLearningVideo;
use App\Domain\Learning\Actions\FetchVideoMetadata;
use App\Domain\Learning\Actions\SaveLearningVideo;
use App\Domain\Learning\Enums\LearningAudience;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Learning\Models\LearningCategory;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Domain\Learning\PrivateR2Videos;
use App\Domain\Learning\Queries\LearningLibrary;
use App\Http\Controllers\Controller;
use App\Http\Requests\Learning\SaveLearningVideoRequest;
use App\Http\Responses\PrivateVideo;
use App\Models\User;
use App\Support\Search\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as StreamResponse;

/**
 * The Learning Center's videos in the admin panel (decided 2026-12-14): add,
 * edit, publish, schedule, unpublish, archive and delete.
 */
class LearningVideoController extends Controller
{
    protected const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        LearningCenterPolicy::authorize(LearningCenterPolicy::canView($actor));

        $search = trim($request->string('search')->toString());
        $status = $request->string('status')->toString();
        $category = $request->string('category')->toString();
        $audience = $request->string('audience')->toString();
        $sort = $request->string('sort')->toString();
        $direction = $request->string('direction')->toString() === 'asc' ? 'asc' : 'desc';

        $videos = LearningVideo::query()
            ->with(['category', 'thumbnailFile'])
            ->withCount(['progress as completed_count' => fn (Builder $progress) => $progress->whereNotNull('completed_at')])
            ->withCount('progress as started_count')
            ->tap(fn (Builder $query) => Search::in($query, $search, LearningLibrary::searchFields()))
            ->when(in_array($status, LearningVideoStatus::values(), true), fn (Builder $query) => $query->where('status', $status))
            ->when(in_array($audience, LearningAudience::values(), true), fn (Builder $query) => $query->where('audience', $audience))
            ->when($category !== '', fn (Builder $query) => $query->whereHas('category', fn (Builder $inner) => $inner->where('public_id', $category)))
            ->when(in_array($sort, ['title', 'published_at', 'views', 'priority'], true),
                fn (Builder $query) => $query->orderBy($sort === 'views' ? 'views_count' : $sort, $direction),
                fn (Builder $query) => $query->orderByDesc('updated_at'))
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (LearningVideo $video) => [
                'id' => $video->public_id,
                'title' => $video->title,
                'category' => $video->category->localName(),
                'thumbnail' => $video->thumbnail(),
                'source' => $video->source->value,
                'source_label' => $video->source->label(),
                'status' => $video->status->value,
                'status_label' => $video->status->label(),
                'status_tone' => $video->status->tone(),
                'published_at' => $video->published_at?->toIso8601String(),
                'duration_seconds' => $video->duration_seconds,
                'views' => $video->views_count,
                'started' => (int) $video->getAttribute('started_count'),
                'completed' => (int) $video->getAttribute('completed_count'),
                'featured' => $video->is_featured,
                'priority' => $video->priority,
                'audience' => $video->audience->value,
                'audience_label' => $video->audience->label(),
            ]);

        return Inertia::render('admin/learning-center/videos/index', [
            'videos' => $videos,
            'filters' => ['search' => $search === '' ? null : $search, 'status' => $status ?: null, 'category' => $category ?: null, 'audience' => $audience ?: null],
            'statuses' => $this->options(LearningVideoStatus::cases()),
            'audiences' => $this->options(LearningAudience::cases()),
            'categories' => $this->categories(),
            'can' => $this->abilities($actor),
        ]);
    }

    public function create(Request $request): Response
    {
        $actor = $this->actor($request);
        LearningCenterPolicy::authorize(LearningCenterPolicy::canCreate($actor));

        return $this->form($actor, null);
    }

    public function store(SaveLearningVideoRequest $request, SaveLearningVideo $save): RedirectResponse
    {
        $video = $save->handle($this->actor($request), $request->toInput());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('learning.admin.flash.saved', ['title' => $video->title])]);

        return to_route('admin.learning-center.videos.index');
    }

    public function edit(Request $request, string $video): Response
    {
        $actor = $this->actor($request);
        LearningCenterPolicy::authorize(LearningCenterPolicy::canEdit($actor));

        return $this->form($actor, $this->find($video));
    }

    public function update(SaveLearningVideoRequest $request, string $video, SaveLearningVideo $save): RedirectResponse
    {
        $saved = $save->handle($this->actor($request), $request->toInput(), $this->find($video));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('learning.admin.flash.saved', ['title' => $saved->title])]);

        return to_route('admin.learning-center.videos.index');
    }

    /** Publish (or schedule, when its time is still to come), unpublish or archive. */
    public function status(Request $request, string $video, ChangeLearningVideoStatus $change): RedirectResponse
    {
        $validated = $request->validate(['to' => ['required', Rule::in(['published', 'unpublished', 'archived'])]]);
        $changed = $change->handle($this->actor($request), $this->find($video), LearningVideoStatus::from($validated['to']));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('learning.admin.flash.status', ['title' => $changed->title, 'status' => $changed->status->label()])]);

        return back();
    }

    public function destroy(Request $request, string $video, DeleteLearningVideo $delete): RedirectResponse
    {
        $delete->handle($this->actor($request), $this->find($video));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('learning.admin.flash.deleted')]);

        return to_route('admin.learning-center.videos.index');
    }

    /** What a provider says about a link, to fill the form. */
    public function metadata(Request $request, FetchVideoMetadata $fetch): JsonResponse
    {
        LearningCenterPolicy::authorize(LearningCenterPolicy::canCreate($this->actor($request)) || LearningCenterPolicy::canEdit($this->actor($request)));
        $validated = $request->validate(['url' => ['required', 'string', 'max:2048', 'url:https']]);

        return new JsonResponse(['data' => $fetch->handle($validated['url'])]);
    }

    /** A saved private video, for the form to read its length and a picture from. */
    public function file(Request $request, string $video, PrivateR2Videos $r2): StreamResponse
    {
        LearningCenterPolicy::authorize(LearningCenterPolicy::canView($this->actor($request)));
        $found = LearningVideo::query()->where('public_id', $video)->firstOrFail();

        abort_if($found->storage_key === null, 404);

        return PrivateVideo::play($request, $r2, $found->storage_key);
    }

    protected function form(User $actor, ?LearningVideo $video): Response
    {
        $video?->loadMissing(['category', 'thumbnailFile']);

        return Inertia::render('admin/learning-center/videos/form', [
            'video' => $video === null ? null : [
                'id' => $video->public_id,
                'title' => $video->title,
                'description' => $video->description,
                'category' => $video->category->public_id,
                'source' => $video->source->value,
                'url' => $video->url,
                'thumbnail' => $video->thumbnail(),
                'has_custom_thumbnail' => $video->thumbnail_file_id !== null,
                'duration_seconds' => $video->duration_seconds,
                'keywords' => implode(', ', $video->keywords),
                'priority' => $video->priority,
                'published_at' => $video->published_at?->toIso8601String(),
                'is_featured' => $video->is_featured,
                'show_on_dashboard' => $video->show_on_dashboard,
                'notify_partners' => $video->notify_partners,
                'audience' => $video->audience->value,
                'notified_at' => $video->notified_at?->toIso8601String(),
                'status' => $video->status->value,
                'views' => $video->views_count,
            ],
            'categories' => $this->categories(),
            'sources' => $this->options(LearningVideoSource::cases()),
            'statuses' => $this->options(LearningVideoStatus::cases()),
            'audiences' => $this->options(LearningAudience::cases()),
            'metadata_url' => route('admin.learning-center.videos.metadata'),
            'can' => $this->abilities($actor),
        ]);
    }

    /**
     * @param  list<LearningVideoStatus|LearningVideoSource|LearningAudience>  $cases
     * @return list<array{value: string, label: string}>
     */
    protected function options(array $cases): array
    {
        return array_map(fn (LearningVideoStatus|LearningVideoSource|LearningAudience $case) => ['value' => $case->value, 'label' => $case->label()], $cases);
    }

    /**
     * @return list<array{value: string, label: string, enabled: bool}>
     */
    protected function categories(): array
    {
        return array_values(LearningCategory::query()->ordered()->get()
            ->map(fn (LearningCategory $category) => ['value' => $category->public_id, 'label' => $category->localName(), 'enabled' => $category->is_enabled])
            ->all());
    }

    /**
     * @return array{create: bool, edit: bool, publish: bool, delete: bool}
     */
    protected function abilities(User $actor): array
    {
        return [
            'create' => LearningCenterPolicy::canCreate($actor),
            'edit' => LearningCenterPolicy::canEdit($actor),
            'publish' => LearningCenterPolicy::canPublish($actor),
            'delete' => LearningCenterPolicy::canDelete($actor),
        ];
    }

    protected function find(string $video): LearningVideo
    {
        /** @var LearningVideo $found */
        $found = LearningVideo::query()->with('category')->where('public_id', $video)->firstOrFail();

        return $found;
    }

    protected function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
