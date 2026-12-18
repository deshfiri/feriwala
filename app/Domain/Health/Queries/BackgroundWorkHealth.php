<?php

namespace App\Domain\Health\Queries;

use App\Domain\Health\Actions\CheckBackgroundWork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Whether Banij's background work is being done: the jobs waiting on each
 * queue, when a worker and the scheduler were last heard from, and the jobs
 * that failed — read live, for Admin → System health and for the check that
 * runs every minute ({@see CheckBackgroundWork}).
 *
 * Reads only. A failed job is shown by its job name and the first line of its
 * error; never its payload.
 *
 * @phpstan-type HealthSnapshot array{
 *     checked_at: string,
 *     scheduler_seen: string|null,
 *     worker_seen: string|null,
 *     fallback_seen: string|null,
 *     queues: list<array{name: string, waiting: int|null, backlog: bool}>,
 *     waiting: int,
 *     failed_last_hour: int,
 *     failed_last_day: int,
 *     failed_total: int,
 *     failed_recent: list<array{id: string, failed_at: string, job: string, queue: string, error: string}>,
 *     problems: list<string>,
 * }
 */
class BackgroundWorkHealth
{
    /** Written by every queue worker about every half minute. */
    public const WORKER_SEEN = 'health:worker-seen';

    /** Written by the check the scheduler runs every minute. */
    public const SCHEDULER_SEEN = 'health:scheduler-seen';

    /** Written while the scheduler is draining the queues itself. */
    public const FALLBACK_SEEN = 'health:fallback-seen';

    public const SCHEDULER_QUIET = 'scheduler_quiet';

    public const WORKERS_QUIET = 'workers_quiet';

    public const BACKLOG = 'backlog';

    public const FAILING = 'failing';

    protected ?bool $hasFailedJobs = null;

    /**
     * @return HealthSnapshot
     */
    public function snapshot(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $queues = $this->queues();
        $waiting = array_sum(array_map(fn (array $queue) => $queue['waiting'] ?? 0, $queues));
        $failedLastHour = $this->failedSince($now->subHour());

        $problems = [];

        if ($this->isQuiet(self::SCHEDULER_SEEN, (int) config('health.scheduler_quiet_minutes'), $now)) {
            $problems[] = self::SCHEDULER_QUIET;
        }

        if ($waiting > 0 && $this->isQuiet(self::WORKER_SEEN, (int) config('health.worker_quiet_minutes'), $now)) {
            $problems[] = self::WORKERS_QUIET;
        }

        if (array_filter($queues, fn (array $queue) => $queue['backlog']) !== []) {
            $problems[] = self::BACKLOG;
        }

        if ($failedLastHour >= (int) config('health.failed_alert')) {
            $problems[] = self::FAILING;
        }

        return [
            'checked_at' => $now->toIso8601String(),
            'scheduler_seen' => $this->seen(self::SCHEDULER_SEEN),
            'worker_seen' => $this->seen(self::WORKER_SEEN),
            'fallback_seen' => $this->seen(self::FALLBACK_SEEN),
            'queues' => $queues,
            'waiting' => $waiting,
            'failed_last_hour' => $failedLastHour,
            'failed_last_day' => $this->failedSince($now->subDay()),
            'failed_total' => $this->failedTotal(),
            'failed_recent' => $this->failedRecent(),
            'problems' => $problems,
        ];
    }

    /**
     * Jobs are waiting and no worker has been heard from: the scheduler should
     * drain the queues itself until one is back.
     */
    public function workersNeeded(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        if (! $this->isQuiet(self::WORKER_SEEN, (int) config('health.worker_quiet_minutes'), $now)) {
            return false;
        }

        foreach ($this->queues() as $queue) {
            if (($queue['waiting'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public static function queueNames(): array
    {
        /** @var array<int, mixed> $names */
        $names = (array) config('health.queues', ['default']);

        return array_values(array_unique(array_filter(array_map('strval', $names), fn (string $name) => $name !== '')));
    }

    /**
     * @return list<array{name: string, waiting: int|null, backlog: bool}>
     */
    protected function queues(): array
    {
        $alert = (int) config('health.backlog_alert');

        return array_map(function (string $name) use ($alert) {
            try {
                $waiting = (int) Queue::size($name);
            } catch (Throwable) {
                $waiting = null;
            }

            return ['name' => $name, 'waiting' => $waiting, 'backlog' => $waiting !== null && $waiting > $alert];
        }, self::queueNames());
    }

    protected function isQuiet(string $key, int $minutes, CarbonImmutable $now): bool
    {
        $seen = $this->seen($key);

        return $seen === null || CarbonImmutable::parse($seen)->isBefore($now->subMinutes(max(1, $minutes)));
    }

    protected function seen(string $key): ?string
    {
        $value = Cache::get($key);

        return is_string($value) ? $value : null;
    }

    protected function failedSince(CarbonImmutable $since): int
    {
        if (! $this->hasFailedJobs()) {
            return 0;
        }

        return DB::table('failed_jobs')->where('failed_at', '>=', $since)->count();
    }

    /**
     * Every failed job still kept, so "Remove all" can say how many it removes.
     */
    protected function failedTotal(): int
    {
        return $this->hasFailedJobs() ? DB::table('failed_jobs')->count() : 0;
    }

    /**
     * @return list<array{id: string, failed_at: string, job: string, queue: string, error: string}>
     */
    protected function failedRecent(): array
    {
        if (! $this->hasFailedJobs()) {
            return [];
        }

        $rows = [];

        foreach (DB::table('failed_jobs')->latest('failed_at')->limit(10)->get(['uuid', 'failed_at', 'queue', 'payload', 'exception']) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $job = is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : '?';

            $rows[] = [
                'id' => (string) $row->uuid,
                'failed_at' => CarbonImmutable::parse((string) $row->failed_at)->toIso8601String(),
                'job' => class_basename($job),
                'queue' => (string) $row->queue,
                'error' => mb_substr(trim((string) strtok((string) $row->exception, "\n")), 0, 200),
            ];
        }

        return $rows;
    }

    protected function hasFailedJobs(): bool
    {
        try {
            return $this->hasFailedJobs ??= Schema::hasTable('failed_jobs');
        } catch (Throwable) {
            return false;
        }
    }
}
