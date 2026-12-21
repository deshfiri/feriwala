<?php

namespace App\Http\Controllers\Admin;

use App\Domain\ContentLibrary\Actions\ChangeContentRelease;
use App\Domain\ContentLibrary\Actions\PublishContentRelease;
use App\Domain\ContentLibrary\Actions\SaveContentRelease;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Http\Controllers\Admin\Concerns\AnswersForContent;
use App\Http\Controllers\Controller;
use App\Http\Requests\ContentLibrary\SaveContentReleaseRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Releases of the Content Library (D92): put together, published, taken down, deleted. */
class ContentReleaseController extends Controller
{
    use AnswersForContent;

    public function __construct(
        protected SaveContentRelease $save,
        protected PublishContentRelease $publisher,
        protected ChangeContentRelease $change,
    ) {}

    public function store(SaveContentReleaseRequest $request): RedirectResponse
    {
        return $this->persist($request, null);
    }

    public function update(SaveContentReleaseRequest $request, string $release): RedirectResponse
    {
        return $this->persist($request, $this->release($release));
    }

    public function publish(Request $request, string $release): JsonResponse
    {
        $actor = $this->actor($request);
        $published = $this->orSayWhy('release', fn () => $this->publisher->handle($actor, $this->release($release)));

        return response()->json(['message' => trans_choice('content_library.said.published', $published->items()->count())]);
    }

    public function unpublish(Request $request, string $release): JsonResponse
    {
        $this->change->unpublish($this->actor($request), $this->release($release));

        return response()->json(['message' => __('content_library.said.release_unpublished')]);
    }

    public function destroy(Request $request, string $release): JsonResponse
    {
        $this->change->delete($this->actor($request), $this->release($release));

        return response()->json(['message' => __('content_library.said.release_deleted')]);
    }

    protected function persist(SaveContentReleaseRequest $request, ?ContentRelease $release): RedirectResponse
    {
        $validated = $request->validated();
        $product = $this->product($validated['product_id']);

        $saved = $this->orSayWhy('items', fn () => $this->save->handle(
            $this->actor($request), $release, $product, $validated['action'], $validated['items'], $request->settings(),
        ));

        if ($validated['action'] === SaveContentRelease::DRAFT) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('content_library.said.draft_saved')]);

            return to_route('admin.content-library.releases.edit', $saved->public_id);
        }

        return to_route('admin.content-library.create', ['product' => $product->public_id, 'done' => $saved->public_id]);
    }
}
