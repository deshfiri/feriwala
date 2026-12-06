<?php

namespace App\Console\Commands;

use App\Domain\Health\Queries\BackgroundWorkHealth;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * `php artisan health:drain-queues` — the scheduler doing the queue workers'
 * job while none is running (Admin → System health).
 *
 * Scheduled every minute, and does anything only when jobs are waiting and no
 * worker has been heard from for `health.worker_quiet_minutes`: then it works
 * every queue Banij uses, most urgent first, for up to `health.fallback.seconds`
 * and stops when they are empty. Payments, SMS and store webhooks keep moving
 * while Supervisor is down; the alert still says so, because this is a stopgap.
 *
 * Run by cron as root it first becomes the user that owns `storage/`, so no
 * file it writes is one the site cannot write to afterwards.
 */
class DrainQueuesCommand extends Command
{
    protected $signature = 'health:drain-queues';

    protected $description = 'Work the queues for a minute when no queue worker is running';

    public function handle(BackgroundWorkHealth $health): int
    {
        if (config('health.fallback.enabled') !== true || ! $health->workersNeeded()) {
            return self::SUCCESS;
        }

        if (! $this->becomeAppOwner()) {
            Log::warning('Background work: no queue worker is running, and the queues could not be drained as the site\'s own user.');

            return self::FAILURE;
        }

        config(['health.fallback_running' => true]);
        Cache::forever(BackgroundWorkHealth::FALLBACK_SEEN, CarbonImmutable::now()->toIso8601String());
        Log::warning('Background work: no queue worker is running; the scheduler is draining the queues.');

        return $this->call('queue:work', [
            'connection' => (string) config('queue.default'),
            '--queue' => implode(',', BackgroundWorkHealth::queueNames()),
            '--stop-when-empty' => true,
            '--max-time' => max(10, (int) config('health.fallback.seconds')),
            '--sleep' => 1,
            '--tries' => 3,
        ]);
    }

    /**
     * Not root, or root over files root owns: nothing to change. Root over the
     * site's files: become their owner, or do nothing.
     */
    protected function becomeAppOwner(): bool
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return true;
        }

        $owner = @fileowner(storage_path());

        if ($owner === false || $owner === 0) {
            return true;
        }

        $user = posix_getpwuid($owner);

        if ($user === false) {
            return false;
        }

        return posix_setgid($user['gid']) && posix_setuid($owner);
    }
}
