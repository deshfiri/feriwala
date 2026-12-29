<?php

namespace App\Domain\Website\Actions;

use App\Domain\Catalog\Models\Category;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Domain\Website\Queries\WebsiteCategories;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Bringing a storefront's copy of its catalogue up to date
 * (contract §7, §17.2, P5-22, P5-25).
 *
 * Two of §17.2's four modes live here:
 *
 *   - **Scheduled** — {@see sweep()} runs on the scheduler and catches what no
 *     partner action announced: Banij changing a product centrally, or a
 *     selection whose last event never went out. A product whose catalogue
 *     record changed after the shop last synchronised is announced again.
 *   - **Manual** — {@see handle()} with `$everything`, pressed by a person who
 *     wants the storefront told about every published product and its
 *     categories now.
 *
 * Real-time is the partner's own actions announcing themselves as they happen;
 * a person retrying a failed delivery is the fourth.
 */
class SyncWebsiteCatalogue
{
    public function __construct(
        protected SyncWebsiteProduct $product,
        protected PublishWebsiteEvent $publish,
        protected WebsiteCategories $shown,
    ) {}

    /**
     * @return int the number of products announced
     */
    public function handle(Website $website, bool $everything = false, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $announced = 0;

        WebsiteProduct::query()
            ->where('website_id', $website->id)
            ->where('status', WebsiteProductStatus::Published->value)
            ->with(['website', 'product'])
            ->when(! $everything, fn (Builder $query) => $query
                ->where(fn (Builder $inner) => $inner
                    ->where('sync_status', WebsiteSyncStatus::Pending->value)
                    ->orWhereNull('last_synced_at')
                    ->orWhereHas('product', fn (Builder $product) => $product
                        ->whereColumn('products.updated_at', '>', 'website_products.last_synced_at')))
                // A delivery already on its way is left to finish: announcing
                // again every sweep while a storefront is down would stack a
                // new retry schedule per product every fifteen minutes. A
                // failed one waits for a person (P5-26).
                ->whereNotExists(fn (QueryBuilder $delivery) => $delivery
                    ->selectRaw('1')
                    ->from('webhook_deliveries')
                    ->where('webhook_deliveries.subject_type', 'website_product')
                    ->whereColumn('webhook_deliveries.subject_id', 'website_products.id')
                    ->whereIn('webhook_deliveries.state', [
                        WebhookDeliveryState::Pending->value,
                        WebhookDeliveryState::Retrying->value,
                    ])))
            ->chunkById(100, function (Collection $selections) use (&$announced) {
                foreach ($selections as $selection) {
                    if ($this->product->handle($selection, WebhookEvent::ProductUpdated) !== null) {
                        $announced++;
                    }
                }
            });

        $announced += $this->withdrawn($website);

        if ($everything || $this->categoriesChanged($website)) {
            $this->categories($website);
        }

        return $announced;
    }

    /**
     * Products taken off sale that the storefront has not yet been told about,
     * announced as unpublished so it stops showing its copy. A product taken
     * off by something other than the partner's own click — a data correction —
     * is marked pending and reaches the storefront here.
     *
     * One deleted from the website is announced like any other, unless the
     * product was chosen again and is back on sale: the storefront is not told
     * that something it sells has gone.
     *
     * @return int the number of products announced
     */
    protected function withdrawn(Website $website): int
    {
        $announced = 0;

        WebsiteProduct::withTrashed()
            ->where('website_id', $website->id)
            ->where('status', WebsiteProductStatus::Unpublished->value)
            ->where('sync_status', WebsiteSyncStatus::Pending->value)
            ->whereNotExists(fn (QueryBuilder $again) => $again
                ->selectRaw('1')
                ->from('website_products as chosen_again')
                ->whereColumn('chosen_again.website_id', 'website_products.website_id')
                ->whereColumn('chosen_again.product_id', 'website_products.product_id')
                ->where('chosen_again.status', WebsiteProductStatus::Published->value)
                ->whereNull('chosen_again.deleted_at'))
            ->whereNotExists(fn (QueryBuilder $delivery) => $delivery
                ->selectRaw('1')
                ->from('webhook_deliveries')
                ->where('webhook_deliveries.subject_type', 'website_product')
                ->whereColumn('webhook_deliveries.subject_id', 'website_products.id')
                ->whereIn('webhook_deliveries.state', [
                    WebhookDeliveryState::Pending->value,
                    WebhookDeliveryState::Retrying->value,
                ]))
            ->with(['website', 'product'])
            ->chunkById(100, function (Collection $selections) use (&$announced) {
                foreach ($selections as $selection) {
                    if ($this->product->handle($selection, WebhookEvent::ProductUnpublished) !== null) {
                        $announced++;
                    }
                }
            });

        return $announced;
    }

    /**
     * Every website with somewhere to be told, on the scheduler.
     */
    public function sweep(): int
    {
        $announced = 0;

        Website::query()
            ->ofOpenAccounts()
            ->whereIn('id', WebsiteWebhookEndpoint::query()->where('is_active', true)->select('website_id'))
            ->chunkById(50, function (Collection $websites) use (&$announced) {
                foreach ($websites as $website) {
                    if ($website->status->acceptsSync()) {
                        $announced += $this->handle($website);
                    }
                }
            });

        return $announced;
    }

    /**
     * Whether Banij has renamed, rearranged, hidden or redecorated a category
     * of something on sale here since the storefront was last told. Products
     * coming and going announce themselves.
     */
    protected function categoriesChanged(Website $website): bool
    {
        $told = DB::table('webhook_deliveries')
            ->where('website_id', $website->id)
            ->where('event_type', WebhookEvent::CategoryUpdated->value)
            ->max('created_at') ?? $website->created_at;

        $sold = WebsiteProduct::query()
            ->where('website_products.website_id', $website->id)
            ->where('website_products.status', WebsiteProductStatus::Published->value)
            ->join('products', 'products.id', '=', 'website_products.product_id')
            ->select('products.category_id');

        return Category::query()
            ->where('updated_at', '>', $told)
            ->where(fn (Builder $query) => $query
                ->whereIn('id', clone $sold)
                ->orWhereIn('id', Category::query()->whereIn('id', clone $sold)->whereNotNull('parent_id')->select('parent_id')))
            ->exists();
    }

    /**
     * The shop's categories changed (contract §7.1 `category.updated`).
     */
    public function categories(Website $website): void
    {
        $this->publish->handle(
            $website,
            WebhookEvent::CategoryUpdated,
            [
                'categories' => $this->shown->shown($website)
                    ->orderBy('position')
                    ->get()
                    ->map(fn (Category $category) => [
                        'id' => $category->public_id,
                        'slug' => $category->slug,
                        'is_active' => true,
                        'updated_at' => $category->updated_at?->toIso8601String(),
                    ])
                    ->all(),
            ],
            'website',
            $website->id,
        );
    }
}
