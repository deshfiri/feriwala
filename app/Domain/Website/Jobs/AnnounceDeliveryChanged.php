<?php

namespace App\Domain\Website\Jobs;

use App\Domain\Website\Actions\AnnounceWebsiteUpdated;
use App\Domain\Website\Models\Website;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Tell every storefront that delivery changed — a zone's charge, the per-kg
 * charge, or which zone a place is in (D46) — off the admin's request.
 *
 * Each open website is sent `website.updated`, at most one pending however
 * many changes there were; the storefront then reads its zones and areas again.
 */
class AnnounceDeliveryChanged implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct()
    {
        $this->onQueue((string) config('website.webhooks.queue', 'webhooks'));
    }

    public function handle(AnnounceWebsiteUpdated $announce): void
    {
        Website::query()->open()->chunkById(200, function ($websites) use ($announce): void {
            foreach ($websites as $website) {
                $announce->handle($website);
            }
        });
    }
}
