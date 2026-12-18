<?php

namespace App\Domain\Website;

/**
 * The parts of a website's own pages, by the word each has in the address
 * (D68): `/websites/{website}/domain-and-hosting`,
 * `/websites/{website}/settings/design`. The older `?section=` addresses move
 * to these.
 */
final class WebsiteSections
{
    /** The website page's parts beside its overview: address word => part. */
    public const OVERVIEW = [
        'domain-and-hosting' => 'billing',
        'storefront-update' => 'status',
    ];

    /**
     * The parts of the website's page as staff see it, beside its overview
     * (2026-12-18): address word => part.
     */
    public const ADMIN = [
        'domain-and-hosting' => 'billing',
        'store-connection' => 'setup',
        'status-and-history' => 'history',
    ];

    /** The settings page's parts, each its own address word. */
    public const SETTINGS = ['design', 'home', 'details', 'social', 'notifications', 'checkout'];

    /** The address word for a website page's part, if it has one. */
    public static function overviewSlug(string $part): ?string
    {
        $slug = array_search($part, self::OVERVIEW, true);

        return is_string($slug) ? $slug : null;
    }

    /** Whether a settings part exists by this name. */
    public static function isSetting(mixed $part): bool
    {
        return is_string($part) && in_array($part, self::SETTINGS, true);
    }
}
