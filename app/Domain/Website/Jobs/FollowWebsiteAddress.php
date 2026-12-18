<?php

namespace App\Domain\Website\Jobs;

use App\Domain\Website\Actions\RepointWebhookEndpoint;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Try a website's own address for its webhook, off the scheduler (D85): the
 * signed test may wait seconds on a store, and the five-minute pass must not.
 */
class FollowWebsiteAddress implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $endpointId,
        public readonly string $url,
    ) {
        $this->onQueue((string) config('website.webhooks.queue', 'webhooks'));
    }

    public function handle(RepointWebhookEndpoint $repoint): void
    {
        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()->whereKey($this->endpointId)->where('is_active', true)->first();

        if ($endpoint !== null) {
            $repoint->handle($endpoint, $this->url);
        }
    }
}
