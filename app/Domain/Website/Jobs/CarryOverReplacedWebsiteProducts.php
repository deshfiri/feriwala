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
 * one had on sale (2026-12-18), off the partner's request.
 */
class CarryOverReplacedWebsiteProducts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $websiteId,
    ) {}

    public function handle(CarryOverWebsiteProducts $carry): void
    {
        /** @var Website|null $website */
        $website = Website::query()->find($this->websiteId);

        if ($website === null || $website->replaces_website_id === null) {
            return;
        }

        /** @var Website|null $closed */
        $closed = Website::query()->find($website->replaces_website_id);

        if ($closed !== null) {
            $carry->handle($closed, $website);
        }
    }
}
