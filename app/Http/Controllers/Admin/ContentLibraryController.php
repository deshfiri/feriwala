<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Enums\ContentGroup;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Domain\ContentLibrary\Queries\AdminContentLibrary;
use App\Domain\ContentLibrary\Queries\PartnerContentLibrary;
use App\Domain\Sourcing\Queries\ProductLinkSummaries;
use App\Domain\Storage\ManagedStorage;
use App\Http\Controllers\Admin\Concerns\AnswersForContent;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Content Library as staff see it (D92): Products and what is in each, and
 * the form that puts a release together. Everything here reads; what changes the
 * library is in {@see ContentReleaseController}, {@see ContentItemController} and
 * {@see ContentUploadController}, and every action asks {@see ContentLibraryPolicy}.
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
            'accepts' => ContentFiles::types(),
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

    /** Every Product page by page, narrowed by BPC, title, SKU or barcode, for the side panel. */
    public function products(Request $request): JsonResponse
    {
        $actor = $this->actor($request);

        abort_unless(ContentLibraryPolicy::canPublish($actor) || ContentLibraryPolicy::canEdit($actor), 403);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $listing = $this->summaries->listing((string) ($validated['q'] ?? ''), (int) ($validated['page'] ?? 1));

        return response()->json([...$listing, 'data' => $this->library->withNumbers($listing['data'])]);
    }

    public function create(Request $request): Response
    {
        $actor = $this->actor($request);

        abort_unless(ContentLibraryPolicy::canPublish($actor), 403);

        // From a Product's own row: it is chosen already.
        return $this->form($request, null, Product::query()->where('public_id', $request->string('product')->toString())->get());
    }

    public function edit(Request $request, string $release): Response
    {
        $actor = $this->actor($request);

        abort_unless(ContentLibraryPolicy::canPublish($actor) || ContentLibraryPolicy::canEdit($actor), 403);

        $record = $this->release($release);

        // One that is out is changed item by item, in the list.
        abort_unless($record->status->isWaiting(), 404);

        return $this->form($request, $record, new Collection([$record->product]));
    }

    /**
     * @param  Collection<int, Product>  $products  chosen already
     */
    protected function form(Request $request, ?ContentRelease $release, Collection $products): Response
    {
        $done = $request->filled('done') ? ContentRelease::query()->where('public_id', $request->string('done')->toString())->withCount('items')->first() : null;

        return Inertia::render('admin/content-library/form', [
            'release' => $release === null ? null : [
                'id' => $release->public_id,
                'status' => $release->status->value,
                'scheduled_at' => $release->scheduled_at?->toIso8601String(),
                'notes' => $release->notes,
                'internal_notes' => $release->internal_notes,
                'notify_partners' => $release->notify_partners,
                'items' => $release->items()->with(['file', 'thumbnail'])->get()->map(fn (ContentItem $item) => [
                    'id' => $item->public_id,
                    'kind' => $item->kind(),
                    'type' => $item->type->value,
                    'file_id' => $item->file?->public_id,
                    'thumbnail_id' => $item->thumbnail?->public_id,
                    'thumbnail' => $item->thumbnail === null ? null : $this->storage->url($item->thumbnail),
                    'url' => $item->file === null ? $item->url : $this->storage->url($item->file),
                    'mime' => $item->file?->mime_type,
                    'size' => $item->file?->size_bytes,
                    'original_name' => $item->original_name,
                    'body' => $item->body,
                    'label' => $item->label,
                    'description' => $item->description,
                    'alt' => $item->alt,
                ])->all(),
            ],
            'products' => $this->library->withNumbers(array_values($this->summaries->for($products))),
            'done' => $done === null ? null : [
                'status' => $done->status->value,
                'items' => (int) $done->getAttribute('items_count'),
                'scheduled_at' => $done->scheduled_at?->toIso8601String(),
                // Every Product it went out to in the same press.
                'products' => ContentRelease::query()->with('product:id,public_id,name')
                    ->when($done->batch === null, fn ($releases) => $releases->whereKey($done->id), fn ($releases) => $releases->where('batch', $done->batch))
                    ->orderBy('id')->get()
                    ->map(fn (ContentRelease $one) => ['id' => $one->product->public_id, 'name' => $one->product->name])->all(),
            ],
            'types' => $this->typesByKind(),
            'limits' => [
                'accepts' => ContentFiles::types(),
                'max_bytes' => ContentFiles::maxBytes(),
                'parts_from_bytes' => (int) config('content_library.parts.from_megabytes') * 1024 * 1024,
            ],
            'timezone' => (string) config('app.timezone'),
            'can' => $this->abilities($this->actor($request)),
        ]);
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
