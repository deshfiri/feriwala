<?php

namespace App\Http\Controllers\Admin;

use App\Domain\ContentLibrary\Actions\ChangeContentItems;
use App\Domain\ContentLibrary\Actions\EditContentItem;
use App\Domain\ContentLibrary\ContentPresenter;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Queries\AdminContentLibrary;
use App\Domain\ContentLibrary\Support\ContentDownload;
use App\Http\Controllers\Admin\Concerns\AnswersForContent;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Items already in the Content Library (D92): opened, saved, and changed one or many at a time. */
class ContentItemController extends Controller
{
    use AnswersForContent;

    public function __construct(
        protected ChangeContentItems $change,
        protected EditContentItem $edit,
        protected ContentPresenter $presenter,
        protected AdminContentLibrary $library,
        protected ContentDownload $downloads,
    ) {}

    public function show(Request $request, string $item): JsonResponse
    {
        $this->viewer($request);
        $record = $this->item($item);

        return response()->json($this->presenter->preview($record, $record->product));
    }

    /** Staff's own downloads are not counted among Partners'. */
    public function download(Request $request, string $item): Response
    {
        $this->viewer($request);

        $record = $this->item($item);

        return $this->downloads->respond($record) ?? $this->downloads->missing($record);
    }

    /** One thing done to every item chosen. */
    public function many(Request $request): JsonResponse
    {
        $actor = $this->viewer($request);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'ids.*' => ['required', 'string', 'distinct'],
            'do' => ['required', Rule::in(['type', 'publish', 'unpublish', 'delete'])],
            'type' => ['required_if:do,type', 'nullable', Rule::enum(ContentType::class)],
        ]);

        $ids = $validated['ids'];

        $changed = $this->orSayWhy('ids', fn () => match ($validated['do']) {
            'type' => $this->change->setType($actor, $ids, ContentType::from($validated['type'])),
            'publish' => $this->change->publish($actor, $ids),
            'unpublish' => $this->change->unpublish($actor, $ids),
            default => $this->change->delete($actor, $ids),
        });

        return response()->json([
            'changed' => $changed,
            'message' => trans_choice('content_library.said.'.$validated['do'], $changed),
        ]);
    }

    /** Another file, other words or another address in the same item. */
    public function update(Request $request, string $item): JsonResponse
    {
        $actor = $this->viewer($request);

        $validated = $request->validate([
            'file_id' => ['nullable', 'string'],
            'thumbnail_id' => ['nullable', 'string'],
            'original_name' => ['nullable', 'string'],
            'body' => ['nullable', 'string'],
            'url' => ['nullable', 'string', 'max:2048'],
            'label' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
        ]);

        $record = $this->item($item);

        $saved = $this->orSayWhy('item', fn () => isset($validated['file_id'])
            ? $this->edit->replaceFile($actor, $record, $validated['file_id'], $validated['thumbnail_id'] ?? null, $validated['original_name'] ?? null)
            : $this->edit->rewrite($actor, $record, $validated));

        return response()->json([
            'item' => $this->library->row($saved->load(['file', 'thumbnail', 'release'])),
            'message' => __(isset($validated['file_id']) ? 'content_library.said.replaced' : 'content_library.said.updated'),
        ]);
    }
}
