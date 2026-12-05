<?php

namespace App\Domain\Catalog\Events;

use Illuminate\Support\Facades\DB;

/**
 * Something a product's calculated wholesale price is worked out from changed
 * and has committed: its own or a variant's wholesale price, base cost, markup
 * or pricing method, or its quantity tiers.
 *
 * Carries the product's id and nothing else, and may be delivered more than
 * once: whatever listens must be idempotent.
 */
final readonly class WholesalePriceChanged
{
    public function __construct(public int $productId) {}

    /** The fields a product's or a variant's calculated wholesale price is worked out from. */
    public const PRICING_FIELDS = ['wholesale_price', 'base_cost', 'wholesale_markup_percentage', 'wholesale_pricing_method'];

    /** Announce it once the surrounding transaction, if any, has committed. */
    public static function announce(int $productId): void
    {
        DB::afterCommit(fn () => event(new self($productId)));
    }
}
