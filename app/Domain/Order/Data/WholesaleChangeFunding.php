<?php

namespace App\Domain\Order\Data;

use App\Support\Money\Money;

/**
 * What a business's change comes to, and what its wallet has for it now (D71).
 */
final readonly class WholesaleChangeFunding
{
    public function __construct(
        public WholesaleChangeQuote $quote,
        public Money $due,
        public Money $available,
    ) {}

    public function isCovered(): bool
    {
        return ! $this->due->greaterThan($this->available);
    }

    public function shortfall(): Money
    {
        return $this->isCovered() ? Money::zero($this->due->currency) : $this->due->minus($this->available);
    }
}
