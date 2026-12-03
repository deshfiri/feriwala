<?php

namespace App\Domain\Website\Tracking;

/**
 * One e-commerce event in Banij's own words, before any platform's naming.
 *
 * Built from an order (milestones, purchases, refunds) or from what a
 * storefront relayed for its visitor. Customer identifiers in `user` are
 * already hashed; `client` holds what the platforms need unhashed — IP
 * address, user agent, their own cookies and click ids.
 */
final class EventData
{
    /**
     * @param  list<array{id: string, name: string, brand?: string|null, category?: string|null, variant?: string|null, price: string, quantity: int}>  $items
     * @param  array<string, string>  $user  hashed: em, ph, fn, ln, ct, country, external_id
     * @param  array<string, string>  $client  ip, user_agent, fbp, fbc, ttp, ttclid, ga_client_id, ga_session_id, gclid, gbraid, wbraid
     * @param  array{ad_user_data: bool, ad_personalization: bool, analytics: bool}  $consent
     * @param  array<string, string|int|float|null>  $params  extra event parameters (search_term, status, payment_type…)
     */
    public function __construct(
        public readonly CommerceEvent $event,
        public readonly string $eventId,
        public readonly int $eventTime,
        public readonly string $source,
        public readonly ?string $pageUrl = null,
        public readonly ?string $referrer = null,
        public readonly string $currency = 'BDT',
        public readonly ?string $value = null,
        public readonly ?string $transactionId = null,
        public readonly array $items = [],
        public readonly array $user = [],
        public readonly array $client = [],
        public readonly array $consent = ['ad_user_data' => true, 'ad_personalization' => true, 'analytics' => true],
        public readonly array $params = [],
    ) {}

    /** Whether the visitor allowed advertising use of their data. */
    public function adsAllowed(): bool
    {
        return $this->consent['ad_user_data'];
    }

    public function analyticsAllowed(): bool
    {
        return $this->consent['analytics'];
    }

    /**
     * Consent as the storefront relayed it; anything unsaid is granted, the way
     * a shop that does not ask for consent runs.
     *
     * @param  array<string, mixed>|null  $consent
     * @return array{ad_user_data: bool, ad_personalization: bool, analytics: bool}
     */
    public static function consent(?array $consent): array
    {
        $consent ??= [];

        return [
            'ad_user_data' => ($consent['ad_user_data'] ?? 'granted') !== 'denied',
            'ad_personalization' => ($consent['ad_personalization'] ?? 'granted') !== 'denied',
            'analytics' => ($consent['analytics_storage'] ?? 'granted') !== 'denied',
        ];
    }
}
