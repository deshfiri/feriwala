<?php

namespace App\Domain\Order\Data;

/**
 * A coupon code a customer typed, and what is known about who typed it (D44).
 */
readonly class WebsiteCouponClaim
{
    public function __construct(
        public string $code,
        public string $paymentMethod,
        /** Normalised; null while the customer has not given it yet (a quote). */
        public ?string $customerMobile = null,
        /** True inside the transaction that places the order: holds the coupon so its limits cannot be passed. */
        public bool $lock = false,
    ) {}

    /** The claim for a code, or null when none was typed. */
    public static function from(?string $code, string $paymentMethod, ?string $customerMobile = null, bool $lock = false): ?self
    {
        $code = trim((string) $code);

        return $code === '' ? null : new self($code, $paymentMethod, $customerMobile, $lock);
    }
}
