<?php

namespace App\Domain\Website;

/**
 * Links from a storefront to the shop's own social media accounts.
 *
 * One address per known network, and only `https://` addresses — they are put
 * in an `href` on the shop. WhatsApp also takes a Bangladeshi mobile number,
 * kept as the `wa.me` link a phone opens the chat with.
 */
class SocialLinks
{
    public const NETWORKS = ['facebook', 'messenger', 'instagram', 'youtube', 'tiktok', 'whatsapp', 'x', 'linkedin', 'pinterest', 'telegram'];

    public const MAX_LENGTH = 255;

    /**
     * The links to store, or null when there are none. An unknown network is
     * dropped; an unacceptable address is the caller's to refuse first (see
     * {@see isAcceptable()}).
     *
     * @param  array<array-key, mixed>|null  $links
     * @return array<string, string>|null
     */
    public static function normalise(?array $links): ?array
    {
        $kept = [];

        foreach (self::NETWORKS as $network) {
            $value = $links[$network] ?? null;
            $value = is_string($value) ? trim($value) : '';

            if ($value === '') {
                continue;
            }

            $address = self::address($network, $value);

            if ($address !== null) {
                $kept[$network] = $address;
            }
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * Validation rules for a `social_links` map, one entry per known network.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'social_links' => ['nullable', 'array:'.implode(',', self::NETWORKS)],
            'social_links.*' => ['nullable', 'string', 'max:'.self::MAX_LENGTH, function (string $attribute, mixed $value, \Closure $fail): void {
                $network = substr($attribute, strlen('social_links.'));

                if (is_string($value) && trim($value) !== '' && ! self::isAcceptable($network, $value)) {
                    $fail(__('website.refused.social_link_invalid'));
                }
            }],
        ];
    }

    public static function isAcceptable(string $network, string $value): bool
    {
        return self::address($network, trim($value)) !== null;
    }

    /**
     * The address to link to, or null when the value is not one.
     */
    protected static function address(string $network, string $value): ?string
    {
        if ($network === 'whatsapp' && preg_match('/^\+?[\d\s-]{10,16}$/', $value) === 1) {
            $digits = preg_replace('/\D/', '', $value) ?? '';

            if (preg_match('/^(?:880|0)?(1[3-9]\d{8})$/', $digits, $match) === 1) {
                return 'https://wa.me/880'.$match[1];
            }

            return null;
        }

        if (strlen($value) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f\\\\"\'<>]/', $value) === 1) {
            return null;
        }

        $parts = parse_url($value);

        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $value;
    }
}
