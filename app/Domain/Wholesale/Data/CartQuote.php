<?php

namespace App\Domain\Wholesale\Data;

use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * A whole cart as the server prices it now (§14, P4-5).
 *
 * The subtotal counts every line with a price, problem or not, as the minimum
 * order amount does (D127). A cart with a problem on any line, or a price that
 * has changed since the person last saw it, cannot go on to checkout until that
 * is dealt with, so checkout only ever sees a subtotal of purchasable lines.
 */
readonly class CartQuote
{
    /**
     * @param  array<int, CartLineQuote>  $lines
     */
    public function __construct(
        public array $lines,
        public Money $subtotal,
        /** Where the cart stands against the wholesale minimum rules (D116); null for an empty cart. */
        public ?WholesaleRequirementsCheck $requirements = null,
    ) {}

    public static function empty(): self
    {
        return new self([], Money::zero(Currency::BDT));
    }

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }

    public function hasProblems(): bool
    {
        foreach ($this->lines as $line) {
            if (! $line->isPurchasable()) {
                return true;
            }
        }

        return false;
    }

    public function hasPriceChanges(): bool
    {
        foreach ($this->lines as $line) {
            if ($line->priceChanged) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this cart may go on to checkout as it stands.
     */
    public function isReadyForCheckout(): bool
    {
        return ! $this->isEmpty() && ! $this->hasProblems() && ! $this->hasPriceChanges()
            && ($this->requirements === null || $this->requirements->met());
    }
}
