<?php

namespace App\Domain\Health\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Health\Queries\BackgroundWorkHealth;
use App\Domain\Notification\Actions\NotifyStaffOfSubmission;
use App\Notifications\Health\BackgroundWorkAlert;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Banij looking at its own background work, every minute, from the scheduler.
 *
 * Notes that the scheduler ran, then tells the Super Admin and staff who manage
 * System settings, in the bell and in the log, when:
 *
 *   - jobs are waiting and no queue worker has been heard from;
 *   - a queue has more jobs waiting than `health.backlog_alert`;
 *   - more than `health.failed_alert` jobs failed within the hour.
 *
 * Each problem is said once when it starts, again every `health.remind_hours`
 * while it lasts, and once more when it is over. Nobody has to run a check.
 */
class CheckBackgroundWork
{
    /** The problems a running scheduler can see; a stopped one sees nothing. */
    public const WATCHED = [
        BackgroundWorkHealth::WORKERS_QUIET,
        BackgroundWorkHealth::BACKLOG,
        BackgroundWorkHealth::FAILING,
    ];

    protected const STATE = 'health:problem:';

    public function __construct(
        protected BackgroundWorkHealth $health,
        protected NotifyStaffOfSubmission $staff,
    ) {}

    /**
     * @return list<string> the problems found
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        Cache::forever(BackgroundWorkHealth::SCHEDULER_SEEN, $now->toIso8601String());

        $snapshot = $this->health->snapshot($now);
        $found = array_values(array_intersect($snapshot['problems'], self::WATCHED));

        $figures = [
            'waiting' => $snapshot['waiting'],
            'backlogged' => implode(', ', array_map(
                fn (array $queue) => $queue['name'].' ('.$queue['waiting'].')',
                array_values(array_filter($snapshot['queues'], fn (array $queue) => $queue['backlog'])),
            )),
            'failed_last_hour' => $snapshot['failed_last_hour'],
            'worker_seen' => $snapshot['worker_seen'],
        ];

        foreach (self::WATCHED as $problem) {
            $state = Cache::get(self::STATE.$problem);
            $told = is_array($state) && is_string($state['told_at'] ?? null) ? CarbonImmutable::parse($state['told_at']) : null;

            if (in_array($problem, $found, true)) {
                if ($told === null) {
                    $this->tell($problem, 'started', $figures);
                    Cache::forever(self::STATE.$problem, ['since' => $now->toIso8601String(), 'told_at' => $now->toIso8601String()]);
                } elseif ($told->isBefore($now->subHours(max(1, (int) config('health.remind_hours'))))) {
                    $this->tell($problem, 'ongoing', $figures);
                    Cache::forever(self::STATE.$problem, [...$state, 'told_at' => $now->toIso8601String()]);
                }

                continue;
            }

            if ($told !== null) {
                $this->tell($problem, 'resolved', $figures);
                Cache::forget(self::STATE.$problem);
            }
        }

        return $found;
    }

    /**
     * @param  'started'|'ongoing'|'resolved'  $state
     * @param  array<string, int|string|null>  $figures
     */
    protected function tell(string $problem, string $state, array $figures): void
    {
        $state === 'resolved'
            ? Log::info("Background work: {$problem} is over.", $figures)
            : Log::warning("Background work: {$problem} ({$state}).", $figures);

        $recipients = $this->staff->holdersOf(PermissionCatalogue::name(PermissionModule::System, PermissionAction::ManageSettings));

        if ($recipients->isNotEmpty()) {
            Notification::sendNow($recipients, new BackgroundWorkAlert($problem, $state, $figures));
        }
    }
}
