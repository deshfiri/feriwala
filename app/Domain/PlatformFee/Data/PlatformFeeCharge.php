<?php

namespace App\Domain\PlatformFee\Data;

use App\Domain\Billing\Enums\AllocationType;
use App\Domain\PlatformFee\Models\PlatformFeeRate;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Support\Money\Money;

/**
 * A Platform fee worked out on some products, before there is an order to keep it with
 * (D140): the rate in force, what it was worked out on, and what it comes to.
 */
readonly class PlatformFeeCharge
{
    public function __construct(
        public PlatformFeeRate $rate,
        /** The products after their discounts, without any tax inside their price. */
        public Money $products,
        public Money $amount,
    ) {}

    /**
     * What a page shows of it; null when it comes to nothing, which is not shown.
     *
     * @return array{percent: string, amount: array{amount: string, currency: string, formatted: string}}|null
     */
    public function shown(): ?array
    {
        return $this->amount->isPositive()
            ? ['percent' => PlatformFeeRates::shown($this->rate->charged()), 'amount' => $this->amount->jsonSerialize()]
            : null;
    }

    /** What a payment and its invoice call it: "Platform fee (3%)". */
    public static function label(string $percent): string
    {
        return sprintf('%s (%s%%)', AllocationType::PlatformFee->label(), PlatformFeeRates::shown($percent));
    }
}
