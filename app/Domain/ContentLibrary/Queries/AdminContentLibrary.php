<?php

namespace App\Domain\ContentLibrary\Queries;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\ContentLibrary\ContentPresenter;
use App\Domain\ContentLibrary\Enums\ContentGroup;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Support\ContentCounts;
use App\Domain\Sourcing\Queries\ProductLinkSummaries;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Content Library as staff manage it (D92): every Product that has content,
 * each once, whatever stands in it, and all of its items and releases.
 *
 * @phpstan-type Filters array{group?: ContentGroup|null, status?: ContentStatus|null, review?: bool, from?: CarbonImmutable|null, to?: CarbonImmutable|null, sort?: string}
 */
class AdminContentLibrary
{
    public const ITEMS_PER_PAGE = 50;

    public function __construct(
        protected ContentPresenter $presenter,
    ) {}

    /**
     * @param  Filters  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function products(string $search, int $perPage, array $filters): LengthAwarePaginator
    {
        $sort = $filters['sort'] ?? 'latest';

        $totals = $this->all()
            ->select('product_id')
            ->selectRaw('count(*) as items_count')
            ->selectRaw('max(published_at) as latest_release_at')
            // A draft just put together is news here too, though nothing is out.
            ->selectRaw('max(coalesce(published_at, created_at)) as latest_at')
            ->groupBy('product_id');

        $page = Product::query()
            ->joinSub($totals, 'content', 'content.product_id', '=', 'products.id')
            ->select(['products.*', 'content.items_count', 'content.latest_release_at'])
            ->with(['media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE)])
            ->tap(fn (Builder $query) => $this->search($query, $search))
            ->when($this->narrows($filters), fn (Builder $query) => $query->whereIn('products.id', $this->narrowed($filters)->select('product_id')))
            ->when($sort === 'latest', fn (Builder $query) => $query->orderByDesc('content.latest_at'))
            ->when($sort === 'oldest', fn (Builder $query) => $query->orderBy('content.latest_at'))
            ->when($sort === 'name', fn (Builder $query) => $query->orderByRaw('lower(products.name)'))
            ->when($sort === 'name_desc', fn (Builder $query) => $query->orderByRaw('lower(products.name) desc'))
            ->when($sort === 'most', fn (Builder $query) => $query->orderByDesc('content.items_count'))
            ->orderByDesc('products.id')
            ->paginate($perPage)
            ->withQueryString();

        $counts = $this->counts($page->getCollection()->pluck('id'));

        /** @var LengthAwarePaginator<int, array<string, mixed>> */
        return $page->through(fn (Product $product) => [
            ...$this->summary($product),
            'counts' => $counts[$product->id]['groups'] ?? [],
            'waiting' => $counts[$product->id]['waiting'] ?? 0,
            'total' => (int) $product->getAttribute('items_count'),
            'latest_at' => $product->getAttribute('latest_release_at') === null
                ? null
                : CarbonImmutable::parse((string) $product->getAttribute('latest_release_at'))->toIso8601String(),
        ]);
    }

    /**
     * Products as the picker lists them, each with the last number given for each
     * type, so what is about to be published can be called by its name.
     *
     * @param  list<array<string, mixed>>  $summaries  as {@see ProductLinkSummaries} describes them
     * @return list<array<string, mixed>>
     */
    public function withNumbers(array $summaries): array
    {
        $last = DB::table('content_sequences')
            ->join('products', 'products.id', '=', 'content_sequences.product_id')
            ->whereIn('products.public_id', array_column($summaries, 'id'))
            ->get(['products.public_id', 'content_sequences.type', 'content_sequences.last_serial'])
            ->groupBy('public_id');

        return array_map(fn (array $summary) => [
            ...$summary,
            'last' => (object) ($last[$summary['id']] ?? collect())->pluck('last_serial', 'type')->all(),
        ], $summaries);
    }

    /**
     * A page of one Product's items, release by release: what is waiting first,
     * then the newest.
     *
     * @param  Filters  $filters
     * @return array{data: list<array<string, mixed>>, releases: array<string, array<string, mixed>>|object, counts: object, total: int, bytes: int, next: int|null}
     */
    public function items(Product $product, array $filters, int $page): array
    {
        $page = max(1, $page);
        $matching = fn () => $this->narrowed($filters)->where('product_id', $product->id);
        $total = $matching()->count();

        $items = ContentItem::query()
            ->whereIn('id', $matching()->select('id'))
            ->with(['file', 'thumbnail', 'release'])
            ->orderByRaw('published_at desc nulls first')
            ->tap(ContentItem::inListOrder(...))
            ->offset(($page - 1) * self::ITEMS_PER_PAGE)
            ->limit(self::ITEMS_PER_PAGE)
            ->get();

        return [
            'data' => array_values($items->map(fn (ContentItem $item) => $this->row($item))->all()),
            'releases' => $this->releases($product, $items->pluck('content_release_id')),
            'counts' => (object) ($this->counts(collect([$product->id]))[$product->id]['groups'] ?? []),
            'total' => $total,
            'bytes' => (int) $this->all()->where('product_id', $product->id)
                ->join('stored_files', 'stored_files.id', '=', 'content_items.stored_file_id')->sum('stored_files.size_bytes'),
            'next' => $page * self::ITEMS_PER_PAGE < $total ? $page + 1 : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function row(ContentItem $item): array
    {
        return [
            ...$this->presenter->row($item),
            'status' => $item->status->value,
            'review' => $item->review_reason,
            'downloads' => $item->downloads_count,
            'original_name' => $item->original_name,
            'scheduled_at' => $item->status === ContentStatus::Scheduled ? $item->release->scheduled_at?->toIso8601String() : null,
        ];
    }

    /**
     * What staff see of these releases of a Product, by id.
     *
     * @param  Collection<int, int>  $ids
     * @return array<string, array<string, mixed>>|object
     */
    protected function releases(Product $product, Collection $ids): array|object
    {
        $releases = ContentRelease::query()->whereIn('id', $ids->unique())->with('creator:id,name')->get();
        $numbers = ContentRelease::numbersFor($product->id);
        $latest = ContentRelease::query()->live()->where('product_id', $product->id)->orderByDesc('published_at')->orderByDesc('id')->value('id');

        $counts = $this->all()
            ->whereIn('content_release_id', $releases->pluck('id'))
            ->selectRaw('content_release_id, type, count(*) as items')
            ->groupBy('content_release_id', 'type')
            ->get()
            ->groupBy('content_release_id');

        $described = $releases->mapWithKeys(fn (ContentRelease $release) => [$release->public_id => [
            'id' => $release->public_id,
            'number' => $numbers[$release->id] ?? null,
            'status' => $release->status->value,
            'title' => $release->legacy_title,
            'contents' => ContentCounts::phrase(ContentCounts::byGroup(($counts[$release->id] ?? collect())->pluck('items', 'type'))),
            'at' => ($release->published_at ?? $release->scheduled_at ?? $release->created_at)->toIso8601String(),
            'latest' => $release->id === $latest,
            'by' => $release->creator?->name,
            'notes' => $release->notes,
            'internal_notes' => $release->internal_notes,
            'notified' => $release->notified_at !== null,
            'editable' => $release->status->isWaiting(),
        ]])->all();

        return $described === [] ? (object) [] : $described;
    }

    /**
     * How a Product's content is used: every item, the most downloaded first.
     *
     * @return array{downloads: int, partners: int, items: list<array{id: string, name: string, downloads: int, viewers: int, last_at: string|null}>}
     */
    public function statistics(Product $product): array
    {
        $views = DB::table('content_views')->selectRaw('content_item_id, count(*) as viewers')->groupBy('content_item_id');
        $downloads = DB::table('content_downloads')->selectRaw('content_item_id, max(downloaded_at) as last_at')->groupBy('content_item_id');

        $items = ContentItem::query()
            ->where('content_items.product_id', $product->id)
            ->whereNotNull('serial')
            ->leftJoinSub($views, 'views', 'views.content_item_id', '=', 'content_items.id')
            ->leftJoinSub($downloads, 'downloads', 'downloads.content_item_id', '=', 'content_items.id')
            ->select(['content_items.*', 'views.viewers', 'downloads.last_at'])
            ->orderByDesc('downloads_count')->orderByDesc('content_items.published_at')->orderBy('content_items.id')
            ->limit(200)
            ->get();

        $all = DB::table('content_downloads')
            ->join('content_items', 'content_items.id', '=', 'content_downloads.content_item_id')
            ->where('content_items.product_id', $product->id);

        return [
            'downloads' => (clone $all)->count(),
            'partners' => (clone $all)->distinct()->count('content_downloads.business_account_id'),
            'items' => array_values($items->map(fn (ContentItem $item) => [
                'id' => $item->public_id,
                'name' => $item->name(),
                'downloads' => $item->downloads_count,
                'viewers' => (int) $item->getAttribute('viewers'),
                'last_at' => $item->getAttribute('last_at') === null ? null : CarbonImmutable::parse((string) $item->getAttribute('last_at'))->toIso8601String(),
            ])->all()),
        ];
    }

    /** How many items copied from before still have to be looked at. */
    public function toReview(): int
    {
        return $this->all()->whereNotNull('review_reason')->count();
    }

    /**
     * @return array{id: string, name: string, bpc: string, image: string|null}
     */
    public function summary(Product $product): array
    {
        return [
            'id' => $product->public_id,
            'name' => $product->name,
            'bpc' => $product->sku,
            'image' => $this->presenter->picture($product),
        ];
    }

    /**
     * @param  Collection<int, int>  $productIds
     * @return array<int, array{groups: array<string, int>, waiting: int}>
     */
    protected function counts(Collection $productIds): array
    {
        return $this->all()
            ->whereIn('product_id', $productIds)
            ->selectRaw("product_id, type, count(*) as items, count(*) filter (where status in ('draft', 'scheduled')) as waiting")
            ->groupBy('product_id', 'type')
            ->get()
            ->groupBy('product_id')
            ->map(fn (Collection $types) => [
                'groups' => ContentCounts::byGroup($types->pluck('items', 'type')),
                'waiting' => (int) $types->sum('waiting'),
            ])
            ->all();
    }

    /**
     * @param  Builder<Product>  $query
     */
    protected function search(Builder $query, string $search): void
    {
        if ($search !== '') {
            $pattern = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $inner) => $inner->where('products.name', 'ilike', $pattern)->orWhere('products.sku', 'ilike', $pattern));
        }
    }

    protected function all(): QueryBuilder
    {
        return DB::table('content_items')->whereNull('content_items.deleted_at');
    }

    /** @param  Filters  $filters */
    protected function narrows(array $filters): bool
    {
        return array_filter([$filters['group'] ?? null, $filters['status'] ?? null, $filters['review'] ?? false, $filters['from'] ?? null, $filters['to'] ?? null]) !== [];
    }

    /** @param  Filters  $filters */
    protected function narrowed(array $filters): QueryBuilder
    {
        $group = $filters['group'] ?? null;
        $status = $filters['status'] ?? null;

        return $this->all()
            ->when($group !== null, fn (QueryBuilder $items) => $items->whereIn('type', $group?->typeValues() ?? []))
            ->when($status !== null, fn (QueryBuilder $items) => $items->where('status', $status?->value))
            ->when($filters['review'] ?? false, fn (QueryBuilder $items) => $items->whereNotNull('review_reason'))
            ->when($filters['from'] ?? null, fn (QueryBuilder $items, CarbonImmutable $from) => $items->where('published_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (QueryBuilder $items, CarbonImmutable $to) => $items->where('published_at', '<=', $to));
    }
}
