<?php

namespace App\Domain\Website\Data;

use App\Domain\Website\Enums\WebsiteCouponScope;
use App\Domain\Website\Enums\WebsiteCouponType;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A coupon as the partner filled it in, already validated (D44).
 */
readonly class WebsiteCouponDetails
{
    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $categoryIds
     * @param  list<int>  $brandIds
     */
    public function __construct(
        public string $code,
        public ?string $description,
        public WebsiteCouponType $type,
        public string $currencyCode,
        public ?Money $amountOff,
        public ?string $percentOff,
        public ?Money $minOrderAmount,
        public ?Money $maxDiscountAmount,
        public WebsiteCouponScope $appliesTo,
        public bool $includeSubcategories,
        public ?int $eligibleQuantity,
        public ?int $usageLimit,
        public ?int $usageLimitPerCustomer,
        public bool $isActive,
        public ?CarbonImmutable $startsAt,
        public ?CarbonImmutable $expiresAt,
        public array $productIds = [],
        public array $categoryIds = [],
        public array $brandIds = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        $fixed = $this->type === WebsiteCouponType::Fixed;

        return [
            'code' => WebsiteCoupon::normaliseCode($this->code),
            'description' => $this->description,
            'type' => $this->type,
            'currency_code' => $this->currencyCode,
            'amount_off' => $fixed ? $this->amountOff : null,
            'percent_off' => $fixed ? null : $this->percentOff,
            'min_order_amount' => $this->minOrderAmount,
            // A fixed amount is its own limit.
            'max_discount_amount' => $fixed ? null : $this->maxDiscountAmount,
            'applies_to' => $this->appliesTo,
            'include_subcategories' => $this->includeSubcategories,
            'eligible_quantity' => $this->appliesTo === WebsiteCouponScope::All ? null : $this->eligibleQuantity,
            'usage_limit' => $this->usageLimit,
            'usage_limit_per_customer' => $this->usageLimitPerCustomer,
            'is_active' => $this->isActive,
            'starts_at' => $this->startsAt,
            'expires_at' => $this->expiresAt,
        ];
    }
}
