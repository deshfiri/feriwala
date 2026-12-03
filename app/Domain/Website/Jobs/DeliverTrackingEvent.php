<?php

namespace App\Domain\Website\Jobs;

use App\Domain\Website\Tracking\Actions\AttemptTrackingDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * One attempt to send one tracking event to its platform. Retries are written
 * into the event row and dispatched by the scheduler, like webhook deliveries,
 * so a slow platform never holds up a storefront request or an order.
 */
class DeliverTrackingEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $eventId)
    {
        $this->onQueue((string) config('website.tracking.queue', 'tracking'));
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('tracking-event:'.$this->eventId))->dontRelease()];
    }

    public function handle(AttemptTrackingDelivery $attempt): void
    {
        $attempt->handle($this->eventId);
    }
}
