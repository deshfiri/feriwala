<?php

namespace App\Domain\Order\Data;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Tax\Data\TaxCharge;
use App\Support\Money\Money;

/**
 * One wholesale line as a change will leave it (D70): its price per unit, its
 * share of the order discount, and its tax at the rate in force when the order
 * was placed.
 */
readonly class WholesaleChangeLine implements AmendedLine
{
    public function __construct(
        public Product $product,
        public ?ProductVariant $variant,
        public string $sku,
        public int $quantity,
        public Money $unitPrice,
        public Money $subtotal,
        public Money $discount,
        public TaxCharge $tax,
    ) {}

    public function addedTax(): Money
    {
        return $this->tax->mode->isInclusive() ? Money::zero($this->subtotal->currency) : $this->tax->tax;
    }

    public function includedTax(): Money
    {
        return $this->tax->mode->isInclusive() ? $this->tax->tax : Money::zero($this->subtotal->currency);
    }

    public function total(): Money
    {
        return $this->subtotal->minus($this->discount)->plus($this->addedTax());
    }
}
