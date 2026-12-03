<?php

namespace App\Domain\Website\Tracking\Actions;

use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\Platforms\PlatformSender;
use Illuminate\Database\DatabaseManager;

/**
 * One attempt to send one stored event.
 *
 * A refusal that will repeat (bad token, bad id) fails the event at once; a
 * platform that could not be reached or was busy is tried again after the next
 * step of `website.tracking.backoff`, and the event fails after the last. The
 * integration remembers its last success and its last error, which is what its
 * status on the dashboard shows.
 */
class AttemptTrackingDelivery
{
    public function __construct(
        protected PlatformSender $sender,
        protected DatabaseManager $database,
    ) {}

    public function handle(int $eventId): void
    {
        /** @var TrackedEvent|null $event */
        $event = $this->database->transaction(function () use ($eventId) {
            /** @var TrackedEvent|null $locked */
            $locked = TrackedEvent::query()->lockForUpdate()->find($eventId);

            if ($locked === null || $locked->status !== TrackedEvent::PENDING) {
                return null;
            }

            $locked->forceFill(['attempts' => $locked->attempts + 1, 'next_attempt_at' => null])->save();

            return $locked;
        });

        if ($event === null) {
            return;
        }

        /** @var WebsiteTrackingIntegration|null $integration */
        $integration = WebsiteTrackingIntegration::query()->find($event->integration_id);

        if ($integration === null || ! $integration->sendsServerEvents()) {
            $event->forceFill(['status' => TrackedEvent::SKIPPED, 'last_error' => 'The integration is switched off or incomplete.'])->save();

            return;
        }

        $result = $this->sender->send($integration, $event->payload);
        $now = now();

        if ($result->ok) {
            $event->forceFill(['status' => TrackedEvent::SENT, 'sent_at' => $now, 'response_status' => $result->status, 'last_error' => null])->save();
            $integration->forceFill([
                'last_success_at' => $now,
                'status' => WebsiteTrackingIntegration::CONNECTED,
            ])->save();

            return;
        }

        $backoff = array_values((array) config('website.tracking.backoff', [60, 300, 1800, 7200, 21600]));
        $wait = $backoff[$event->attempts - 1] ?? null;
        $retry = $result->retryable && $wait !== null;

        $event->forceFill([
            'status' => $retry ? TrackedEvent::PENDING : TrackedEvent::FAILED,
            'next_attempt_at' => $retry ? $now->copy()->addSeconds((int) $wait) : null,
            'response_status' => $result->status,
            'last_error' => $result->error,
        ])->save();

        $integration->forceFill([
            'last_failure_at' => $now,
            'last_error' => $result->error,
            // A refusal means the setup is wrong; a busy platform does not.
            'status' => $result->retryable ? $integration->status : WebsiteTrackingIntegration::FAILING,
        ])->save();
    }
}
