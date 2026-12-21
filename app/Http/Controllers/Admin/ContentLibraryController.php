<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Actions\SaveContentLibraryItem;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Enums\ContentGroup;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Models\ContentLibraryItem;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Domain\ContentLibrary\Queries\AdminContentLibrary;
use App\Domain\ContentLibrary\Queries\PartnerContentLibrary;
use App\Domain\Sourcing\Queries\ProductLinkSummaries;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use App\Http\Controllers\Admin\Concerns\AnswersForContent;
use App\Http\Controllers\Controller;
use App\Http\Requests\ContentLibrary\SaveContentLibraryItemRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Content Library as staff see it (D92): Products and what is in each, and
 * the form content is written in. What changes single items or releases in the
 * list is in {@see ContentItemController} and {@see ContentReleaseController}, and
 * every action asks {@see ContentLibraryPolicy}.
 */
class ContentLibraryController extends Controller
{
    use AnswersForContent;

    public const PER_PAGE = [25, 50, 100];

    /** As many open rows as an address brings back at once. */
    public const MOST_OPEN = 5;

    public function __construct(
        protected AdminContentLibrary $library,
        protected ManagedStorage $storage,
        protected SaveContentLibraryItem $save,
        protected ProductLinkSummaries $summaries,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->viewer($request);
        $filters = $this->filters($request);
        $perPage = (int) $request->query('per_page', '25');

        return Inertia::render('admin/content-library/index', [
            'products' => $this->library->products(
                trim($request->string('search')->toString()),
                in_array($perPage, self::PER_PAGE, true) ? $perPage : self::PER_PAGE[0],
                $filters,
            ),
            'opened' => $this->opened($request, $filters),
            'to_review' => $this->library->toReview(),
            'types' => $this->typesByKind(),
            'can' => $this->abilities($actor),
        ]);
    }

    /** A page of one Product's items, for a row opened in the list. */
    public function items(Request $request, string $product): JsonResponse
    {
        $this->viewer($request);

        return response()->json($this->library->items($this->product($product), $this->filters($request), $request->integer('page', 1)));
    }

    public function releases(Request $request, string $product): JsonResponse
    {
        $this->viewer($request);

        return response()->json(['data' => $this->library->releases($this->product($product))]);
    }

    public function statistics(Request $request, string $product): JsonResponse
    {
        $this->viewer($request);

        return response()->json($this->library->statistics($this->product($product)));
    }

    /**
     * Products to release content to: the same BPC, title, SKU and barcode search
     * the Product links use, page by page.
     */
    public function products(Request $request): JsonResponse
    {
        $actor = $this->actor($request);

        abort_unless(ContentLibraryPolicy::canPublish($actor) || ContentLibraryPolicy::canEdit($actor), 403);

        $validated = $request->validate([
            'q' => ['nullable', 'string'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->summaries->listing((string) ($validated['q'] ?? ''), (int) ($validated['page'] ?? 1)));
    }

    public function create(Request $request): Response
    {
        $actor = $this->actor($request);

        abort_unless(ContentLibraryPolicy::canPublish($actor), 403);

        // From a Product's own row: it is chosen already.
        $products = Product::query()->where('public_id', $request->string('product')->toString())->get();

        return $this->form($actor, null, array_values($this->summaries->for($products)));
    }

    public function store(SaveContentLibraryItemRequest $request): RedirectResponse
    {
        return $this->persist($request, null);
    }

    public function edit(Request $request, string $item): Response
    {
        $record = $this->libraryItem($item);

        return $this->form($this->viewer($request), $record, array_values($this->summaries->for($record->products()->get())));
    }

    public function update(SaveContentLibraryItemRequest $request, string $item): RedirectResponse
    {
        return $this->persist($request, $this->libraryItem($item));
    }

    protected function persist(SaveContentLibraryItemRequest $request, ?ContentLibraryItem $item): RedirectResponse
    {
        $validated = $request->validated();

        $saved = $this->orSayWhy('blocks', fn () => $this->save->handle(
            $this->actor($request), $item, $validated['title'], $validated['blocks'], $validated['product_ids'],
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __($item === null ? 'content_library.published' : 'content_library.updated', ['title' => $saved->title])]);

        return to_route('admin.content-library.index');
    }

    /**
     * @param  list<array<string, mixed>>  $products  as the Product links describe them
     */
    protected function form(User $actor, ?ContentLibraryItem $item, array $products): Response
    {
        $files = StoredFile::query()
            ->whereIn('public_id', array_filter(array_column($item->blocks ?? [], 'file_id')))
            ->get()
            ->keyBy('public_id');

        return Inertia::render('admin/content-library/form', [
            'item' => $item === null ? null : [
                'id' => $item->public_id,
                'title' => $item->title,
                'blocks' => array_map(function (array $block) use ($files) {
                    $file = $files->get((string) ($block['file_id'] ?? ''));

                    return $file === null ? $block : [...$block, 'url' => $this->storage->url($file), 'mime_type' => $file->mime_type];
                }, array_values($item->blocks)),
            ],
            'products' => $products,
            'limits' => [
                'image_types' => ContentFiles::IMAGE_TYPES,
                'video_types' => ContentFiles::VIDEO_TYPES,
                'parts_from_bytes' => (int) config('content_library.parts.from_megabytes') * 1024 * 1024,
            ],
            'can' => $this->abilities($actor),
        ]);
    }

    protected function libraryItem(string $publicId): ContentLibraryItem
    {
        return ContentLibraryItem::query()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * @return array{group: ContentGroup|null, status: ContentStatus|null, review: bool, from: CarbonImmutable|null, to: CarbonImmutable|null, sort: string}
     */
    protected function filters(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => ['nullable', Rule::in(PartnerContentLibrary::SORTS)],
        ]);

        return [
            'group' => ContentGroup::tryFrom($request->string('group')->toString()),
            'status' => ContentStatus::tryFrom($request->string('status')->toString()),
            'review' => $request->boolean('review'),
            'from' => isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->startOfDay() : null,
            'to' => isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->endOfDay() : null,
            'sort' => $validated['sort'] ?? 'latest',
        ];
    }

    /**
     * The rows the address says are open, with their first page of items, so Back
     * finds the list as tall as it was left.
     *
     * @param  array{group: ContentGroup|null, status: ContentStatus|null, review: bool, from: CarbonImmutable|null, to: CarbonImmutable|null, sort: string}  $filters
     * @return array<string, mixed>|object
     */
    protected function opened(Request $request, array $filters): array|object
    {
        $ids = array_slice(array_filter(explode(',', $request->string('open')->toString())), 0, self::MOST_OPEN);

        $opened = Product::query()->whereIn('public_id', $ids)->get()
            ->mapWithKeys(fn (Product $product) => [$product->public_id => $this->library->items($product, $filters, 1)])
            ->all();

        return $opened === [] ? (object) [] : $opened;
    }
}
