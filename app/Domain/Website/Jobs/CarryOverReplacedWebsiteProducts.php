<?php

namespace App\Domain\Website\Jobs;

use App\Domain\Website\Actions\CarryOverWebsiteProducts;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Queries\WebsiteSuccession;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A new website taking the place of a closed one gets what the closed one had
 * on sale (D84), off the request that opened it: from every closed website it
 * follows on from, the last one closed first, so one opened and closed again
 * before it sold anything costs the partner nothing.
 *
 * In parts, one job after another: a shop may have had a thousand products, and
 * a queue worker gives a job a minute. A part with a product that broke is tried
 * again a minute later and finishes what it chose; nothing is added twice.
 */
class CarryOverReplacedWebsiteProducts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Products carried over by one job. */
    public const AT_A_TIME = 50;

    /** How long a part with a product that broke waits before it is tried again. */
    public const RETRY_AFTER_SECONDS = 60;

    public int $tries = 3;

    protected CacheFactory $cache;

    /**
     * @param  int|null  $closedId  the closed website this part carries from; worked out by the first job
     * @param  list<int>|null  $rows  its rows still to carry; worked out by its first part
     */
    public function __construct(
        public readonly int $websiteId,
        public readonly ?int $closedId = null,
        public readonly ?array $rows = null,
    ) {}

    public function handle(CarryOverWebsiteProducts $carry, WebsiteSuccession $succession, CacheFactory $cache): void
    {
        $this->cache = $cache;

        /** @var Website|null $website */
        $website = Website::query()->find($this->websiteId);

        if ($website === null || $website->replaces_website_id === null) {
            return;
        }

        // From the shop it replaced, and on back past any shop nobody chose a
        // product for (one closed before it could be stocked): a shop the
        // partner stocked themselves says what they wanted, and is the last.
        if ($this->closedId === null) {
            foreach ($succession->before($website) as $closed) {
                self::dispatch($website->id, $closed->id);

                if (WebsiteProduct::withTrashed()->where('website_id', $closed->id)->whereNotNull('created_by')->exists()) {
                    break;
                }
            }

            return;
        }

        /** @var Website|null $closed */
        $closed = Website::query()->find($this->closedId);

        if ($closed === null) {
            return;
        }

        /** @var list<int> $rows */
        $rows = $this->rows ?? $carry->onSaleAt($closed)->pluck('id')->values()->all();

        if ($rows === []) {
            return;
        }

        // The rest is queued before this part's work, once whatever happens to
        // it: a part that dies and is tried again must not lose the others.
        $left = array_slice($rows, self::AT_A_TIME);

        if ($left !== [] && $this->cache->store()->add('website-carry-over:'.$website->id.':'.$closed->id.':'.$left[0], true, now()->addDay())) {
            self::dispatch($website->id, $closed->id, $left);
        }

        $outcomes = $carry->handle(
            $closed,
            $website,
            only: array_slice($rows, 0, self::AT_A_TIME),
            again: $this->attempts() > 1,
        );

        // A product that broke is tried again a minute later, finishing what
        // was chosen and not yet published; after the last try the activity
        // log says which and why.
        $broke = in_array(CarryOverWebsiteProducts::FAILED, array_column($outcomes, 'outcome'), true);

        if ($broke && $this->attempts() < $this->tries) {
            $this->release(self::RETRY_AFTER_SECONDS);
        }
    }
}
