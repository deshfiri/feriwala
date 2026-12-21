<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalog\Models\Product;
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

/** Releases of the Content Library (D92): put together, published, unpublished, deleted. */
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
        $this->orSayWhy('release', fn () => $this->change->delete($this->actor($request), $this->release($release)));

        return response()->json(['message' => __('content_library.said.release_deleted')]);
    }

    protected function persist(SaveContentReleaseRequest $request, ?ContentRelease $release): RedirectResponse
    {
        $validated = $request->validated();
        // In the order they were chosen.
        $products = Product::query()->whereIn('public_id', $validated['product_ids'])->get()
            ->sortBy(fn (Product $product) => array_search($product->public_id, $validated['product_ids'], true))
            ->values()
            ->toBase();

        $saved = $this->orSayWhy('items', fn () => $release === null
            ? $this->save->forProducts($this->actor($request), $products, $validated['action'], $validated['items'], $request->settings())
            : collect([$this->save->handle($this->actor($request), $release, $products->firstOrFail(), $validated['action'], $validated['items'], $request->settings())]));
        $first = $saved->firstOrFail();

        if ($validated['action'] === SaveContentRelease::DRAFT) {
            Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('content_library.said.draft_saved', $saved->count())]);

            return $saved->count() === 1
                ? to_route('admin.content-library.releases.edit', $first->public_id)
                : to_route('admin.content-library.index', ['status' => 'draft']);
        }

        $items = count($validated['items']);
        $message = match (true) {
            $first->scheduled_at !== null && $validated['action'] === SaveContentRelease::SCHEDULE => trans_choice('content_library.said.scheduled', $items, [
                'when' => $first->scheduled_at->timezone(config('app.timezone'))->isoFormat('D MMM YYYY, h:mm A'),
            ]),
            $saved->count() > 1 => __('content_library.said.published_many', ['count' => $saved->count()]),
            default => trans_choice('content_library.said.published', $items),
        };
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        // To the Product, where the release it just got is pointed at; several
        // Products are together at the top of the list.
        return $saved->count() === 1
            ? to_route('admin.content-library.products.show', ['product' => $first->product->public_id, 'release' => $first->public_id])
            : to_route('admin.content-library.index');
    }
}
