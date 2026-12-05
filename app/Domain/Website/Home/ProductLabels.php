<?php

namespace App\Domain\Website\Home;

/**
 * The labels every storefront has to start with (D52). A partner may rename
 * and recolour them, and add their own; these are never deleted, so a section
 * can always find "its" label by key.
 */
final class ProductLabels
{
    /** Most labels on one product. */
    public const MOST_PER_PRODUCT = 5;

    /** Most labels one website may have, built-in ones included. */
    public const MOST = 40;

    public const COLOUR = '/^#[0-9a-fA-F]{6}$/';

    /**
     * @var array<string, array{background: string, color: string}>
     */
    public const BUILT_IN = [
        'new_arrival' => ['background' => '#2563eb', 'color' => '#ffffff'],
        'trending' => ['background' => '#7c3aed', 'color' => '#ffffff'],
        'best_seller' => ['background' => '#ea580c', 'color' => '#ffffff'],
        'sale' => ['background' => '#dc2626', 'color' => '#ffffff'],
        'authentic' => ['background' => '#059669', 'color' => '#ffffff'],
        'featured' => ['background' => '#ca8a04', 'color' => '#ffffff'],
        'hot_deal' => ['background' => '#e11d48', 'color' => '#ffffff'],
        'limited_stock' => ['background' => '#b45309', 'color' => '#ffffff'],
        'premium' => ['background' => '#111827', 'color' => '#facc15'],
        'exclusive' => ['background' => '#4f46e5', 'color' => '#ffffff'],
    ];

    public static function defaultName(string $key): string
    {
        return __('website_home.labels.'.$key);
    }
}
