<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Catalog\Models\ProductContent;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\Models\ProductPriceTier;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\ProductDescription;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Catalog\PurchasedProducts;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\ContentLibrary\ContentBlocks;
use App\Domain\ContentLibrary\Models\ContentLibraryItem;
use App\Domain\Inventory\Queries\PartnerStockSummary;
use App\Domain\Inventory\Queries\StockAvailability;
use App\Domain\Inventory\StockEnforcement;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\WebsiteImageStore;
use App\Http\Controllers\Controller;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The central catalogue, from a business account's side (§10, §12, §13).
 *
 * **Read-only, and one screen per channel.** A partner never writes a product
 * (§12), and dropshipping and wholesale are browsed on separate routes through
 * separate queries: each asks {@see ProductEligibility} for that channel, so a
 * product switched on only for wholesale is not on the dropshipping screen and
 * cannot be opened there by typing its address.
 *
 * What each channel shows differs on purpose. Wholesale shows what the account
 * pays — the wholesale price and quantity tiers. Dropshipping shows what the
 * partner is guided to sell at. **Neither ever shows the base cost**, and neither
 * shows the other channel's prices: a dropshipping partner has no use for the
 * wholesale figure, and the storefront contract (§5.1) keeps it from partners'
 * customers for the same reason.
 *
 * A product the account may not see is a 404, not a 403. A refusal would confirm
 * that the product exists, which is itself something the account was not
 * eligible to learn.
 */
class CatalogController extends Controller
{
    use ResolvesBusinessAccount;

    public const PER_PAGE = 24;

    /**
     * Full rows at every width (owner, 2026-12-19): five to a row on a large
     * screen take 25, and two, three or four to a row take 24. The browser
     * says which in a cookie (or the address), so the first page fits too.
     */
    public const WIDE_PER_PAGE = 25;

    public const PER_PAGE_COOKIE = 'catalog_per_page';

    /** @var array<int, string> */
    public const STOCK_FILTERS = ['in_stock', 'out_of_stock'];

    public function __construct(
        protected ProductEligibility $eligibility,
        protected PurchasedProducts $purchased,
        protected PartnerStockSummary $ownership,
        protected ProductMediaStore $media,
        protected WholesalePriceResolver $prices,
        protected StockAvailability $stock,
        protected ManagedStorage $storage,
        protected StockEnforcement $enforcement,
    ) {}

    public function wholesale(Request $request): Response
    {
        return $this->browse($request, SalesChannel::Wholesale);
    }

    public function dropshipping(Request $request): Response
    {
        return $this->browse($request, SalesChannel::Dropshipping);
    }

    /**
     * My Products: what this account has bought, with the way to buy it again.
     */
    public function mine(Request $request): Response
    {
        return $this->products($request);
    }

    /**
     * One Products workspace for the account: every product it may use, once,
     * with the ways it may use it (wholesale purchase, Partner Selling).
     *
     * A read model over the same eligibility rules the two channel screens use
     * ({@see ProductEligibility::query()}); a product on both channels is a
     * single card that says so. Prices are the server's own figures.
     */
    public function products(Request $request): Response
    {
        $account = $this->businessAccountFor($request);

        $channels = array_values(array_filter(
            [SalesChannel::Wholesale, SalesChannel::Dropshipping],
            fn (SalesChannel $channel) => $this->eligibility->allowsChannel($account, $channel),
        ));
        $wholesaleAllowed = in_array(SalesChannel::Wholesale, $channels, true);

        $search = trim($request->string('search')->toString());
        $pattern = '%'.addcslashes($search, '%_\\').'%';

        $category = $request->filled('category')
            ? Category::query()->with('children')->where('public_id', $request->string('category')->toString())->first()
            : null;
        $brand = $request->filled('brand')
            ? Brand::query()->where('public_id', $request->string('brand')->toString())->first()
            : null;

        $stock = $wholesaleAllowed && in_array($request->string('stock')->toString(), self::STOCK_FILTERS, true)
            ? $request->string('stock')->toString()
            : null;
        $priceMin = $wholesaleAllowed ? $this->priceFilter($request, 'price_min') : null;
        $priceMax = $wholesaleAllowed ? $this->priceFilter($request, 'price_max') : null;

        $query = $this->eligibility->query($account)
            ->where(function (Builder $inner) use ($channels) {
                foreach ($channels as $channel) {
                    $inner->orWhere($channel->column(), $channel->enabled());
                }
            });

        if ($channels === []) {
            $query->whereRaw('1 = 0');
        }

        // "My Products": only what this account has bought and still has units of.
        $mine = $request->routeIs('catalog.mine') || $request->string('scope')->toString() === 'mine';

        if ($mine) {
            $this->purchased->onlyStillHeld($query, $account);
        }

        if ($stock !== null) {
            $query = $this->stock->whereProductStock($query, $account, $stock === 'in_stock');
        }

        $products = $query
            ->with([
                'category:id,name',
                'brand:id,name',
                'media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE),
            ])
            ->withExists('priceTiers')
            ->withCount('variants')
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->where('name', 'ilike', $pattern)->orWhere('sku', 'ilike', $pattern),
            ))
            ->when($category !== null, fn (Builder $query) => $query->whereIn('category_id', $category?->descendantIds() ?? []))
            ->when($brand !== null, fn (Builder $query) => $query->where('brand_id', $brand?->id))
            ->when($priceMin !== null, fn (Builder $query) => $query->where('wholesale_price', '>=', $priceMin))
            ->when($priceMax !== null, fn (Builder $query) => $query->where('wholesale_price', '<=', $priceMax))
            ->orderByDesc('is_featured')
            ->orderByDesc('featured_at')
            // Newest first: a product added today is the first one a Partner sees.
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        $stockStates = $wholesaleAllowed ? $this->stockStates($products->getCollection(), $account) : [];

        $bought = $this->purchased->among($account, $products->getCollection()->pluck('id'));

        // My Products also says how many of each the account owns and where it is
        // on sale (D34); the full catalogue has no such thing to say.
        $owned = $mine ? $this->ownership->forProducts($account, $products->getCollection()->pluck('id')) : [];

        $products->through(fn (Product $product) => $this->unifiedCard(
            $product,
            $channels,
            $stockStates[$product->id] ?? null,
            isset($bought[$product->id]),
            $owned[$product->id] ?? null,
        ));

        return Inertia::render('catalog/products', [
            'facility_allowed' => $channels !== [],
            'products' => $products,
            'filters' => [
                'search' => $search,
                'category' => $category?->public_id,
                'brand' => $brand?->public_id,
                'stock' => $stock,
                'price_min' => $priceMin,
                'price_max' => $priceMax,
                'scope' => $mine ? 'mine' : 'all',
            ],
            'can' => [
                'wholesale' => $wholesaleAllowed,
                'filter_wholesale' => $wholesaleAllowed,
            ],
            'options' => [
                'categories' => Category::query()
                    ->with('parent')
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get()
                    ->filter(fn (Category $option) => $option->isAvailable())
                    ->map(fn (Category $option) => [
                        'value' => $option->public_id,
                        'label' => $option->parent === null ? $option->name : $option->parent->name.' › '.$option->name,
                    ])
                    ->values()
                    ->all(),
                'brands' => Brand::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['public_id', 'name'])
                    ->map(fn (Brand $option) => ['value' => $option->public_id, 'label' => $option->name])
                    ->all(),
            ],
        ]);
    }

    /**
     * @param  array<int, SalesChannel>  $channels  the channels this account may use
     * @param  array<string, mixed>|null  $ownership  what the account owns of it, in My Products only
     * @return array<string, mixed>
     */
    protected function unifiedCard(Product $product, array $channels, ?bool $inStock, bool $purchased = false, ?array $ownership = null): array
    {
        $image = $product->media->first();

        $wholesale = in_array(SalesChannel::Wholesale, $channels, true) && $product->sellsThrough(SalesChannel::Wholesale);
        $partnerSelling = in_array(SalesChannel::Dropshipping, $channels, true) && $product->sellsThrough(SalesChannel::Dropshipping);

        return [
            'slug' => $product->slug,
            'name' => $product->name,
            'bpc' => $product->sku,
            'sku' => $product->sku,
            'category' => $product->category->name,
            'brand' => $product->brand?->name,
            'is_featured' => $product->is_featured,
            // Bought before: reordering belongs to My Products, not this list.
            'purchased' => $purchased,
            'ownership' => $ownership,
            'variant_count' => (int) $product->variants_count,
            'package_scope' => $product->package_scope->value,
            'image' => $image === null ? null : [
                'url' => $this->media->url($image->path),
                'alt' => $image->alt_text,
            ],
            'modes' => ['wholesale' => $wholesale, 'partner_selling' => $partnerSelling],
            'wholesale' => $wholesale ? [
                'price' => $product->wholesale_price->jsonSerialize(),
                'min_order_quantity' => $product->min_order_quantity,
                'max_order_quantity' => $product->max_order_quantity,
                'in_stock' => $inStock ?? false,
                'tiers' => $this->quantityPricing($product, null),
            ] : null,
            'partner_selling' => $partnerSelling ? $this->sellingGuidance($product) : null,
        ];
    }

    /**
     * One product with everything this account may know about it, across both
     * ways of using it: the same detail the two channel screens show, merged.
     */
    public function product(Request $request, string $product): Response
    {
        return $this->show($request, null, $product);
    }

    public function showWholesale(Request $request, string $product): Response
    {
        return $this->show($request, SalesChannel::Wholesale, $product);
    }

    public function showDropshipping(Request $request, string $product): Response
    {
        return $this->show($request, SalesChannel::Dropshipping, $product);
    }

    protected function browse(Request $request, SalesChannel $channel): Response
    {
        $account = $this->businessAccountFor($request);

        $search = trim($request->string('search')->toString());
        $pattern = '%'.addcslashes($search, '%_\\').'%';

        $category = $request->filled('category')
            ? Category::query()->with('children')->where('public_id', $request->string('category')->toString())->first()
            : null;

        $brand = $request->filled('brand')
            ? Brand::query()->where('public_id', $request->string('brand')->toString())->first()
            : null;

        // Stock and price are wholesale filters (§13): a dropshipping partner does
        // not buy the stock and is not charged the wholesale price.
        $wholesale = $channel === SalesChannel::Wholesale;
        $stock = $wholesale && in_array($request->string('stock')->toString(), self::STOCK_FILTERS, true)
            ? $request->string('stock')->toString()
            : null;
        $priceMin = $wholesale ? $this->priceFilter($request, 'price_min') : null;
        $priceMax = $wholesale ? $this->priceFilter($request, 'price_max') : null;

        $query = $this->eligibility->query($account, $channel);

        if ($stock !== null) {
            $query = $this->stock->whereProductStock($query, $account, $stock === 'in_stock');
        }

        $products = $query
            ->with([
                'category:id,name',
                'brand:id,name',
                'media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE),
            ])
            ->withExists('priceTiers')
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->where('name', 'ilike', $pattern)->orWhere('sku', 'ilike', $pattern),
            ))
            // A parent category means its subcategories too — that is what a
            // buyer means by choosing it.
            ->when($category !== null, fn (Builder $query) => $query->whereIn('category_id', $category?->descendantIds() ?? []))
            ->when($brand !== null, fn (Builder $query) => $query->where('brand_id', $brand?->id))
            // The product's own wholesale price, the figure the card shows.
            ->when($priceMin !== null, fn (Builder $query) => $query->where('wholesale_price', '>=', $priceMin))
            ->when($priceMax !== null, fn (Builder $query) => $query->where('wholesale_price', '<=', $priceMax))
            // Featured first (§11.1), newest featured first among them.
            ->orderByDesc('is_featured')
            ->orderByDesc('featured_at')
            // Newest first: a product added today is the first one a Partner sees.
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        $stockStates = $wholesale ? $this->stockStates($products->getCollection(), $account) : [];

        $products->through(fn (Product $product) => $this->card($product, $channel, $stockStates[$product->id] ?? null));

        return Inertia::render('catalog/browse', [
            'channel' => $channel->value,
            'facility_allowed' => $this->eligibility->allowsChannel($account, $channel),
            'products' => $products,
            'filters' => [
                'search' => $search,
                'category' => $category?->public_id,
                'brand' => $brand?->public_id,
                'stock' => $stock,
                'price_min' => $priceMin,
                'price_max' => $priceMax,
            ],
            'options' => [
                'categories' => Category::query()
                    ->with('parent')
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get()
                    ->filter(fn (Category $option) => $option->isAvailable())
                    ->map(fn (Category $option) => [
                        'value' => $option->public_id,
                        'label' => $option->parent === null ? $option->name : $option->parent->name.' › '.$option->name,
                    ])
                    ->values()
                    ->all(),
                'brands' => Brand::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['public_id', 'name'])
                    ->map(fn (Brand $option) => ['value' => $option->public_id, 'label' => $option->name])
                    ->all(),
            ],
        ]);
    }

    /**
     * The channels this account's package lets it use.
     *
     * @return array<int, SalesChannel>
     */
    protected function usableChannels(BusinessAccount $account): array
    {
        return array_values(array_filter(
            [SalesChannel::Wholesale, SalesChannel::Dropshipping],
            fn (SalesChannel $channel) => $this->eligibility->allowsChannel($account, $channel),
        ));
    }

    /**
     * What the account may see: one channel's products, or — with no channel —
     * every product on any channel its package includes.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Product>
     */
    protected function visibleQuery(BusinessAccount $account, ?SalesChannel $channel): \Illuminate\Database\Eloquent\Builder
    {
        if ($channel !== null) {
            return $this->eligibility->query($account, $channel);
        }

        $channels = $this->usableChannels($account);

        return $this->eligibility->query($account)
            ->where(function (Builder $inner) use ($channels) {
                foreach ($channels as $usable) {
                    $inner->orWhere($usable->column(), $usable->enabled());
                }
            })
            ->when($channels === [], fn (Builder $query) => $query->whereRaw('1 = 0'));
    }

    protected function show(Request $request, ?SalesChannel $channel, string $slug): Response
    {
        $account = $this->businessAccountFor($request);
        $channels = $this->usableChannels($account);

        /** @var Product|null $product */
        $product = $this->visibleQuery($account, $channel)
            ->where('slug', $slug)
            ->with(['category.parent', 'brand', 'media', 'variants.values.attribute', 'variants.product'])
            ->with(['contents' => fn ($query) => $query->with('attachment')])
            ->with('libraryContent')
            ->first();

        abort_if($product === null, 404);

        // The ways this product can be used by this account: a single channel
        // screen is that channel only; the unified page is each that applies.
        $wholesale = $channel === null
            ? in_array(SalesChannel::Wholesale, $channels, true) && $product->sellsThrough(SalesChannel::Wholesale)
            : $channel === SalesChannel::Wholesale;
        $partnerSelling = $channel === null
            ? in_array(SalesChannel::Dropshipping, $channels, true) && $product->sellsThrough(SalesChannel::Dropshipping)
            : $channel === SalesChannel::Dropshipping;
        $available = $wholesale ? $this->orderableUnits($product, $account) : [];

        $detail = [
            'bpc' => $product->sku,
            'package_scope' => $product->package_scope->value,
            'slug' => $product->slug,
            'name' => $product->name,
            'sku' => $product->sku,
            'short_description' => $product->short_description,
            // Cleaned again on the way out, whatever the row holds.
            'description_html' => ProductDescription::html($product->description),
            'category' => $product->category->parent === null
                ? $product->category->name
                : $product->category->parent->name.' › '.$product->category->name,
            'brand' => $product->brand?->name,
            'media' => $product->media
                ->map(fn (ProductMedia $item) => [
                    'type' => $item->type,
                    'url' => $this->media->url($item->path),
                    'alt' => $item->alt_text,
                ])
                ->all(),
            'variants' => $product->variants
                ->where('is_active', true)
                ->map(fn (ProductVariant $variant) => [
                    'label' => $variant->values
                        ->sortBy(fn (ProductAttributeValue $value) => $value->attribute->sort_order)
                        ->pluck('value')
                        ->implode(' / '),
                    'sku' => $variant->sku,
                    ...($wholesale
                        ? [
                            'wholesale_price' => $variant->effectiveWholesalePrice()->jsonSerialize(),
                            'in_stock' => ($available[$variant->sku] ?? 0) > 0,
                            'available' => $available[$variant->sku] ?? 0,
                            'quantity_pricing' => $this->quantityPricing($product, $variant),
                        ]
                        : []),
                ])
                ->values()
                ->all(),
        ];

        if ($wholesale) {
            $hasVariants = $product->variants->isNotEmpty();

            $detail += [
                'wholesale_price' => $product->wholesale_price->jsonSerialize(),
                'min_order_quantity' => $product->min_order_quantity,
                'max_order_quantity' => $product->max_order_quantity,

                // Resolved by the server at each band's starting quantity, so
                // a band the base price has since undercut shows what is
                // actually charged.
                'quantity_pricing' => $this->quantityPricing($product, null),

                // What this account can order now (P4-2): the product itself, or
                // any of its active variations — each variation carries its own.
                'in_stock' => collect($available)->contains(fn (int $units) => $units > 0),
                'available' => $hasVariants ? null : ($available[$product->sku] ?? 0),
            ];

            // A Non-Conditional account declares a resale/COD amount per line
            // (D-new), bounded by the same guidance a dropshipping partner
            // already sees — so it is surfaced here too, not computed from it.
            if ($channel !== null || $partnerSelling) {
                $detail += $this->sellingGuidance($product);
            }
        } else {
            $detail += $this->sellingGuidance($product);
        }

        /*
         * Related products the account may itself see on this channel — the
         * same eligibility query, restricted to this product's recommendations,
         * so a recommendation never leaks a product the account could not open.
         */
        $relatedIds = $product->relatedProducts()->pluck('products.id')->all();
        $positions = array_flip($relatedIds);

        /** @var Collection<int, Product> $relatedProducts */
        $relatedProducts = $relatedIds === []
            ? collect()
            : $this->visibleQuery($account, $channel)
                ->whereIn('id', $relatedIds)
                ->with(['category:id,name', 'brand:id,name', 'media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE)])
                ->withExists('priceTiers')
                ->get()
                ->sortBy(fn (Product $related) => $positions[$related->id] ?? PHP_INT_MAX)
                ->values();

        $relatedStock = in_array(SalesChannel::Wholesale, $channels, true) ? $this->stockStates($relatedProducts, $account) : [];

        $related = $relatedProducts
            ->map(fn (Product $related) => $this->unifiedCard($related->loadCount('variants'), $channels, $relatedStock[$related->id] ?? null))
            ->all();

        return Inertia::render('catalog/show', [
            'channel' => $channel === null ? 'all' : $channel->value,
            'modes' => ['wholesale' => $wholesale, 'partner_selling' => $partnerSelling],
            'product' => $detail,
            'related' => $related,
            'stock_enforced' => $this->enforcement->enforced(),

            /*
             * The storefronts this product could be sold on (§15, P5-1, P5-2).
             *
             * Dropshipping only, because a website sells dropshipped goods;
             * and only the shops that are still open, each saying whether it
             * already sells this. Selecting is a separate, checked act — this
             * is what makes the door reachable from where a partner is already
             * standing.
             */
            'purchased' => $this->purchased->has($account, $product),

            // A Non-Conditional account publishes without having bought it.
            'can_publish' => $canPublish = $this->purchased->maySell($account, $product),
            'websites' => $partnerSelling && $canPublish
                ? $this->websitesFor($account, $product)
                : [],

            // What the selection endpoint is told. The product's public
            // identifier, never its key (§34.2).
            'product_id' => $product->public_id,

            // Updates published for this product, newest first (new feature).
            // Inherits this route's own `business.activated` gate — nothing
            // here decides who may see it beyond already being on this page.
            'content' => $product->contents
                ->map(fn (ProductContent $content) => [
                    'id' => $content->public_id,
                    'title' => $content->title,
                    'body' => $content->body,
                    'published_at' => $content->published_at->toIso8601String(),
                    'attachment' => $content->attachment === null ? null : [
                        'url' => $this->storage->url($content->attachment),
                        'mime_type' => $content->attachment->mime_type,
                        'is_image' => str_starts_with($content->attachment->mime_type, 'image/'),
                    ],
                ])
                ->all(),

            // Content Library items released to this product, newest first.
            // Structured blocks the page renders itself, never HTML; removed
            // items are soft-deleted and so never reach here.
            'library_content' => $product->libraryContent
                ->map(fn (ContentLibraryItem $item) => [
                    'id' => $item->public_id,
                    'title' => $item->title,
                    'published_at' => $item->published_at->toIso8601String(),
                    'blocks' => app(ContentBlocks::class)->present($item->blocks),
                ])
                ->all(),
        ]);
    }

    /**
     * This account's open storefronts, and whether each already sells it.
     *
     * @return array<int, array{id: string, name: string, selected: bool}>
     */
    protected function websitesFor(BusinessAccount $account, Product $product): array
    {
        $websites = Website::query()
            ->forAccount($account)
            ->open()
            ->orderBy('name')
            ->get(['id', 'public_id', 'name', 'logo_path']);

        if ($websites->isEmpty()) {
            return [];
        }

        $selected = WebsiteProduct::query()
            ->whereIn('website_id', $websites->pluck('id'))
            ->where('product_id', $product->id)
            ->pluck('website_id')
            ->all();

        return $websites
            ->map(fn (Website $website) => [
                'id' => $website->public_id,
                'name' => $website->name,
                // The shop's own logo, shown in place of an icon; null without one.
                'logo' => app(WebsiteImageStore::class)->url($website->logo_path),
                'selected' => in_array($website->id, $selected, true),
            ])
            ->values()
            ->all();
    }

    /**
     * How many of each stockable unit this account can order, keyed by SKU
     * (P4-2): the product itself when it has no variations, otherwise its active
     * variations. Read through {@see StockAvailability}, so the figure is stock in
     * active warehouses plus what is allocated to this account, and nobody
     * else's allocation.
     *
     * @return array<string, int>
     */
    protected function orderableUnits(Product $product, BusinessAccount $account): array
    {
        $units = $product->variants->isEmpty()
            ? [['sku' => $product->sku, 'product_id' => $product->id, 'variant_id' => null]]
            : $product->variants
                ->where('is_active', true)
                ->map(fn (ProductVariant $variant) => ['sku' => $variant->sku, 'product_id' => $product->id, 'variant_id' => $variant->id])
                ->values()
                ->all();

        return array_map(
            fn (array $answer) => $answer['quantity'],
            $this->stock->forUnits($units, $account),
        );
    }

    /**
     * Quantity bands for the product or one variation, each resolved by the
     * server at its starting quantity.
     *
     * @return array<int, array{min_quantity: int, unit_price: array<string, mixed>}>
     */
    protected function quantityPricing(Product $product, ?ProductVariant $variant): array
    {
        return $this->prices->tiersFor($product, $variant)
            ->map(fn (ProductPriceTier $tier) => [
                'min_quantity' => $tier->min_quantity,
                'unit_price' => $this->prices->unitPrice($product, $variant, $tier->min_quantity)->jsonSerialize(),
            ])
            ->values()
            ->all();
    }

    /**
     * A wholesale price bound typed in Taka, as an exact decimal string — or
     * null when it is missing or not a sensible amount, so a mistyped bound
     * narrows nothing.
     */
    protected function priceFilter(Request $request, string $key): ?string
    {
        $value = trim($request->string($key)->toString());

        if ($value === '' || ! preg_match('/^\d{1,9}(\.\d{1,2})?$/', $value)) {
            return null;
        }

        return Money::fromDecimal($value, Currency::BDT)->toDecimal();
    }

    /**
     * Whether each product has stock this account can order, keyed by product id
     * (P4-1). Read through {@see StockAvailability}, the only place availability
     * is worked out: the product itself when it has no variations, otherwise its
     * active variations, counting this account's own allocation and nobody
     * else's. Only the yes-or-no leaves here — never a quantity, a warehouse or an
     * allocation.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, bool>
     */
    protected function stockStates(Collection $products, BusinessAccount $account): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $variants = ProductVariant::query()
            ->whereIn('product_id', $products->pluck('id')->all())
            ->get(['id', 'product_id', 'sku', 'is_active'])
            ->groupBy('product_id');

        $units = [];
        $skusByProduct = [];

        foreach ($products as $product) {
            /** @var Collection<int, ProductVariant> $own */
            $own = $variants->get($product->id, collect());

            $stockable = $own->isEmpty()
                ? [['sku' => $product->sku, 'product_id' => $product->id, 'variant_id' => null]]
                : $own->where('is_active', true)
                    ->map(fn (ProductVariant $variant) => ['sku' => $variant->sku, 'product_id' => $product->id, 'variant_id' => $variant->id])
                    ->values()
                    ->all();

            $skusByProduct[$product->id] = array_column($stockable, 'sku');
            array_push($units, ...$stockable);
        }

        $answers = $this->stock->forUnits($units, $account);
        $states = [];

        foreach ($skusByProduct as $productId => $skus) {
            $states[$productId] = collect($skus)->contains(fn (string $sku) => ($answers[$sku]['quantity'] ?? 0) > 0);
        }

        return $states;
    }

    /**
     * @return array<string, mixed>
     */
    protected function card(Product $product, SalesChannel $channel, ?bool $inStock = null): array
    {
        $image = $product->media->first();

        return [
            'slug' => $product->slug,
            'name' => $product->name,
            'sku' => $product->sku,
            'category' => $product->category->name,
            'brand' => $product->brand?->name,
            'is_featured' => $product->is_featured,
            'image' => $image === null ? null : [
                'url' => $this->media->url($image->path),
                'alt' => $image->alt_text,
            ],
            ...($channel === SalesChannel::Wholesale
                ? [
                    'wholesale_price' => $product->wholesale_price->jsonSerialize(),
                    'min_order_quantity' => $product->min_order_quantity,
                    'has_quantity_pricing' => (bool) $product->price_tiers_exists,
                    'in_stock' => $inStock ?? false,
                ]
                : $this->sellingGuidance($product)),
        ];
    }

    /**
     * What a dropshipping partner is guided to sell at (§15.1).
     *
     * @return array<string, mixed>
     */
    protected function sellingGuidance(Product $product): array
    {
        return [
            'suggested_selling_price' => $product->suggested_selling_price?->jsonSerialize(),
            'minimum_selling_price' => $product->minimum_selling_price?->jsonSerialize(),
            'maximum_selling_price' => $product->maximum_selling_price?->jsonSerialize(),
        ];
    }

    /** The page size the browser asked for, when it is one of the two. */
    protected function perPage(Request $request): int
    {
        $asked = (int) ($request->query('per_page') ?? $request->cookie(self::PER_PAGE_COOKIE) ?? self::PER_PAGE);

        return in_array($asked, [self::PER_PAGE, self::WIDE_PER_PAGE], true) ? $asked : self::PER_PAGE;
    }
}
