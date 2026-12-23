<?php

namespace App\Domain\Wholesale\Exceptions;

use RuntimeException;

/**
 * A cart change the rules do not allow, refused before anything is written
 * (§14, P4-4).
 *
 * Each refusal says what to do about it — "order at least 6", "only 4 are
 * available" — in the reader's language, and names the field it belongs to.
 */
class CartRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function unavailable(): self
    {
        return new self(__('wholesale.refused.unavailable'), 'product');
    }

    public static function chooseVariation(): self
    {
        return new self(__('wholesale.refused.choose_variation'), 'variant');
    }

    public static function variationUnavailable(): self
    {
        return new self(__('wholesale.refused.variation_unavailable'), 'variant');
    }

    public static function belowMinimum(int $minimum): self
    {
        return new self(__('wholesale.refused.below_minimum', ['min' => $minimum]), 'quantity');
    }

    public static function aboveMaximum(int $maximum): self
    {
        return new self(__('wholesale.refused.above_maximum', ['max' => $maximum]), 'quantity');
    }

    public static function insufficientStock(int $available): self
    {
        return new self(__('wholesale.refused.insufficient_stock', ['available' => $available]), 'quantity');
    }

    /** Fewer in stock than the fewest that may be ordered (D116). */
    public static function stockBelowMinimum(int $available, int $minimum): self
    {
        return new self(__('wholesale.refused.stock_below_minimum', ['available' => $available, 'min' => $minimum]), 'quantity');
    }

    public static function cartFull(int $maximum): self
    {
        return new self(__('wholesale.refused.cart_full', ['max' => $maximum]), 'product');
    }
}
