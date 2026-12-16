<?php

namespace App\Domain\Order\Data;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Support\Money\Money;

/**
 * One line as an amended order will have it, priced on the server: a storefront
 * order's ({@see WebsiteOrderLine}) or a wholesale order's ({@see WholesaleChangeLine}).
 * What recording a revision needs to know about a line, whichever it is.
 */
interface AmendedLine
{
    public Product $product { get; }

    public ?ProductVariant $variant { get; }

    public string $sku { get; }

    public int $quantity { get; }

    public Money $unitPrice { get; }

    public Money $subtotal { get; }

    public Money $discount { get; }

    /** Tax added on top of the price. */
    public function addedTax(): Money;

    /** Tax already inside the price: shown, never added. */
    public function includedTax(): Money;

    public function total(): Money;
}
