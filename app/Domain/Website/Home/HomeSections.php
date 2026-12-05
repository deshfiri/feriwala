<?php

namespace App\Domain\Website\Home;

/**
 * The sections a storefront home page can show (D52), what each draws on when
 * nothing is picked by hand, and how it looks until its partner changes it.
 *
 * A product section shows what the partner picked first, then products with
 * its label, then the automatic choice, without repeats, up to its limit.
 */
final class HomeSections
{
    public const CATEGORIES = 'categories';

    public const PRODUCTS = 'products';

    /** The most a section shows: two rows of six. */
    public const MOST = 12;

    /**
     * In the order a new storefront shows them.
     *
     * @var array<string, array{kind: string, limit: int, label: list<string>, auto: array<string, string|bool>, browse: array<string, string>|null}>
     */
    public const ALL = [
        'featured_categories' => ['kind' => self::CATEGORIES, 'limit' => 8, 'label' => [], 'auto' => [], 'browse' => null],
        'new_arrivals' => ['kind' => self::PRODUCTS, 'limit' => 12, 'label' => ['new_arrival'], 'auto' => ['sort' => 'newest'], 'browse' => ['sort' => 'newest']],
        'trending' => ['kind' => self::PRODUCTS, 'limit' => 12, 'label' => ['trending', 'hot_deal'], 'auto' => ['sort' => 'best_selling'], 'browse' => ['sort' => 'best_selling']],
        'best_sellers' => ['kind' => self::PRODUCTS, 'limit' => 12, 'label' => ['best_seller'], 'auto' => ['sort' => 'best_selling'], 'browse' => ['sort' => 'best_selling']],
        'sale' => ['kind' => self::PRODUCTS, 'limit' => 12, 'label' => ['sale'], 'auto' => ['flash_deal' => true, 'sort' => 'newest'], 'browse' => ['flash_deal' => 'true']],
        'featured' => ['kind' => self::PRODUCTS, 'limit' => 12, 'label' => ['featured'], 'auto' => ['featured' => true, 'sort' => 'featured'], 'browse' => ['featured' => 'true']],
    ];

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    public static function exists(string $key): bool
    {
        return isset(self::ALL[$key]);
    }

    public static function kind(string $key): string
    {
        return self::ALL[$key]['kind'];
    }

    /** The title until the partner gives it one, in the current language. */
    public static function defaultTitle(string $key): string
    {
        return __('website_home.sections.'.$key);
    }
}
