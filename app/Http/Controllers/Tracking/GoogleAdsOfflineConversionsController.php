<?php

namespace App\Http\Controllers\Tracking;

use App\Domain\Order\Models\Order;
use App\Domain\Website\Models\OrderTrackingContext;
use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\TrackingPlatform;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Google Ads offline click conversions for one website, as the CSV file Google
 * Ads fetches on a schedule ("Uploads → Schedules → HTTPS").
 *
 * One row per order that counted as a purchase (by the shop's own trigger,
 * delivered cash-on-delivery orders included) and that came from a Google Ads
 * click, in the last 90 days. Opened with the website's own long random key;
 * any other key, or a website without Google switched on, is a 404.
 */
class GoogleAdsOfflineConversionsController extends Controller
{
    public function __invoke(Request $request, string $website): Response
    {
        /** @var Website|null $record */
        $record = Website::query()->where('public_id', $website)->first();

        /** @var WebsiteTrackingIntegration|null $integration */
        $integration = $record?->trackingIntegrations()->where('platform', TrackingPlatform::Google->value)->first();
        $key = $integration?->secret('offline_feed_key') ?? '';

        abort_if($integration === null || ! $integration->is_enabled || $key === '' || ! hash_equals($key, (string) $request->query('key')), 404);

        $conversionName = $integration->setting('ads_offline_conversion_name') ?: 'Banij purchase';

        $purchases = TrackedEvent::query()
            ->where('integration_id', $integration->id)
            ->where('event', 'purchase')
            ->where('status', TrackedEvent::SENT)
            ->whereNotNull('order_id')
            ->where('created_at', '>=', now()->subDays(90))
            ->get(['order_id', 'created_at']);

        $contexts = OrderTrackingContext::query()->whereIn('order_id', $purchases->pluck('order_id'))->get()->keyBy('order_id');
        $orders = Order::query()->whereIn('id', $purchases->pluck('order_id'))->get()->keyBy('id');

        $lines = ['Parameters:TimeZone=Asia/Dhaka', 'Google Click ID,Conversion Name,Conversion Time,Conversion Value,Conversion Currency,Order ID,Ad User Data,Ad Personalization'];

        foreach ($purchases as $purchase) {
            $client = (array) ($contexts->get($purchase->order_id)?->context['client'] ?? []);
            $order = $orders->get($purchase->order_id);
            $gclid = (string) ($client['gclid'] ?? '');

            if ($order === null || preg_match('/^[A-Za-z0-9_\-]{10,255}$/', $gclid) !== 1) {
                continue;
            }

            $consent = (array) ($contexts->get($purchase->order_id)?->context['consent'] ?? []);

            $lines[] = implode(',', [
                $gclid,
                '"'.str_replace('"', '""', $conversionName).'"',
                $purchase->created_at->setTimezone('Asia/Dhaka')->format('Y-m-d H:i:s'),
                $order->subtotal->minus($order->discount)->toDecimal(),
                $order->currency_code,
                '"'.str_replace('"', '""', (string) ($order->storefront_order_reference ?? $order->reference)).'"',
                ($consent['ad_user_data'] ?? 'granted') === 'denied' ? 'Denied' : 'Granted',
                ($consent['ad_personalization'] ?? 'granted') === 'denied' ? 'Denied' : 'Granted',
            ]);
        }

        return new Response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
