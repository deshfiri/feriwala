<?php

namespace App\Domain\Website\Tracking\Actions;

use App\Domain\Website\Jobs\DeliverTrackingEvent;
use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\EventData;
use App\Domain\Website\Tracking\PayloadBuilder;
use App\Domain\Website\Tracking\TrackingPlatform;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Write one event for every platform the website has switched on, and queue
 * each for sending.
 *
 * **Idempotent by event id.** `(integration, event_id)` is unique: the same
 * purchase asked for twice — a retry, a webhook replay, a status set again —
 * finds its row, counts a duplicate and sends nothing more.
 *
 * **Only this website's integrations** are ever looked at: a website's events
 * cannot reach another shop's pixel or account. Consent is honoured here: an
 * event the visitor did not allow advertising use of is not written for Meta
 * or TikTok, and nothing is written for Google Analytics without analytics
 * consent.
 */
class RecordTrackingEvent
{
    public function __construct(protected DatabaseManager $database) {}

    /**
     * @param  list<TrackingPlatform>|null  $only  limit to these platforms
     * @return list<TrackedEvent> the rows written or found
     */
    public function handle(Website $website, EventData $data, ?int $orderId = null, ?array $only = null, bool $test = false): array
    {
        $rows = [];

        $integrations = WebsiteTrackingIntegration::query()
            ->where('website_id', $website->id)
            ->where('is_enabled', true)
            ->get();

        foreach ($integrations as $integration) {
            if ($only !== null && ! in_array($integration->platform, $only, true)) {
                continue;
            }

            if (! $integration->sendsServerEvents() || ! $this->consented($integration->platform, $data)) {
                continue;
            }

            $payload = PayloadBuilder::for($integration, $data, $test);

            if ($payload === null) {
                continue;
            }

            $row = $this->write($integration, $data, $payload, $orderId, $test);

            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    protected function consented(TrackingPlatform $platform, EventData $data): bool
    {
        return $platform === TrackingPlatform::Google ? $data->analyticsAllowed() : $data->adsAllowed();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function write(WebsiteTrackingIntegration $integration, EventData $data, array $payload, ?int $orderId, bool $test): ?TrackedEvent
    {
        try {
            $row = $this->database->transaction(fn () => TrackedEvent::query()->create([
                'website_id' => $integration->website_id,
                'integration_id' => $integration->id,
                'platform' => $integration->platform,
                'event' => $data->event->value,
                'platform_event' => (string) $data->event->nameOn($integration->platform),
                'event_id' => mb_substr($data->eventId, 0, 120),
                'source' => $test ? 'test' : $data->source,
                'order_id' => $orderId,
                'payload' => $payload,
                'status' => TrackedEvent::PENDING,
                'is_test' => $test,
                'next_attempt_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            TrackedEvent::query()
                ->where('integration_id', $integration->id)
                ->where('event_id', mb_substr($data->eventId, 0, 120))
                ->increment('duplicates');

            return null;
        }

        $this->database->afterCommit(fn () => DeliverTrackingEvent::dispatch($row->id));

        return $row;
    }
}
