<?php

namespace App\Domain\Order\Data;

use App\Domain\Website\Models\WebsiteCoupon;
use App\Support\Money\Money;

/**
 * What a coupon takes off an order: the total, and each line's share (D44).
 */
readonly class WebsiteCouponResult
{
    /**
     * @param  array<int, Money>  $shares  by line position, adding up to `$discount` exactly
     */
    public function __construct(
        public WebsiteCoupon $coupon,
        public Money $discount,
        public array $shares,
    ) {}
}
