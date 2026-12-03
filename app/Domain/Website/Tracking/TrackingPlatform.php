<?php

namespace App\Domain\Website\Tracking;

/**
 * The advertising and analytics platforms a storefront can report to.
 *
 * Each names its fields: the **public** ones (ids a browser tag needs anyway,
 * verification codes) are stored as settings and handed to the storefront; the
 * **secret** ones (server-side tokens) are encrypted at rest and only ever used
 * by Banij to call the platform — never in a page, never in an API answer.
 */
enum TrackingPlatform: string
{
    case Google = 'google';
    case Meta = 'meta';
    case TikTok = 'tiktok';

    /**
     * Public settings: field => validation pattern (null: free text, kept short).
     *
     * @return array<string, string|null>
     */
    public function publicFields(): array
    {
        return match ($this) {
            self::Google => [
                'gtm_container_id' => '/^GTM-[A-Z0-9]{4,12}$/',
                'sgtm_url' => null,
                'ga4_measurement_id' => '/^G-[A-Z0-9]{4,15}$/',
                'ads_conversion_id' => '/^AW-\d{6,15}$/',
                'ads_conversion_label' => '/^[A-Za-z0-9_\-]{4,40}$/',
                'search_console_verification' => '/^[A-Za-z0-9_\-]{10,100}$/',
                'ads_offline_conversion_name' => '/^[\p{L}\p{N} _\-\.]{2,100}$/u',
            ],
            self::Meta => [
                'pixel_id' => '/^\d{8,20}$/',
                'domain_verification' => '/^[a-z0-9]{10,64}$/',
                'catalog_id' => '/^\d{8,20}$/',
                'test_event_code' => '/^[A-Za-z0-9]{4,40}$/',
            ],
            self::TikTok => [
                'pixel_id' => '/^[A-Z0-9]{10,30}$/',
                'catalog_id' => '/^\d{8,25}$/',
                'test_event_code' => '/^[A-Za-z0-9]{4,40}$/',
            ],
        };
    }

    /**
     * Server-side secrets: field => validation pattern.
     *
     * @return array<string, string>
     */
    public function secretFields(): array
    {
        return match ($this) {
            self::Google => ['ga4_api_secret' => '/^[A-Za-z0-9_\-]{10,64}$/'],
            self::Meta => ['capi_access_token' => '/^[A-Za-z0-9]{40,512}$/'],
            self::TikTok => ['events_api_access_token' => '/^[A-Za-z0-9]{20,256}$/'],
        };
    }

    /**
     * Switches with a fixed set of values: field => allowed values (first is the default).
     *
     * @return array<string, list<string>>
     */
    public function choiceFields(): array
    {
        return match ($this) {
            // Through the GTM container (the shop's own tags there), or Banij's
            // direct gtag.js. Never both: that is how a purchase is counted twice.
            self::Google => ['browser_tags' => ['gtag', 'gtm'], 'enhanced_conversions' => ['on', 'off'], 'merchant_feed' => ['on', 'off']],
            self::Meta => ['browser_tags' => ['pixel', 'gtm'], 'catalog_feed' => ['on', 'off']],
            self::TikTok => ['browser_tags' => ['pixel', 'gtm'], 'catalog_feed' => ['on', 'off']],
        };
    }

    /** Test event codes: sent with a test event so it shows in the platform's test tool only. */
    public function testCodeField(): ?string
    {
        return match ($this) {
            self::Google => null,
            self::Meta, self::TikTok => 'test_event_code',
        };
    }

    /**
     * What must be filled in before server-side events can be sent.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $credentials
     */
    public function serverReady(array $settings, array $credentials): bool
    {
        return match ($this) {
            self::Google => ($settings['ga4_measurement_id'] ?? '') !== '' && ($credentials['ga4_api_secret'] ?? '') !== '',
            self::Meta => ($settings['pixel_id'] ?? '') !== '' && ($credentials['capi_access_token'] ?? '') !== '',
            self::TikTok => ($settings['pixel_id'] ?? '') !== '' && ($credentials['events_api_access_token'] ?? '') !== '',
        };
    }

    /**
     * The feed file the storefront serves for this platform's product catalogue:
     * Google's RSS for Merchant Center, the same RSS for Meta (which reads
     * Google's attribute names), and TikTok's own CSV columns (`sku_id`…).
     */
    public function feedPath(): string
    {
        return match ($this) {
            self::Google => '/feeds/google.xml',
            self::Meta => '/feeds/meta.xml',
            self::TikTok => '/feeds/tiktok.csv',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Google => 'Google',
            self::Meta => 'Meta',
            self::TikTok => 'TikTok',
        };
    }
}
