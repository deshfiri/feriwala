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
        // The default queue: every worker works it, also one started without
        // naming its queues. On a queue nobody works, a store is never asked.
        $this->onQueue((string) config('store_updates.queue', 'default'));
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
