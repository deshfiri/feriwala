<?php

namespace App\Domain\Website\Tracking;

/**
 * What a storefront may tell Banij about the visitor behind an event or an
 * order, and nothing else: consent, the platforms' own cookie and click ids,
 * UTM parameters, the analytics client and session ids, the page, IP address
 * and user agent. Every key is named and bounded; anything else is dropped.
 */
final class VisitorContext
{
    public const CONSENT = ['ad_storage', 'analytics_storage', 'ad_user_data', 'ad_personalization'];

    public const CLIENT = ['user_agent', 'fbp', 'fbc', 'ttp', 'ttclid', 'ga_client_id', 'ga_session_id', 'gclid', 'gbraid', 'wbraid', 'fbclid'];

    public const UTM = ['source', 'medium', 'campaign', 'term', 'content'];

    /**
     * Validation rules for a context under `$prefix`.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(string $prefix): array
    {
        $rules = [
            $prefix => ['sometimes', 'nullable', 'array'],
            $prefix.'.page_url' => ['nullable', 'string', 'max:2048'],
            $prefix.'.referrer' => ['nullable', 'string', 'max:2048'],
            $prefix.'.landing_url' => ['nullable', 'string', 'max:2048'],
            $prefix.'.consent' => ['nullable', 'array'],
            $prefix.'.client' => ['nullable', 'array'],
            $prefix.'.client.ip' => ['nullable', 'ip'],
            $prefix.'.utm' => ['nullable', 'array'],
        ];

        foreach (self::CONSENT as $key) {
            $rules["{$prefix}.consent.{$key}"] = ['nullable', 'in:granted,denied'];
        }

        foreach (self::CLIENT as $key) {
            $rules["{$prefix}.client.{$key}"] = ['nullable', 'string', 'max:'.($key === 'user_agent' ? 512 : 255)];
        }

        foreach (self::UTM as $key) {
            $rules["{$prefix}.utm.{$key}"] = ['nullable', 'string', 'max:150'];
        }

        return $rules;
    }

    /**
     * Only the named keys, as strings.
     *
     * @param  array<string, mixed>|null  $context
     * @return array<string, mixed>
     */
    public static function normalise(?array $context): array
    {
        $context ??= [];
        $pick = static fn (mixed $group, array $keys): array => array_filter(
            array_intersect_key(is_array($group) ? $group : [], array_flip($keys)),
            static fn ($value) => is_string($value) && $value !== '',
        );

        $client = $pick($context['client'] ?? null, [...self::CLIENT, 'ip']);

        // An fbclid the pixel never saw still makes a valid fbc (fb.1.{ms}.{fbclid}).
        if (! isset($client['fbc']) && isset($client['fbclid'])) {
            $client['fbc'] = 'fb.1.'.((int) (microtime(true) * 1000)).'.'.$client['fbclid'];
        }

        return array_filter([
            'page_url' => self::url($context['page_url'] ?? null),
            'referrer' => self::url($context['referrer'] ?? null),
            'landing_url' => self::url($context['landing_url'] ?? null),
            'consent' => $pick($context['consent'] ?? null, self::CONSENT),
            'client' => $client,
            'utm' => $pick($context['utm'] ?? null, self::UTM),
        ], static fn ($value) => $value !== null && $value !== []);
    }

    private static function url(mixed $value): ?string
    {
        return is_string($value) && preg_match('#^https?://#i', $value) === 1 ? mb_substr($value, 0, 2048) : null;
    }
}
