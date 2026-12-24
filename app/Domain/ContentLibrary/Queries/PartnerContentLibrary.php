<?php

namespace App\Domain\ContentLibrary\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Catalog\Search\ProductSearch;
use App\Domain\ContentLibrary\ContentPresenter;
use App\Domain\ContentLibrary\Enums\ContentGroup;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Models\ContentArchive;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Support\ContentCounts;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Content Library as a Partner reads it (D90, D92): every Product the account
 * may use that has content, each once, and the content of one of them.
 *
 * Which Products those are is {@see ProductEligibility}'s answer, the same as on
 * Browse Products, and it is asked for every item too: an item's id alone opens
 * nothing. Only what is published is ever counted, listed or found here.
 *
 * @phpstan-type Filters array{group?: ContentGroup|null, sort?: string, only_new?: bool, from?: CarbonImmutable|null, to?: CarbonImmutable|null}
 */
class PartnerContentLibrary
{
    public const SORTS = ['latest', 'oldest', 'name', 'name_desc', 'most'];

    public const ITEMS_PER_PAGE = 50;

    public function __construct(
        protected ProductEligibility $eligibility,
        protected ContentPresenter $presenter,
    ) {}

    /**
     * Each Product carries its newest release as `latest_release_title` and
     * `latest_release_at`, how many it has as `releases_count`, how many items of
     * each group as `content_counts`, and for a reader how many are new to them
     * as `new_count`.
     *
     * @param  Filters  $filters
     * @return LengthAwarePaginator<int, Product>
     */
    public function products(BusinessAccount $account, string $search, int $perPage, array $filters = [], ?User $reader = null): LengthAwarePaginator
    {
        $sort = $filters['sort'] ?? 'latest';

        $products = $this->withContent($account, $filters, $reader)
            ->when($search !== '', fn (Builder $query) => app(ProductSearch::class)->apply($query, $search, bestFirst: false))
            ->when($sort === 'latest', fn (Builder $query) => $query->orderByDesc('released.latest_release_at'))
            ->when($sort === 'oldest', fn (Builder $query) => $query->orderBy('released.latest_release_at'))
            ->when($sort === 'name', fn (Builder $query) => $query->orderByRaw('lower(products.name)'))
            ->when($sort === 'name_desc', fn (Builder $query) => $query->orderByRaw('lower(products.name) desc'))
            ->when($sort === 'most', fn (Builder $query) => $query->orderByDesc('released.items_count'))
            ->orderByDesc('products.id')
            ->paginate($perPage)
            ->withQueryString();

        $this->describe($products->getCollection(), $reader);

        return $products;
    }

    /** One Product with content, or null when there is none this account may read. */
    public function product(BusinessAccount $account, string $slug, ?User $reader = null): ?Product
    {
        $id = Product::query()->where('slug', $slug)->value('id');

        // Only its own content is added up, not the whole library's.
        $product = $id === null ? null : $this->withContent($account, [], $reader, (int) $id)->whereKey($id)->first();

        if ($product !== null) {
            $this->describe(collect([$product]), $reader);
        }

        return $product;
    }

    /**
     * A page of one Product's content, release by release and the newest first,
     * with what is known of each release it touches.
     *
     * @return array{data: list<array<string, mixed>>, releases: array<string, array<string, mixed>>|object, counts: array<string, int>, total: int, next: int|null}
     */
    public function items(Product $product, ?ContentGroup $group, int $page, User $reader): array
    {
        $page = max(1, $page);
        $counts = $this->counts([$product->id])[$product->id] ?? [];
        $total = $group === null ? array_sum($counts) : ($counts[$group->value] ?? 0);

        $items = ContentItem::query()->live()
            ->where('product_id', $product->id)
            ->when($group !== null, fn (Builder $query) => $query->whereIn('type', $group?->typeValues() ?? []))
            ->with(['file', 'thumbnail', 'release'])
            ->orderByDesc('published_at')
            ->tap(ContentItem::inListOrder(...))
            ->offset(($page - 1) * self::ITEMS_PER_PAGE)
            ->limit(self::ITEMS_PER_PAGE)
            ->get();

        $new = $this->newItems($reader)->whereIn('content_items.id', $items->pluck('id'))->pluck('content_items.id')->flip();

        return [
            'data' => array_values($items->map(fn (ContentItem $item) => $this->presenter->row($item, $new->has($item->id)))->all()),
            'releases' => $this->releasesIn($product, $items),
            'counts' => $counts,
            'total' => $total,
            'next' => $page * self::ITEMS_PER_PAGE < $total ? $page + 1 : null,
        ];
    }

    /**
     * The releases these items are of, by id.
     *
     * @param  EloquentCollection<int, ContentItem>  $items  with their `release`
     * @return array<string, array{number: int, title: string|null, at: string, contents: string, latest: bool}>|object
     */
    protected function releasesIn(Product $product, EloquentCollection $items): array|object
    {
        $releases = $items->pluck('release')->unique('id');
        $numbers = ContentRelease::numbersFor($product->id);
        $latest = ContentRelease::query()->live()->where('product_id', $product->id)->orderByDesc('published_at')->orderByDesc('id')->value('id');

        $types = $this->live()
            ->whereIn('content_release_id', $releases->pluck('id'))
            ->selectRaw('content_release_id, type, count(*) as items')
            ->groupBy('content_release_id', 'type')
            ->get()
            ->groupBy('content_release_id');

        $described = $releases->mapWithKeys(fn (ContentRelease $release) => [$release->public_id => [
            'number' => $numbers[$release->id],
            'title' => $release->legacy_title,
            'at' => (string) $release->published_at?->toIso8601String(),
            'contents' => ContentCounts::phrase(ContentCounts::byGroup(($types[$release->id] ?? collect())->pluck('items', 'type'))),
            'latest' => $release->id === $latest,
        ]])->all();

        return $described === [] ? (object) [] : $described;
    }

    /** One item, when it is out and this account may use its Product. */
    public function item(BusinessAccount $account, string $publicId): ?ContentItem
    {
        $item = ContentItem::query()->live()->where('public_id', $publicId)->with(['file', 'thumbnail', 'release', 'product'])->first();

        return $item !== null && $this->eligibility->usableQuery($account)->whereKey($item->product_id)->exists() ? $item : null;
    }

    /**
     * What a ZIP asked for is made of: only what is out, of this Product.
     *
     * @param  list<string>|null  $publicIds  the ones chosen, or null for all
     * @param  string|null  $release  only what is of this release
     * @return EloquentCollection<int, ContentItem>
     */
    public function downloadable(Product $product, ?ContentGroup $group, ?array $publicIds, ?string $release = null): EloquentCollection
    {
        return ContentItem::query()->live()
            ->where('product_id', $product->id)
            // A link is only opened; a picture's link is saved as a picture is (D123).
            ->where(fn (Builder $query) => $query->whereNull('url')->orWhereNotNull('link_mime_type'))
            ->when($group !== null, fn (Builder $query) => $query->whereIn('type', $group?->typeValues() ?? []))
            ->when($release !== null, fn (Builder $query) => $query->whereHas('release', fn (Builder $of) => $of->where('public_id', $release)))
            ->when($publicIds !== null, fn (Builder $query) => $query->whereIn('public_id', $publicIds ?? []))
            ->with('file')
            ->get();
    }

    /**
     * A ZIP this account may have: its Product is one it may use, and everything
     * in it is still out.
     */
    public function archive(BusinessAccount $account, string $publicId): ?ContentArchive
    {
        $archive = ContentArchive::query()->with(['file', 'product'])->where('public_id', $publicId)->where('expires_at', '>', now())->first();

        return $archive !== null
            && $this->eligibility->usableQuery($account)->whereKey($archive->product_id)->exists()
            && ContentItem::query()->live()->whereIn('id', $archive->item_ids)->count() === count($archive->item_ids)
                ? $archive
                : null;
    }

    /** How many items are new to this person, over every Product they may use. */
    public function newCount(BusinessAccount $account, User $reader): int
    {
        return $this->newItems($reader)
            ->whereIn('content_items.product_id', $this->eligibility->usableQuery($account)->select('products.id'))
            ->count();
    }

    /**
     * Everything released for a Product, newest first, in the block shape the
     * mobile app renders. Without updates where the Product's own are shown beside
     * them already.
     *
     * @return list<array{id: string, title: string, published_at: string, blocks: list<array<string, mixed>>}>
     */
    public function releasesOf(Product $product, bool $withUpdates = true): array
    {
        return array_values(ContentRelease::query()->live()
            ->where('product_id', $product->id)
            ->when(! $withUpdates, fn (Builder $query) => $query->where('source', '!=', ContentRelease::SOURCE_PRODUCT_UPDATE))
            ->with(['items' => fn ($items) => $items->where('status', ContentStatus::Published->value)->with('file')])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ContentRelease $release) => [
                'id' => $release->public_id,
                'title' => ContentPresenter::releaseTitle($release->legacy_title, ContentCounts::byGroup($release->items->countBy(fn (ContentItem $item) => $item->type->value))),
                'published_at' => (string) $release->published_at?->toIso8601String(),
                'blocks' => $this->presenter->blocks($release),
            ])
            ->all());
    }

    /**
     * The Products this account may use that have content, with what is known of
     * all their content together.
     *
     * @param  Filters  $filters
     * @return Builder<Product>
     */
    protected function withContent(BusinessAccount $account, array $filters, ?User $reader, ?int $only = null): Builder
    {
        $released = $this->live()
            ->when($only !== null, fn (QueryBuilder $items) => $items->where('product_id', $only))
            ->select('product_id')
            ->selectRaw('max(published_at) as latest_release_at')
            ->selectRaw('count(*) as items_count')
            ->selectRaw('count(distinct content_release_id) as releases_count')
            ->groupBy('product_id');

        $group = $filters['group'] ?? null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;

        return $this->eligibility->usableQuery($account)
            ->joinSub($released, 'released', 'released.product_id', '=', 'products.id')
            ->select(['products.*', 'released.latest_release_at', 'released.releases_count', 'released.items_count'])
            ->with([
                'category:id,name',
                'media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE),
            ])
            // One item that is all of what was asked for, not one for each.
            ->when($group !== null || $from !== null || $to !== null, fn (Builder $query) => $query->whereIn('products.id', $this->live()
                ->select('product_id')
                ->when($group !== null, fn (QueryBuilder $items) => $items->whereIn('type', $group?->typeValues() ?? []))
                ->when($from !== null, fn (QueryBuilder $items) => $items->where('published_at', '>=', $from))
                ->when($to !== null, fn (QueryBuilder $items) => $items->where('published_at', '<=', $to))))
            ->when(($filters['only_new'] ?? false) && $reader !== null, fn (Builder $query) => $query
                ->whereIn('products.id', $reader === null ? [] : $this->newItems($reader)->select('content_items.product_id')));
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    protected function describe(Collection $products, ?User $reader): void
    {
        $ids = array_values($products->map(fn (Product $product) => $product->id)->all());
        $counts = $this->counts($ids);
        $titles = $this->latestTitles($ids);
        $new = $reader === null || $ids === [] ? collect() : $this->newItems($reader)
            ->whereIn('content_items.product_id', $ids)
            ->selectRaw('content_items.product_id, count(*) as items')
            ->groupBy('content_items.product_id')
            ->toBase()
            ->pluck('items', 'product_id');

        $products->each(fn (Product $product) => $product
            ->setAttribute('latest_release_title', $titles[$product->id] ?? '')
            ->setAttribute('latest_release_at', CarbonImmutable::parse((string) $product->getAttribute('latest_release_at')))
            ->setAttribute('content_counts', $counts[$product->id] ?? [])
            ->setAttribute('new_count', (int) ($new[$product->id] ?? 0)));
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array<string, int>> by Product, then by content group
     */
    protected function counts(array $productIds): array
    {
        return $this->live()
            ->whereIn('product_id', $productIds)
            ->selectRaw('product_id, type, count(*) as items')
            ->groupBy('product_id', 'type')
            ->get()
            ->groupBy('product_id')
            ->map(fn (Collection $types) => ContentCounts::byGroup($types->pluck('items', 'type')))
            ->all();
    }

    /**
     * What each Product's newest release is called.
     *
     * @param  list<int>  $productIds
     * @return array<int, string>
     */
    protected function latestTitles(array $productIds): array
    {
        $latest = ContentRelease::query()->live()
            ->whereIn('product_id', $productIds)
            ->selectRaw('distinct on (product_id) id, product_id, legacy_title')
            ->orderBy('product_id')->orderByDesc('published_at')->orderByDesc('id')
            ->toBase()
            ->get();

        $types = $this->live()
            ->whereIn('content_release_id', $latest->whereNull('legacy_title')->pluck('id'))
            ->selectRaw('content_release_id, type, count(*) as items')
            ->groupBy('content_release_id', 'type')
            ->get()
            ->groupBy('content_release_id');

        return $latest->mapWithKeys(fn (object $release) => [
            $release->product_id => ContentPresenter::releaseTitle(
                $release->legacy_title,
                ContentCounts::byGroup(($types[$release->id] ?? collect())->pluck('items', 'type')),
            ),
        ])->all();
    }

    /** What is out, straight from its index. */
    protected function live(): QueryBuilder
    {
        return DB::table('content_items')->where('status', ContentStatus::Published->value)->whereNull('deleted_at');
    }

    /**
     * What this person has not seen of what came out since they joined, or since
     * they last marked everything as read. Content of before D92 is never new.
     *
     * @return Builder<ContentItem>
     */
    protected function newItems(User $reader): Builder
    {
        $allRead = DB::table('content_readers')->where('user_id', $reader->id)->value('all_read_at');
        $since = collect([$reader->created_at, $allRead === null ? null : CarbonImmutable::parse((string) $allRead)])->filter()->max();

        return ContentItem::query()->live()
            ->when($since !== null, fn (Builder $query) => $query->where('content_items.published_at', '>', $since))
            ->whereExists(fn (QueryBuilder $releases) => $releases->selectRaw('1')->from('content_releases')
                ->whereColumn('content_releases.id', 'content_items.content_release_id')
                ->where('content_releases.source', ContentRelease::SOURCE_UPLOAD))
            ->whereNotExists(fn (QueryBuilder $views) => $views->selectRaw('1')->from('content_views')
                ->whereColumn('content_views.content_item_id', 'content_items.id')
                ->where('content_views.user_id', $reader->id));
    }
}
