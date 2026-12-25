<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Enums\CouponAudience;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\CouponOverLimit;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponCategory;
use App\Domain\Billing\Models\CouponPackage;
use App\Domain\Billing\Models\CouponPartner;
use App\Domain\Billing\Models\CouponProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What staff set on a coupon (D118, D124): the code, what it takes off and
 * what from, which package, which partners, its limits, budgets and dates.
 *
 * Every optional limit is null when left empty, and null means no limit.
 */
final class CouponDetails
{
    /**
     * @param  list<int>  $includedPartnerIds  only these partners, when any
     * @param  list<int>  $excludedPartnerIds  never these partners
     * @param  list<string>  $purchases  the package purchases it works on (D124)
     * @param  list<int>  $includedPackageIds  only these packages, when any
     * @param  list<int>  $excludedPackageIds  never these packages
     * @param  list<int>  $includedProductIds  a wholesale coupon's products, when any (D124)
     * @param  list<int>  $excludedProductIds
     * @param  list<int>  $includedCategoryIds
     * @param  list<int>  $excludedCategoryIds
     */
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
        public readonly ?string $description = null,
        public readonly CouponAudience $audience = CouponAudience::Anyone,
        public readonly bool $assignedOnly = false,
        public readonly ?Money $budgetTotal = null,
        public readonly ?Money $budgetDaily = null,
        public readonly ?Money $budgetPerPartner = null,
        public readonly CouponOverLimit $overLimit = CouponOverLimit::Reduce,
        public readonly bool $giveBackOnRefund = true,
        public readonly array $includedPartnerIds = [],
        public readonly array $excludedPartnerIds = [],
        public readonly array $purchases = ['activation'],
        public readonly array $includedPackageIds = [],
        public readonly array $excludedPackageIds = [],
        public readonly bool $automatic = false,
        public readonly int $priority = 0,
        public readonly ?int $minimumQuantity = null,
        public readonly array $includedProductIds = [],
        public readonly array $excludedProductIds = [],
        public readonly array $includedCategoryIds = [],
        public readonly array $excludedCategoryIds = [],
    ) {}

    public function module(): CouponModule
    {
        return CouponModule::forScope($this->appliesTo);
    }

    public static function fromCoupon(Coupon $coupon): self
    {
        $partners = $coupon->partners()->get(['business_account_id', 'rule']);
        $packages = $coupon->packageRules()->get(['package_id', 'rule']);
        $products = $coupon->productRules()->get(['product_id', 'rule']);
        $categories = $coupon->categoryRules()->get(['category_id', 'rule']);
        $ids = fn ($rows, string $column) => array_values($rows->pluck($column)->map(fn ($id) => (int) $id)->sort()->values()->all());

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
            description: $coupon->description,
            audience: $coupon->audience,
            assignedOnly: $coupon->assigned_only,
            budgetTotal: $coupon->budget_total,
            budgetDaily: $coupon->budget_daily,
            budgetPerPartner: $coupon->budget_per_partner,
            overLimit: $coupon->over_limit,
            giveBackOnRefund: $coupon->give_back_on_refund,
            includedPartnerIds: $ids($partners->where('rule', CouponPartner::INCLUDE), 'business_account_id'),
            excludedPartnerIds: $ids($partners->where('rule', CouponPartner::EXCLUDE), 'business_account_id'),
            purchases: $coupon->purchases ?? ($coupon->module === CouponModule::Package ? ['activation'] : []),
            includedPackageIds: $ids($packages->where('rule', CouponPackage::INCLUDE), 'package_id'),
            excludedPackageIds: $ids($packages->where('rule', CouponPackage::EXCLUDE), 'package_id'),
            automatic: $coupon->automatic,
            priority: $coupon->priority,
            minimumQuantity: $coupon->minimum_quantity,
            includedProductIds: $ids($products->where('rule', CouponProduct::INCLUDE), 'product_id'),
            excludedProductIds: $ids($products->where('rule', CouponProduct::EXCLUDE), 'product_id'),
            includedCategoryIds: $ids($categories->where('rule', CouponCategory::INCLUDE), 'category_id'),
            excludedCategoryIds: $ids($categories->where('rule', CouponCategory::EXCLUDE), 'category_id'),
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
     * The columns a coupon is saved with. Its partners are saved beside it.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return [
            'code' => $this->code,
            'module' => $this->module(),
            'name' => $this->name,
            'description' => $this->description,
            'discount_type' => $this->type,
            'value' => $this->type === DiscountType::Percentage ? $this->basisPoints : 0,
            'amount' => $this->type === DiscountType::Fixed ? $this->amount : null,
            'currency_code' => Currency::base()->value,
            'applies_to' => $this->appliesTo,
            'package_id' => $this->packageId,
            'minimum_spend' => $this->minimumSpend,
            'minimum_quantity' => $this->module() === CouponModule::Wholesale ? $this->minimumQuantity : null,
            'maximum_discount' => $this->type === DiscountType::Percentage ? $this->maximumDiscount : null,
            'usage_limit' => $this->usageLimit,
            'per_account_limit' => $this->perAccountLimit,
            'audience' => $this->audience,
            'assigned_only' => $this->assignedOnly,
            'budget_total' => $this->budgetTotal,
            'budget_daily' => $this->budgetDaily,
            'budget_per_partner' => $this->budgetPerPartner,
            'over_limit' => $this->overLimit,
            'give_back_on_refund' => $this->giveBackOnRefund,
            'purchases' => $this->module() === CouponModule::Package ? $this->purchases : null,
            'automatic' => $this->automatic,
            'priority' => $this->priority,
            'effective_from' => $this->effectiveFrom,
            'effective_until' => $this->effectiveUntil,
            'is_active' => $this->isActive,
        ];
    }

    /**
     * The terms as plain values: what a version keeps, what the audit log
     * keeps, and what a purchase's snapshot keeps.
     *
     * @return array<string, mixed>
     */
    public function auditable(): array
    {
        return [
            'code' => $this->code,
            'module' => $this->module()->value,
            'discount_type' => $this->type->value,
            'percent' => $this->type === DiscountType::Percentage ? self::percentFrom($this->basisPoints) : null,
            'amount' => $this->type === DiscountType::Fixed ? $this->amount?->amount : null,
            'applies_to' => $this->appliesTo->value,
            'package_id' => $this->packageId,
            'minimum_spend' => $this->minimumSpend?->amount,
            'maximum_discount' => $this->type === DiscountType::Percentage ? $this->maximumDiscount?->amount : null,
            'usage_limit' => $this->usageLimit,
            'per_account_limit' => $this->perAccountLimit,
            'audience' => $this->audience->value,
            'assigned_only' => $this->assignedOnly,
            'budget_total' => $this->budgetTotal?->amount,
            'budget_daily' => $this->budgetDaily?->amount,
            'budget_per_partner' => $this->budgetPerPartner?->amount,
            'over_limit' => $this->overLimit->value,
            'give_back_on_refund' => $this->giveBackOnRefund,
            'included_partners' => $this->includedPartnerIds,
            'excluded_partners' => $this->excludedPartnerIds,
            'purchases' => $this->module() === CouponModule::Package ? $this->purchases : null,
            'included_packages' => $this->includedPackageIds,
            'excluded_packages' => $this->excludedPackageIds,
            'automatic' => $this->automatic,
            'priority' => $this->priority,
            'minimum_quantity' => $this->module() === CouponModule::Wholesale ? $this->minimumQuantity : null,
            'included_products' => $this->includedProductIds,
            'excluded_products' => $this->excludedProductIds,
            'included_categories' => $this->includedCategoryIds,
            'excluded_categories' => $this->excludedCategoryIds,
            'effective_from' => $this->effectiveFrom->toIso8601String(),
            'effective_until' => $this->effectiveUntil?->toIso8601String(),
        ];
    }
}
