<?php

namespace App\Domain\Website\Jobs;

use App\Domain\Website\Actions\RecomputeWebsiteConnectionHealth;
use App\Domain\Website\Actions\TestWebhookEndpoint;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Send a store flagged "action required" a signed test, off the scheduler,
 * and clear the flag when it is acknowledged (Project Owner, 2026-12-18: a
 * store put right, by an update or a person, must not wait for staff to
 * press "Send a test").
 */
class CheckWebsiteConnection implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $endpointId)
    {
        $this->onQueue((string) config('website.webhooks.queue', 'webhooks'));
    }

    public function handle(TestWebhookEndpoint $test, RecomputeWebsiteConnectionHealth $health): void
    {
        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()->whereKey($this->endpointId)->where('is_active', true)->first();

        if ($endpoint !== null && TestWebhookEndpoint::acknowledged($test->confirm($endpoint))) {
            $health->handle($endpoint->website_id);
        }
    }
}
