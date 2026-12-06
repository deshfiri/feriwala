<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Health\Actions\CheckBackgroundWork;
use App\Domain\Health\Listeners\RecordWorkerHeartbeat;
use App\Domain\Health\Queries\BackgroundWorkHealth;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Website\Jobs\DeliverWebhook;
use App\Models\User;
use App\Notifications\Health\BackgroundWorkAlert;
use Carbon\CarbonInterface;
use Database\Seeders\RolesAndPermissionsSeeder;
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
