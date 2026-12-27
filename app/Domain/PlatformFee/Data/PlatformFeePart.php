<?php

namespace App\Domain\PlatformFee\Data;

use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\Wholesale\DiscountShares;
use App\Support\Money\Money;

/**
 * The part of an order's Platform fee that money going back gives back with it (D140):
 * how much of the fee, and the products it was worked out on.
 */
readonly class PlatformFeePart
{
    public function __construct(
        public PlatformFee $fee,
        public Money $amount,
        public Money $products,
    ) {}

    /** Never more of the fee than the refund it goes back with. */
    public function within(Money $refund): ?self
    {
        if (! $refund->isPositive()) {
            return null;
        }

        return $this->amount->greaterThan($refund)
            ? new self($this->fee, $refund, DiscountShares::of($this->products, [$refund, $this->amount->minus($refund)])[0])
            : $this;
    }

    /**
     * Shared between the refunds that give one order's money back, in proportion to what
     * each gives: null for one too small to carry any of it.
     *
     * @param  list<Money>  $refunds
     * @return list<self|null>
     */
    public function among(array $refunds): array
    {
        $amounts = DiscountShares::of($this->amount, $refunds);
        $products = DiscountShares::of($this->products, $amounts);

        return array_map(
            fn (Money $amount, Money $on): ?self => $amount->isPositive() ? new self($this->fee, $amount, $on) : null,
            $amounts,
            $products,
        );
    }

    /**
     * What the refund request keeps of it.
     *
     * @return array{platform_fee_id: int, platform_fee_amount: Money, platform_fee_base_amount: Money}
     */
    public function forRequest(): array
    {
        return [
            'platform_fee_id' => $this->fee->id,
            'platform_fee_amount' => $this->amount,
            'platform_fee_base_amount' => $this->products,
        ];
    }
}
