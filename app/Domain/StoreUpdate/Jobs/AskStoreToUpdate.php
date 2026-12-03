<?php

namespace App\Domain\StoreUpdate\Jobs;

use App\Domain\StoreUpdate\Actions\AskStore;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** One asking. Asking again is the schedule's business, not the queue's. */
class AskStoreToUpdate implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $updateId)
    {
        $this->onQueue((string) config('website.webhooks.queue', 'webhooks'));
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('store-update:'.$this->updateId))->dontRelease()->expireAfter(60)];
    }

    public function handle(AskStore $ask): void
    {
        $update = StoreUpdate::query()->with('website')->find($this->updateId);

        if ($update instanceof StoreUpdate) {
            $ask->handle($update);
        }
    }
}
