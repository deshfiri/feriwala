<?php

namespace App\Domain\Billing\Data;

use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * A wholesale checkout or order as a coupon sees it (D124): its lines and its
 * delivery charge, before any discount.
 */
final readonly class WholesalePurchase
{
    /**
     * @param  list<WholesaleLine>  $lines
     */
    public function __construct(
        public array $lines,
        public Money $delivery,
        public Currency $currency,
    ) {}

    public function subtotal(): Money
    {
        return array_reduce($this->lines, fn (Money $sum, WholesaleLine $line) => $sum->plus($line->lineTotal), Money::zero($this->currency));
    }
}
