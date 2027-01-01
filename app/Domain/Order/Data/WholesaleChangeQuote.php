<?php

namespace App\Domain\Order\Data;

use App\Domain\Order\Enums\RevisionLineChange;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Support\Money\Money;

/**
 * A change to a paid wholesale order as the server prices it (D71): what
 * happens to each line, and what the whole order then comes to.
 */
final readonly class WholesaleChangeQuote
{
    /**
     * @param  Order  $before  the order as it stands
     * @param  list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>  $entries  a kept line has an item and no change; a removed one, no line
     */
    public function __construct(
        public Order $before,
        public array $entries,
        public Money $subtotal,
        public Money $discount,
        public Money $delivery,
        public Money $extraCharge,
        public ?string $extraChargeLabel,
        public Money $tax,
        public Money $taxIncluded,
        /** What the Platform fee is worked out on: the products after their discount, without the tax inside their price (D140). */
        public Money $products,
        public Money $platformFee,
        public Money $total,
        /** The order's coupon worked out again on the changed lines (D124); null when it was not. */
        public ?Money $couponDiscount = null,
        /** The delivery charge worked out again (D161); null when it was typed, or stays as it is. */
        public ?RecalculatedDelivery $recalculated = null,
    ) {}

    public function changesLines(): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry['change'] !== null) {
                return true;
            }
        }

        return false;
    }
}
