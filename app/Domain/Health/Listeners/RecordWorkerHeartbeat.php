<?php

namespace App\Domain\Health\Listeners;

use App\Domain\Health\Actions\CheckBackgroundWork;
use App\Domain\Health\Queries\BackgroundWorkHealth;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * A queue worker saying it is alive, about every half minute, so Banij can
 * tell when none is (Admin → System health, {@see CheckBackgroundWork}).
 *
 * Runs on every turn of a worker's loop, so it writes at most once per
 * {@see self::EVERY_SECONDS} per process. The scheduler's own fallback drainer
 * writes its own key, so it never passes for a real worker.
 *
 * Returns nothing, ever: a listener on `Looping` that returns `false` pauses
 * the worker.
 */
class RecordWorkerHeartbeat
{
    public const EVERY_SECONDS = 30;

    protected static int $lastWritten = 0;

    public function handle(Looping $event): void
    {
        $now = CarbonImmutable::now();

        if ($now->getTimestamp() - self::$lastWritten < self::EVERY_SECONDS) {
            return;
        }

        self::$lastWritten = $now->getTimestamp();

        try {
            Cache::forever(
                config('health.fallback_running') === true ? BackgroundWorkHealth::FALLBACK_SEEN : BackgroundWorkHealth::WORKER_SEEN,
                $now->toIso8601String(),
            );
        } catch (Throwable) {
            // A heartbeat that cannot be written must never stop the worker.
        }
    }

    public static function forget(): void
    {
        self::$lastWritten = 0;
    }
}
