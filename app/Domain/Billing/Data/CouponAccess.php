<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Enums\CouponMethod;
use App\Domain\Billing\Models\CouponAssignment;

/**
 * Whether one partner may use one coupon at all, before its worth is asked
 * (D124), and how: through a code they typed, or one staff gave them.
 */
readonly class CouponAccess
{
    private function __construct(
        public ?string $refusal,
        public CouponMethod $method,
        public ?CouponAssignment $assignment,
    ) {}

    public static function allowed(CouponMethod $method, ?CouponAssignment $assignment = null): self
    {
        return new self(null, $method, $assignment);
    }

    /**
     * @param  string  $reason  a `billing.coupons.refused.*` translation key
     */
    public static function refused(string $reason): self
    {
        return new self($reason, CouponMethod::Manual, null);
    }

    public function isAllowed(): bool
    {
        return $this->refusal === null;
    }
}
