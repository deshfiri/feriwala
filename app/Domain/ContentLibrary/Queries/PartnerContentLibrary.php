<?php

namespace App\Domain\ContentLibrary\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductContent;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\ContentLibrary\ContentBlocks;
use App\Domain\ContentLibrary\Models\ContentLibraryItem;
use App\Domain\Storage\ManagedStorage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Content Library as a Partner reads it (D90): every Product the account
 * may use that has content, the most recently released first, and one Product's
 * releases, newest first.
 *
 * Content reaches a Product two ways, a Content Library item released to it and
 * an update published on the Product itself. A Partner reads both as one list.
 * Which Products those are is {@see ProductEligibility}'s answer, the same as on
 * Browse Products, so content never shows a Product its account may not see.
 */
class PartnerContentLibrary
{
    public function __construct(
        protected ProductEligibility $eligibility,
        protected ContentBlocks $blocks,
        protected ManagedStorage $storage,
    ) {}

    /**
     * Each Product carries its newest release as `latest_release_title` and
     * `latest_release_at`, and how many it has as `releases_count`.
     *
     * @return LengthAwarePaginator<int, Product>
     */
    public function products(BusinessAccount $account, string $search, int $perPage): LengthAwarePaginator
    {
        $pattern = '%'.addcslashes($search, '%_\\').'%';

        $released = DB::query()
            ->fromSub($this->releases(), 'releases')
            ->select('product_id')
            ->selectRaw('max(published_at) as latest_release_at')
            ->selectRaw('count(*) as releases_count')
            ->groupBy('product_id');

        $products = $this->eligibility->usableQuery($account)
            ->joinSub($released, 'released', 'released.product_id', '=', 'products.id')
            ->select(['products.*', 'released.latest_release_at', 'released.releases_count'])
            ->with([
                'category:id,name',
                'media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE),
            ])
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->where('products.name', 'ilike', $pattern)->orWhere('products.sku', 'ilike', $pattern),
            ))
            ->orderByDesc('released.latest_release_at')
            ->orderByDesc('products.id')
            ->paginate($perPage)
            ->withQueryString();

        $titles = $this->latestTitles($products->getCollection()->pluck('id'));

        $products->getCollection()->each(fn (Product $product) => $product
            ->setAttribute('latest_release_title', $titles[$product->id] ?? '')
            ->setAttribute('latest_release_at', CarbonImmutable::parse((string) $product->getAttribute('latest_release_at'))));

        return $products;
    }

    /**
     * The title of each Product's newest release, by Product id.
     *
     * @param  Collection<int, int>  $productIds
     * @return array<int, string>
     */
    protected function latestTitles(Collection $productIds): array
    {
        return DB::query()
            ->fromSub($this->releases(), 'releases')
            ->whereIn('product_id', $productIds)
            ->selectRaw('distinct on (product_id) product_id, title')
            ->orderBy('product_id')
            ->orderByDesc('published_at')
            ->pluck('title', 'product_id')
            ->all();
    }

    /** One Product with content, or null when there is none this account may read. */
    public function product(BusinessAccount $account, string $slug): ?Product
    {
        return $this->eligibility->usableQuery($account)
            ->where('slug', $slug)
            ->where(fn (Builder $query) => $query->whereHas('libraryContent')->orWhereHas('contents'))
            ->with([
                'category:id,name',
                'media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE),
                'libraryContent',
                'contents.attachment',
            ])
            ->first();
    }

    /**
     * Everything released for a Product, newest first, all in the block shape
     * the page already renders.
     *
     * @return list<array{id: string, title: string, published_at: string, blocks: list<array<string, mixed>>}>
     */
    public function releasesOf(Product $product): array
    {
        $library = $product->libraryContent->toBase()->map(fn (ContentLibraryItem $item) => [
            'id' => $item->public_id,
            'title' => $item->title,
            'published_at' => $item->published_at,
            'blocks' => $this->blocks->present($item->blocks),
        ]);

        $updates = $product->contents->toBase()->map(fn (ProductContent $update) => [
            'id' => $update->public_id,
            'title' => $update->title,
            'published_at' => $update->published_at,
            'blocks' => $this->updateBlocks($update),
        ]);

        return array_values($library->concat($updates)
            ->sortByDesc('published_at')
            ->map(fn (array $release) => [
                ...$release,
                'published_at' => $release['published_at']->toIso8601String(),
            ])
            ->all());
    }

    /**
     * A Product's own update, its words and its one attachment, as blocks.
     *
     * @return list<array<string, mixed>>
     */
    protected function updateBlocks(ProductContent $update): array
    {
        $blocks = filled($update->body) ? [['type' => 'text', 'text' => (string) $update->body]] : [];

        $url = $update->attachment === null ? null : $this->storage->url($update->attachment);

        if ($update->attachment !== null && $url !== null) {
            $blocks[] = str_starts_with($update->attachment->mime_type, 'image/')
                ? ['type' => 'image', 'url' => $url, 'alt' => null, 'caption' => null]
                : ['type' => 'link', 'url' => $url, 'label' => (string) __('catalog.content.post_file'), 'description' => null];
        }

        return $blocks;
    }

    /** Every release of both kinds: the Product, its title and when. */
    protected function releases(): QueryBuilder
    {
        return DB::table('content_library_items')
            ->join('content_library_item_product', 'content_library_item_product.content_library_item_id', '=', 'content_library_items.id')
            ->whereNull('content_library_items.deleted_at')
            ->select(['content_library_item_product.product_id', 'content_library_items.title', 'content_library_items.published_at'])
            ->unionAll(DB::table('product_contents')->select(['product_id', 'title', 'published_at']));
    }
}
