<?php

namespace App\Domain\Billing\Data;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Support\Money\Money;

/**
 * One line of a wholesale purchase, as a coupon sees it (D124): which product,
 * how many, at what price. `key` is how the discount on it is handed back.
 */
final readonly class WholesaleLine
{
    public function __construct(
        public string $key,
        public Product $product,
        public ?ProductVariant $variant,
        public int $quantity,
        public Money $unitPrice,
        public Money $lineTotal,
    ) {}

    /**
     * What Banij paid for one unit: the variation's own cost, else the
     * product's. Null when none is entered (৳0 is "not entered", Project
     * Owner, 2026-12-24): such a line takes no coupon discount.
     */
    public function unitCost(): ?Money
    {
        $cost = $this->variant?->base_cost;

        if ($cost === null || ! $cost->isPositive()) {
            $cost = $this->product->base_cost;
        }

        return $cost->isPositive() ? $cost : null;
    }

    /**
     * The product's category and the category above it.
     *
     * @return list<int>
     */
    public function categoryIds(): array
    {
        $category = $this->product->category;

        return array_values(array_filter([$category->id, $category->parent_id]));
    }
}
