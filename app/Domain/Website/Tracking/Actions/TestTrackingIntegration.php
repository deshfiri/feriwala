<?php

namespace App\Domain\Website\Tracking\Actions;

use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\CommerceEvent;
use App\Domain\Website\Tracking\EventData;
use App\Domain\Website\Tracking\PayloadBuilder;
use App\Domain\Website\Tracking\Platforms\PlatformSender;
use App\Domain\Website\Tracking\Platforms\SendResult;
use Illuminate\Support\Str;

/**
 * Check a website's platform settings: the connection (credentials accepted,
 * nothing recorded on the platform), or a test event (sent now, marked with
 * the platform's test event code where it has one, and logged like any other).
 */
class TestTrackingIntegration
{
    public function __construct(protected PlatformSender $sender) {}

    public function connection(WebsiteTrackingIntegration $integration): SendResult
    {
        if (! $integration->platform->serverReady($integration->settings ?? [], $integration->credentials ?? [])) {
            $result = SendResult::refused(422, 'Fill in the '.($integration->platform->label()).' id and server-side token first.');
        } else {
            $result = $this->sender->check($integration);
        }

        $this->remember($integration, $result);

        return $result;
    }

    public function event(Website $website, WebsiteTrackingIntegration $integration): SendResult
    {
        if (! $integration->platform->serverReady($integration->settings ?? [], $integration->credentials ?? [])) {
            return SendResult::refused(422, 'Fill in the '.($integration->platform->label()).' id and server-side token first.');
        }

        $data = new EventData(
            event: CommerceEvent::ViewItem,
            eventId: 'banij-test-'.Str::lower(Str::random(12)),
            eventTime: time(),
            source: 'test',
            pageUrl: $website->origin() === null ? null : $website->origin().'/',
            items: [['id' => 'BANIJ-TEST', 'name' => 'Banij test product', 'price' => '100.00', 'quantity' => 1]],
            value: '100.00',
        );

        $payload = (array) PayloadBuilder::for($integration, $data, true);
        $result = $this->sender->send($integration, $payload);

        TrackedEvent::query()->create([
            'website_id' => $website->id,
            'integration_id' => $integration->id,
            'platform' => $integration->platform,
            'event' => $data->event->value,
            'platform_event' => (string) $data->event->nameOn($integration->platform),
            'event_id' => $data->eventId,
            'source' => 'test',
            'payload' => $payload,
            'status' => $result->ok ? TrackedEvent::SENT : TrackedEvent::FAILED,
            'attempts' => 1,
            'response_status' => $result->status,
            'last_error' => $result->error,
            'is_test' => true,
            'sent_at' => $result->ok ? now() : null,
        ]);

        $this->remember($integration, $result);

        return $result;
    }

    protected function remember(WebsiteTrackingIntegration $integration, SendResult $result): void
    {
        $integration->forceFill([
            'status' => $result->ok ? WebsiteTrackingIntegration::CONNECTED : WebsiteTrackingIntegration::FAILING,
            'status_checked_at' => now(),
            'last_success_at' => $result->ok ? now() : $integration->last_success_at,
            'last_failure_at' => $result->ok ? $integration->last_failure_at : now(),
            'last_error' => $result->ok ? null : $result->error,
        ])->save();
    }
}
