<?php

namespace App\Domain\Website\Jobs;

use App\Domain\Website\Actions\CarryOverWebsiteProducts;
use App\Domain\Website\Models\Website;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A new website taking the place of a closed one gets the products the closed
 * one had on sale (D81), off the request that opened it.
 *
 * In parts, one job after another: a shop may have had a thousand products, and
 * a queue worker gives a job a minute. A part run again because its worker was
 * stopped carries on where it was: nothing is added twice, and a product it
 * had chosen but not come to publish is finished.
 */
class CarryOverReplacedWebsiteProducts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Products carried over by one job. */
    public const AT_A_TIME = 50;

    public int $tries = 3;

    /**
     * @param  list<int>|null  $rows  the closed website's rows still to carry; worked out by the first job
     */
    public function __construct(
        public readonly int $websiteId,
        public readonly ?array $rows = null,
    ) {}

    public function handle(CarryOverWebsiteProducts $carry): void
    {
        /** @var Website|null $website */
        $website = Website::query()->find($this->websiteId);

        /** @var Website|null $closed */
        $closed = $website?->replaces_website_id === null ? null : Website::query()->find($website->replaces_website_id);

        if ($website === null || $closed === null) {
            return;
        }

        /** @var list<int> $rows */
        $rows = $this->rows ?? $carry->onSaleAt($closed)->pluck('id')->values()->all();

        if ($rows === []) {
            return;
        }

        $carry->handle(
            $closed,
            $website,
            only: array_slice($rows, 0, self::AT_A_TIME),
            again: $this->attempts() > 1,
        );

        $left = array_slice($rows, self::AT_A_TIME);

        if ($left !== []) {
            self::dispatch($website->id, $left);
        }
    }
}
