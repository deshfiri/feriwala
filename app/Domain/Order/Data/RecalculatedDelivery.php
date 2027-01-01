<?php

namespace App\Domain\Order\Data;

use App\Domain\Billing\Data\DeliveryChargeResolution;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Support\Money\Money;

/**
 * An order's delivery charge worked out again after its quantities or its
 * address changed (D161), and how it was reached.
 */
final readonly class RecalculatedDelivery
{
    /**
     * @param  Money  $amount  what the order is charged now, a delivery coupon's part already off it
     * @param  array<string, mixed>  $breakdown  as an order keeps it ({@see DeliveryChargeResolution::breakdown()})
     */
    public function __construct(
        public Money $amount,
        public DeliveryArea $area,
        public int $districtId,
        public int $feeRuleId,
        public array $breakdown,
    ) {}

    /**
     * The order's own columns that say what its delivery was priced by.
     *
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        return [
            'delivery_area' => $this->area,
            'delivery_district_id' => $this->districtId,
            'delivery_fee_rule_id' => $this->feeRuleId,
        ];
    }
}
