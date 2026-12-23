<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Models\Coupon;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What staff set on a package coupon (D118): the code, what it takes off and
 * what from, which package, and its limits and dates.
 */
final class CouponDetails
{
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly DiscountType $type,
        /** A percentage coupon's rate, in basis points (1250 = 12.5%). */
        public readonly int $basisPoints,
        /** A fixed coupon's amount, flat Taka. */
        public readonly ?Money $amount,
        public readonly CouponScope $appliesTo,
        public readonly ?int $packageId,
        public readonly ?Money $minimumSpend,
        public readonly ?Money $maximumDiscount,
        public readonly ?int $usageLimit,
        public readonly ?int $perAccountLimit,
        public readonly CarbonImmutable $effectiveFrom,
        public readonly ?CarbonImmutable $effectiveUntil,
        public readonly bool $isActive = true,
    ) {}

    public static function fromCoupon(Coupon $coupon): self
    {
        return new self(
            code: $coupon->code,
            name: $coupon->name,
            type: $coupon->discount_type,
            basisPoints: $coupon->discount_type === DiscountType::Percentage ? $coupon->value : 0,
            amount: $coupon->amount,
            appliesTo: $coupon->applies_to,
            packageId: $coupon->package_id,
            minimumSpend: $coupon->minimum_spend,
            maximumDiscount: $coupon->maximum_discount,
            usageLimit: $coupon->usage_limit,
            perAccountLimit: $coupon->per_account_limit,
            effectiveFrom: $coupon->effective_from,
            effectiveUntil: $coupon->effective_until,
            isActive: $coupon->is_active,
        );
    }

    /**
     * A percentage as typed ("10", "12.5", "12.50") in basis points, without a
     * float. More than two decimals is refused, not rounded.
     *
     * @throws InvalidArgumentException
     */
    public static function basisPointsFrom(string $percent): int
    {
        $percent = trim($percent);

        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $percent, $parts) !== 1) {
            throw new InvalidArgumentException(__('billing.package_coupons.refused.percent'));
        }

        return (int) ($parts[1].str_pad($parts[2] ?? '', 2, '0'));
    }

    /** Basis points written back as a percentage: 1250 → "12.5". */
    public static function percentFrom(int $basisPoints): string
    {
        $whole = intdiv($basisPoints, 100);
        $fraction = rtrim(sprintf('%02d', $basisPoints % 100), '0');

        return $fraction === '' ? (string) $whole : $whole.'.'.$fraction;
    }

    /**
     * The columns a coupon is saved with.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'discount_type' => $this->type,
            'value' => $this->type === DiscountType::Percentage ? $this->basisPoints : 0,
            'amount' => $this->type === DiscountType::Fixed ? $this->amount : null,
            'currency_code' => Currency::base()->value,
            'applies_to' => $this->appliesTo,
            'package_id' => $this->packageId,
            'minimum_spend' => $this->minimumSpend,
            'maximum_discount' => $this->type === DiscountType::Percentage ? $this->maximumDiscount : null,
            'usage_limit' => $this->usageLimit,
            'per_account_limit' => $this->perAccountLimit,
            'effective_from' => $this->effectiveFrom,
            'effective_until' => $this->effectiveUntil,
            'is_active' => $this->isActive,
        ];
    }

    /**
     * What the audit log keeps: the terms, as plain values.
     *
     * @return array<string, mixed>
     */
    public function auditable(): array
    {
        return [
            'code' => $this->code,
            'discount_type' => $this->type->value,
            'percent' => $this->type === DiscountType::Percentage ? self::percentFrom($this->basisPoints) : null,
            'amount' => $this->amount?->amount,
            'applies_to' => $this->appliesTo->value,
            'package_id' => $this->packageId,
            'usage_limit' => $this->usageLimit,
            'per_account_limit' => $this->perAccountLimit,
            'effective_from' => $this->effectiveFrom->toIso8601String(),
            'effective_until' => $this->effectiveUntil?->toIso8601String(),
        ];
    }
}
