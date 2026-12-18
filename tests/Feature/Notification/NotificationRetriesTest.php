<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Notifications\Queue\SendQueuedNotificationWithRetries;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

/*
 * Every queued notification waits and tries again before it counts as failed
 * (2026-12-18). A mail server or Redis gone for a moment used to leave a
 * failed job somebody had to clear by hand; a refusal waiting cannot fix
 * still fails at once, so System health shows it straight away.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
});

/**
 * A queued notification sent through a channel that refuses with `$refusal`.
 */
function notificationRetriesJob(object $notifiable, ?Throwable $refusal = null, ?int $tries = null): SendQueuedNotifications
{
    Notification::extend('notification-retries-test', fn () => new class($refusal)
    {
        public function __construct(private ?Throwable $refusal) {}

        public function send(object $notifiable, BaseNotification $notification): void
        {
            if ($this->refusal !== null) {
                throw $this->refusal;
            }
        }
    });

    $notification = new class extends BaseNotification implements ShouldQueue
    {
        use Queueable;

        /** @return array<int, string> */
        public function via(object $notifiable): array
        {
            return ['notification-retries-test'];
        }
    };

    if ($tries !== null) {
        $notification->tries = $tries;
    }

    return app(SendQueuedNotifications::class, [
        'notifiables' => $notifiable,
        'notification' => $notification,
        'channels' => ['notification-retries-test'],
    ]);
}

it('queues every notification to be tried four times, waiting 1, 5 and 15 minutes between', function () {
    Queue::fake();

    $this->staff->notify(new class extends BaseNotification implements ShouldQueue
    {
        use Queueable;

        /** @return array<int, string> */
        public function via(object $notifiable): array
        {
            return ['database'];
        }

        /** @return array<string, string> */
        public function toArray(object $notifiable): array
        {
            return ['event' => 'test'];
        }
    });

    Queue::assertPushed(SendQueuedNotificationWithRetries::class, fn (SendQueuedNotificationWithRetries $job) => $job->tries === 4
        && $job->backoff() === [60, 300, 900]);
});

it('keeps the tries a notification sets for itself', function () {
    expect(notificationRetriesJob($this->staff, tries: 2)->tries)->toBe(2);
});

it('lets a mail server that does not answer, or says too many, be tried again', function (Throwable $refusal) {
    $job = notificationRetriesJob($this->staff, $refusal)->withFakeQueueInteractions();

    expect(fn () => $job->handle(app(ChannelManager::class)))->toThrow($refusal::class);
    $job->assertNotFailed();
})->with([
    'no answer' => fn () => new TransportException('Connection could not be established with host "mail.example.com".'),
    'too many a second' => fn () => new UnexpectedResponseException('452 4.4.5 Messages per second limit exceeded (2/2)', 452),
]);

it('fails at once when the mail server refuses for good', function (Throwable $refusal) {
    $job = notificationRetriesJob($this->staff, $refusal)->withFakeQueueInteractions();

    $job->handle(app(ChannelManager::class));

    $job->assertFailed();
})->with([
    'daily limit' => fn () => new UnexpectedResponseException('452 4.5.3 Daily message limit exceeded (101/100)', 452),
    'wrong password' => fn () => new TransportException('535 Authentication failed', 535),
    'address refused' => fn () => new UnexpectedResponseException('550 5.1.1 No such user', 550),
]);
