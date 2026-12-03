<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Website\Api\StorefrontError;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\Actions\RecordTrackingEvent;
use App\Domain\Website\Tracking\CommerceEvent;
use App\Domain\Website\Tracking\CustomerData;
use App\Domain\Website\Tracking\EventData;
use App\Domain\Website\Tracking\TrackingPlatform;
use App\Domain\Website\Tracking\VisitorContext;
use App\Domain\Website\Tracking\WireNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Browser events a storefront relays for server-side tracking, and its product
 * feeds being fetched.
 *
 * Relayed events go to the **Conversions API (Meta) and Events API (TikTok)
 * only**, with the event id the browser tag used, so each platform keeps one
 * of the pair. Google Analytics is not sent copies of browser events: GA4 does
 * not deduplicate them, and the browser tag already counted them.
 *
 * Only events a browser can honestly report are taken ({@see CommerceEvent::relayable()});
 * purchases, milestones and refunds come from the order, never from here. The
 * website is the credential's: an event cannot be sent to another shop's pixel.
 */
class TrackingController extends StorefrontController
{
    public function __construct(protected RecordTrackingEvent $record) {}

    public function events(Request $request): JsonResponse
    {
        $website = $this->website($request);
        $max = (int) config('website.tracking.relay_batch_max', 25);

        $validator = Validator::make($request->all(), [
            'events' => ['required', 'array', 'min:1', 'max:'.$max],
            'events.*.event' => ['required', 'string', 'max:40'],
            'events.*.event_id' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9._:\-]+$/'],
            'events.*.event_time' => ['nullable', 'integer'],
            'events.*.currency' => ['nullable', 'string', 'size:3'],
            'events.*.value' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'events.*.search_term' => ['nullable', 'string', 'max:200'],
            'events.*.items' => ['nullable', 'array', 'max:100'],
            'events.*.items.*.id' => ['required', 'string', 'max:100'],
            'events.*.items.*.name' => ['nullable', 'string', 'max:255'],
            'events.*.items.*.price' => ['nullable', 'numeric', 'min:0'],
            'events.*.items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'events.*.user' => ['nullable', 'array'],
            'events.*.user.*' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            ...VisitorContext::rules('context'),
        ]);

        if ($validator->fails()) {
            return StorefrontError::respond($request, 422, 'validation_failed', 'The events could not be read.', ['fields' => $validator->errors()->toArray()]);
        }

        $context = VisitorContext::normalise($request->input('context'));
        $accepted = 0;

        foreach ((array) $request->input('events') as $event) {
            $name = CommerceEvent::tryFrom((string) $event['event']);

            if ($name === null || ! $name->relayable()) {
                continue;
            }

            $time = (int) ($event['event_time'] ?? time());

            $rows = $this->record->handle($website, new EventData(
                event: $name,
                eventId: (string) $event['event_id'],
                // Never in the future, never older than the platforms take (7 days).
                eventTime: max(time() - 7 * 86400 + 60, min($time, time())),
                source: 'browser',
                pageUrl: $context['page_url'] ?? null,
                referrer: $context['referrer'] ?? null,
                currency: strtoupper((string) ($event['currency'] ?? 'BDT')),
                value: WireNumber::decimal($event['value'] ?? null),
                items: array_map(static fn (array $item) => [
                    'id' => (string) $item['id'],
                    'name' => (string) ($item['name'] ?? $item['id']),
                    'price' => WireNumber::decimal($item['price'] ?? 0) ?? '0.00',
                    'quantity' => (int) ($item['quantity'] ?? 1),
                ], array_values((array) ($event['items'] ?? []))),
                user: array_map(static fn ($hash) => (string) CustomerData::hash((string) $hash), array_filter(
                    array_intersect_key((array) ($event['user'] ?? []), array_flip(['em', 'em_google', 'ph', 'ph_e164', 'fn', 'ln', 'ct', 'country', 'external_id'])),
                    'is_string',
                )),
                client: $context['client'] ?? [],
                consent: EventData::consent($context['consent'] ?? null),
                params: array_filter(['search_term' => $event['search_term'] ?? null]),
            ), null, [TrackingPlatform::Meta, TrackingPlatform::TikTok]);

            $accepted += count($rows);
        }

        return new JsonResponse(['status' => 'accepted', 'queued' => $accepted], 202);
    }

    /**
     * A platform fetched the storefront's product feed: what Banij shows as the
     * feed's sync status. Nothing about the products is taken from here.
     */
    public function feeds(Request $request): JsonResponse
    {
        $website = $this->website($request);

        $validator = Validator::make($request->all(), [
            'platform' => ['required', 'string', 'in:google,meta,tiktok'],
            'item_count' => ['required', 'integer', 'min:0', 'max:1000000'],
        ]);

        if ($validator->fails()) {
            return StorefrontError::respond($request, 422, 'validation_failed', 'The feed report could not be read.', ['fields' => $validator->errors()->toArray()]);
        }

        WebsiteTrackingIntegration::query()
            ->where('website_id', $website->id)
            ->where('platform', (string) $request->input('platform'))
            ->update(['feed_last_fetched_at' => now(), 'feed_item_count' => (int) $request->input('item_count')]);

        return new JsonResponse(['status' => 'recorded']);
    }
}
