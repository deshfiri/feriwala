<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Health\Actions\CheckBackgroundWork;
use App\Domain\Health\Listeners\RecordWorkerHeartbeat;
use App\Domain\Health\Queries\BackgroundWorkHealth;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Website\Jobs\DeliverWebhook;
use App\Models\User;
use App\Notifications\Health\BackgroundWorkAlert;
use App\Notifications\Queue\SendQueuedNotificationWithRetries;
use Carbon\CarbonInterface;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Banij watching its own background work (Admin → System health): the
 * figures, the alerts it sends by itself, the worker heartbeat, and the page.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    config([
        'health.queues' => ['payments', 'webhooks', 'default'],
        'health.backlog_alert' => 5,
        'health.failed_alert' => 3,
        'health.worker_quiet_minutes' => 5,
        'health.remind_hours' => 6,
    ]);

    Queue::fake();
    RecordWorkerHeartbeat::forget();

    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

function healthTestWaiting(string $queue, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        Queue::pushOn($queue, new DeliverWebhook($i + 1));
    }
}

function healthTestWorkerSeen(?CarbonInterface $at = null): void
{
    Cache::forever(BackgroundWorkHealth::WORKER_SEEN, ($at ?? now())->toIso8601String());
}

function healthTestFailed(int $count, ?CarbonInterface $at = null): void
{
    for ($i = 0; $i < $count; $i++) {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'redis',
            'queue' => 'webhooks',
            'payload' => json_encode(['displayName' => DeliverWebhook::class, 'data' => ['secret' => 'never shown']]),
            'exception' => "RuntimeException: The storefront answered 500.\n#0 /var/www/banij/app/Some.php(12)",
            'failed_at' => $at ?? now(),
        ]);
    }
}

function healthTestAlerts(User $user): Collection
{
    return $user->notifications()->get()->map(fn ($row) => $row->data['event'].':'.$row->data['state']);
}

describe('figures', function () {
    it('says nothing is wrong while a worker is alive and the queues are short', function () {
        healthTestWorkerSeen();
        healthTestWaiting('webhooks', 2);
        app(CheckBackgroundWork::class)->handle();

        $snapshot = app(BackgroundWorkHealth::class)->snapshot();

        expect($snapshot['problems'])->toBe([])
            ->and($snapshot['waiting'])->toBe(2)
            ->and(collect($snapshot['queues'])->firstWhere('name', 'webhooks')['waiting'])->toBe(2);
    });

    it('sees no worker, a backlog, failing jobs and a stopped scheduler', function () {
        healthTestWorkerSeen(now()->subMinutes(6));
        healthTestWaiting('webhooks', 6);
        healthTestFailed(3);
        healthTestFailed(4, now()->subHours(3));

        $snapshot = app(BackgroundWorkHealth::class)->snapshot();

        expect($snapshot['problems'])->toBe([
            BackgroundWorkHealth::SCHEDULER_QUIET,
            BackgroundWorkHealth::WORKERS_QUIET,
            BackgroundWorkHealth::BACKLOG,
            BackgroundWorkHealth::FAILING,
        ])
            ->and(collect($snapshot['queues'])->firstWhere('name', 'webhooks')['backlog'])->toBeTrue()
            ->and($snapshot['failed_last_hour'])->toBe(3)
            ->and($snapshot['failed_last_day'])->toBe(7)
            ->and($snapshot['failed_recent'][0])->toMatchArray([
                'job' => 'DeliverWebhook',
                'queue' => 'webhooks',
                'error' => 'RuntimeException: The storefront answered 500.',
            ])
            ->and(json_encode($snapshot))->not->toContain('never shown');
    });

    it('needs no worker when nothing is waiting, however long it has been quiet', function () {
        expect(app(BackgroundWorkHealth::class)->workersNeeded())->toBeFalse();

        healthTestWaiting('payments', 1);

        expect(app(BackgroundWorkHealth::class)->workersNeeded())->toBeTrue();

        healthTestWorkerSeen();

        expect(app(BackgroundWorkHealth::class)->workersNeeded())->toBeFalse();
    });
});

describe('alerts', function () {
    it('tells the Super Admin once when a problem starts, again while it lasts, and when it is over', function () {
        $this->freezeSecond();
        $productManager = testPlatformStaff(PlatformRole::ProductManager);
        healthTestWaiting('webhooks', 2);

        expect(app(CheckBackgroundWork::class)->handle())->toBe([BackgroundWorkHealth::WORKERS_QUIET]);
        expect(healthTestAlerts($this->admin)->all())->toBe(['health.workers_quiet:started']);

        // Still stuck a minute later: not said again.
        $this->travel(1)->minutes();
        app(CheckBackgroundWork::class)->handle();
        expect(healthTestAlerts($this->admin))->toHaveCount(1);

        // Still stuck hours later: a reminder.
        $this->travel(6)->hours();
        app(CheckBackgroundWork::class)->handle();
        expect(healthTestAlerts($this->admin)->sort()->values()->all())->toBe(['health.workers_quiet:ongoing', 'health.workers_quiet:started']);

        // A worker is back.
        healthTestWorkerSeen();
        expect(app(CheckBackgroundWork::class)->handle())->toBe([]);
        expect(healthTestAlerts($this->admin))->toHaveCount(3)
            ->and(healthTestAlerts($this->admin))->toContain('health.resolved:resolved')
            ->and(healthTestAlerts($productManager))->toBeEmpty();

        // Written straight to the bell, not queued behind the stuck queues.
        Queue::assertNotPushed(SendQueuedNotifications::class);
        Queue::assertNotPushed(SendQueuedNotificationWithRetries::class);
        expect(Cache::get(BackgroundWorkHealth::SCHEDULER_SEEN))->toBe(now()->toIso8601String());
    });

    it('opens System health from the bell', function () {
        $this->admin->notify(new BackgroundWorkAlert(BackgroundWorkHealth::BACKLOG, 'started', ['waiting' => 9]));

        $row = app(RecentNotifications::class)->forUser($this->admin)[0];

        expect($row->title)->toBe(__('notification.events')['health.backlog']['title'])
            ->and($row->href)->toBe(route('admin.system-health.index'));
    });
});

describe('workers', function () {
    it('lets a worker say it is alive, and never passes the fallback drainer off as one', function () {
        $listener = new RecordWorkerHeartbeat;

        expect($listener->handle(new Looping('redis', 'payments')))->toBeNull()
            ->and(Cache::get(BackgroundWorkHealth::WORKER_SEEN))->not->toBeNull();

        Cache::forget(BackgroundWorkHealth::WORKER_SEEN);
        RecordWorkerHeartbeat::forget();
        config(['health.fallback_running' => true]);
        $listener->handle(new Looping('redis', 'payments'));

        expect(Cache::get(BackgroundWorkHealth::WORKER_SEEN))->toBeNull()
            ->and(Cache::get(BackgroundWorkHealth::FALLBACK_SEEN))->not->toBeNull();
    });

    it('drains nothing while a worker is running', function () {
        healthTestWorkerSeen();
        healthTestWaiting('webhooks', 3);

        expect(Artisan::call('health:drain-queues'))->toBe(0)
            ->and(Cache::get(BackgroundWorkHealth::FALLBACK_SEEN))->toBeNull()
            ->and(Queue::size('webhooks'))->toBe(3);
    });
});

describe('page', function () {
    it('shows the Super Admin the figures, and refuses staff without System settings', function () {
        healthTestWaiting('webhooks', 6);

        $this->actingAs($this->admin)
            ->get(route('admin.system-health.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/system-health')
                ->where('health.waiting', 6)
                ->where('limits.backlog_alert', 5)
                ->has('health.queues', 3));

        $this->actingAs(testPlatformStaff(PlatformRole::ProductManager))
            ->get(route('admin.system-health.index'))
            ->assertForbidden();
    });
});

describe('failed jobs', function () {
    it('shows each failed job with what is needed to retry or remove it, and how many there are', function () {
        healthTestFailed(12);

        $this->actingAs($this->admin)
            ->get(route('admin.system-health.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('health.failed_total', 12)
                ->where('limits.failed_keep_days', 7)
                ->has('health.failed_recent', 10)
                ->has('health.failed_recent.0', fn (Assert $job) => $job
                    ->whereType('id', 'string')
                    ->where('job', 'DeliverWebhook')
                    ->etc()));
    });

    it('puts a failed job back on its queue, once, and notes who did', function () {
        healthTestFailed(2);
        $id = DB::table('failed_jobs')->value('uuid');

        $this->actingAs($this->admin)
            ->post(route('admin.system-health.failed-jobs.retry', $id))
            ->assertRedirect()
            ->assertInertiaFlash('toast.type', 'success');

        expect(DB::table('failed_jobs')->where('uuid', $id)->exists())->toBeFalse()
            ->and(DB::table('failed_jobs')->count())->toBe(1)
            ->and(Queue::rawPushes())->toHaveCount(1)
            ->and(DB::table('audit_logs')->where('action', 'health.failed_job_retried')->where('actor_id', $this->admin->id)->value('before'))->toContain($id);

        // Already gone: said so, and nothing else happens.
        $this->actingAs($this->admin)
            ->post(route('admin.system-health.failed-jobs.retry', $id))
            ->assertInertiaFlash('toast.type', 'error');
        expect(Queue::rawPushes())->toHaveCount(1);
    });

    it('removes one failed job without running it, and leaves the rest', function () {
        healthTestFailed(2);
        $id = DB::table('failed_jobs')->value('uuid');

        $this->actingAs($this->admin)
            ->delete(route('admin.system-health.failed-jobs.destroy', $id))
            ->assertInertiaFlash('toast.type', 'success');

        expect(DB::table('failed_jobs')->pluck('uuid')->all())->not->toContain($id)
            ->and(DB::table('failed_jobs')->count())->toBe(1)
            ->and(Queue::rawPushes())->toBeEmpty()
            ->and(DB::table('audit_logs')->where('action', 'health.failed_job_removed')->value('before'))->not->toContain('never shown');
    });

    it('removes all that had failed when the page was read, and keeps one that failed after', function () {
        healthTestFailed(3, now()->subHour());
        $shownAt = now()->subMinute();
        healthTestFailed(1);

        $this->actingAs($this->admin)
            ->delete(route('admin.system-health.failed-jobs.destroy-all'), ['shown_at' => $shownAt->toIso8601String()])
            ->assertInertiaFlash('toast.message', '3 failed jobs removed.');

        expect(DB::table('failed_jobs')->count())->toBe(1)
            ->and(DB::table('audit_logs')->where('action', 'health.failed_jobs_removed')->exists())->toBeTrue();
    });

    it('lets nobody without System settings retry or remove a failed job', function () {
        healthTestFailed(1);
        $id = DB::table('failed_jobs')->value('uuid');
        $productManager = testPlatformStaff(PlatformRole::ProductManager);

        $this->actingAs($productManager)->post(route('admin.system-health.failed-jobs.retry', $id))->assertForbidden();
        $this->actingAs($productManager)->delete(route('admin.system-health.failed-jobs.destroy', $id))->assertForbidden();
        $this->actingAs($productManager)->delete(route('admin.system-health.failed-jobs.destroy-all'), ['shown_at' => now()->toIso8601String()])->assertForbidden();

        expect(DB::table('failed_jobs')->count())->toBe(1)
            ->and(Queue::rawPushes())->toBeEmpty();
    });

    it('clears failed jobs older than a week every night, by itself', function () {
        $prune = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'queue:prune-failed'));

        expect($prune)->not->toBeNull()
            ->and((string) $prune->command)->toContain('--hours=168')
            ->and($prune->expression)->toBe('20 4 * * *');
    });
});
