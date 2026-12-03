<?php

namespace App\Domain\Website\Tracking;

use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteTrackingIntegration;

/**
 * What a storefront needs to run its browser tags: the public ids of the
 * platforms the shop switched on, its verification codes, which product feeds
 * to serve, and the shop's consent and purchase choices.
 *
 * **No secret is ever here.** GA4 API secrets and the Conversions API and
 * Events API tokens stay in Banij; the browser never needs them.
 */
final class PublicTrackingConfig
{
    /**
     * @return array<string, mixed>
     */
    public static function for(Website $website): array
    {
        $options = TrackingOptions::for($website);
        $config = [
            'consent_mode' => $options['consent_mode'],
            'cod_purchase_trigger' => $options['cod_purchase_trigger'],
        ];

        /** @var iterable<WebsiteTrackingIntegration> $integrations */
        $integrations = $website->trackingIntegrations()->get();

        foreach ($integrations as $integration) {
            if (! $integration->is_enabled) {
                continue;
            }

            $config[$integration->platform->value] = match ($integration->platform) {
                TrackingPlatform::Google => array_filter([
                    'gtm_container_id' => $integration->setting('gtm_container_id'),
                    'sgtm_url' => $integration->setting('sgtm_url'),
                    'ga4_measurement_id' => $integration->setting('ga4_measurement_id'),
                    'ads_conversion_id' => $integration->setting('ads_conversion_id'),
                    'ads_conversion_label' => $integration->setting('ads_conversion_label'),
                    'search_console_verification' => $integration->setting('search_console_verification'),
                    'browser_tags' => $integration->setting('browser_tags') ?: 'gtag',
                    'enhanced_conversions' => ($integration->setting('enhanced_conversions') ?: 'on') === 'on',
                    'feed' => ($integration->setting('merchant_feed') ?: 'on') === 'on',
                    'server_events' => $integration->sendsServerEvents(),
                ], static fn ($v) => $v !== ''),
                TrackingPlatform::Meta => array_filter([
                    'pixel_id' => $integration->setting('pixel_id'),
                    'domain_verification' => $integration->setting('domain_verification'),
                    'browser_tags' => $integration->setting('browser_tags') ?: 'pixel',
                    'feed' => ($integration->setting('catalog_feed') ?: 'on') === 'on',
                    'server_events' => $integration->sendsServerEvents(),
                ], static fn ($v) => $v !== ''),
                TrackingPlatform::TikTok => array_filter([
                    'pixel_id' => $integration->setting('pixel_id'),
                    'browser_tags' => $integration->setting('browser_tags') ?: 'pixel',
                    'feed' => ($integration->setting('catalog_feed') ?: 'on') === 'on',
                    'server_events' => $integration->sendsServerEvents(),
                ], static fn ($v) => $v !== ''),
            };
        }

        return $config;
    }
}
