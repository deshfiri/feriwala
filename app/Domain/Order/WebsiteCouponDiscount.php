<?php

namespace App\Domain\Order;

use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Order\Data\WebsiteCouponClaim;
use App\Domain\Order\Data\WebsiteCouponResult;
use App\Domain\Order\Data\WebsiteOrderLine;
use App\Domain\Order\Data\WebsiteOrderQuote;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Queries\PriceWebsiteOrder;
use App\Domain\Package\Entitlements;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Website\Enums\WebsiteCouponScope;
use App\Domain\Website\Enums\WebsiteCouponType;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Website\Queries\ResolveWebsitePriceRule;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use RoundingMode;

/**
 * Whether a partner's coupon may be used on an order, and what it takes off
 * (D44). {@see PriceWebsiteOrder} asks here, so the quote and the order itself
 * can never disagree.
 *
 * The discount comes out of the partner's profit. A coupon that would make the
 * sale lose money, or sell a product under its minimum price, is **refused and
 * never made smaller**: a discount trimmed to fit would let anyone work out the
 * wholesale price from the checkout page.
 */
class WebsiteCouponDiscount
{
    public function __construct(
        protected WholesalePriceResolver $wholesalePrices,
        protected ResolveWebsitePriceRule $priceRules,
        protected Entitlements $entitlements,
        protected PlatformFeeRates $platformFees,
        protected FeatureRestrictions $restrictions,
    ) {}

    /**
     * @param  array<int, WebsiteOrderLine>  $lines  before any discount
     *
     * @throws WebsiteOrderRefused
     */
    public function apply(Website $website, WebsiteCouponClaim $claim, array $lines, CarbonImmutable $at): WebsiteCouponResult
    {
        // Staff stopped coupons for this customer's number, on every website (D137).
        if ($this->restrictions->restrictsCustomer($claim->customerMobile, RestrictedFeature::CouponUsage)) {
            throw WebsiteOrderRefused::couponRefused($claim->code, 'customer_restricted');
        }

        $coupon = $this->find($website, $claim);

        $this->assertOpen($coupon, $claim, $at);
        $this->assertUsesLeft($coupon, $website, $claim);

        $currency = $lines[0]->subtotal->currency;
        $subtotal = Money::zero($currency);

        foreach ($lines as $line) {
            $subtotal = $subtotal->plus($line->subtotal);
        }

        if ($coupon->currency_code !== $currency->value) {
            throw WebsiteOrderRefused::couponRefused($claim->code, 'unknown');
        }

        $minimum = $coupon->min_order_amount;

        if ($minimum !== null && $subtotal->lessThan($minimum)) {
            throw WebsiteOrderRefused::couponRefused($claim->code, 'minimum_order', ['minimum' => $minimum->jsonSerialize()]);
        }

        $qualifying = $this->qualifying($coupon, $lines);
        $base = Money::zero($currency);

        foreach ($qualifying as $amount) {
            $base = $base->plus($amount);
        }

        if (! $base->isPositive()) {
            throw WebsiteOrderRefused::couponRefused($claim->code, 'no_matching_items');
        }

        $discount = $this->amountOff($coupon, $base);

        if (! $discount->isPositive()) {
            throw WebsiteOrderRefused::couponRefused($claim->code, 'no_matching_items');
        }

        $shares = $this->shares($discount, $qualifying, count($lines));

        foreach ($lines as $position => $line) {
            if (! $shares[$position]->lessThan($line->subtotal)) {
                throw WebsiteOrderRefused::couponRefused($claim->code, 'too_large');
            }
        }

        return new WebsiteCouponResult($coupon, $discount, $shares);
    }

    /**
     * The sale with the coupon must still be worth making: no line under the
     * product's minimum selling price, and no loss on the order.
     *
     * @throws WebsiteOrderRefused
     */
    public function assertAffordable(Website $website, WebsiteCouponClaim $claim, WebsiteOrderQuote $quote): void
    {
        $account = $website->businessAccount;
        $package = $account->isNonConditional() ? $this->entitlements->activePackage($account)?->package : null;
        $left = Money::zero($quote->currency);

        foreach ($quote->lines as $line) {
            $net = $line->subtotal->minus($line->discount);

            if ($line->discount->isPositive() && $account->isNonConditional()) {
                $minimum = $this->priceRules->for($line->product, $package)->minimum;

                if ($minimum !== null && $net->lessThan($minimum->multipliedBy($line->quantity))) {
                    throw WebsiteOrderRefused::couponRefused($claim->code, 'too_large');
                }
            }

            $cost = $this->wholesalePrices->calculatedUnitPrice($line->product, $line->variant, $line->quantity)->multipliedBy($line->quantity);
            $left = $left->plus($net)->minus($line->includedTax())->minus($cost);
        }

        $goods = $quote->subtotal->minus($quote->discount)->minus($quote->tax->includedTotal());

        $cod = $claim->paymentMethod === 'cod';

        // The Platform fee in force, which this order would be under (D140).
        $left = $left->minus($this->platformFees->on($goods, PlatformFeeCategory::forPartnerSelling($cod ? PlatformFeeCategory::COD : PlatformFeeCategory::ONLINE)));

        if (! $cod && ! PaymentGatewayFee::customerPays($website)) {
            // Online, the Partner covers the payment gateway fee too (D54).
            $left = $left->minus(app(PaymentGatewayFee::class)->on($quote->total));
        }

        if ($left->isNegative()) {
            throw WebsiteOrderRefused::couponRefused($claim->code, 'too_large');
        }
    }

    /**
     * Whether this website has any coupon a customer could try.
     */
    public function offeredOn(Website $website): bool
    {
        return WebsiteCoupon::query()->where('website_id', $website->id)->usable()->exists();
    }

    /**
     * @throws WebsiteOrderRefused
     */
    protected function find(Website $website, WebsiteCouponClaim $claim): WebsiteCoupon
    {
        /** @var WebsiteCoupon|null $coupon */
        $coupon = WebsiteCoupon::query()
            ->where('website_id', $website->id)
            ->withCode($claim->code)
            ->when($claim->lock, fn ($query) => $query->lockForUpdate())
            ->first();

        return $coupon ?? throw WebsiteOrderRefused::couponRefused($claim->code, 'unknown');
    }

    /**
     * @throws WebsiteOrderRefused
     */
    protected function assertOpen(WebsiteCoupon $coupon, WebsiteCouponClaim $claim, CarbonImmutable $at): void
    {
        $reason = match (true) {
            ! $coupon->is_active => 'inactive',
            $coupon->starts_at !== null && $coupon->starts_at->greaterThan($at) => 'not_started',
            $coupon->expires_at !== null && $coupon->expires_at->lessThanOrEqualTo($at) => 'expired',
            default => null,
        };

        if ($reason !== null) {
            throw WebsiteOrderRefused::couponRefused($claim->code, $reason);
        }
    }

    /**
     * @throws WebsiteOrderRefused
     */
    protected function assertUsesLeft(WebsiteCoupon $coupon, Website $website, WebsiteCouponClaim $claim): void
    {
        if ($coupon->usage_limit !== null && $coupon->countedUses()->count() >= $coupon->usage_limit) {
            throw WebsiteOrderRefused::couponRefused($claim->code, 'used_up');
        }

        if ($coupon->usage_limit_per_customer === null || $claim->customerMobile === null) {
            return;
        }

        $customer = WebsiteCustomer::query()
            ->where('website_id', $website->id)
            ->where('mobile', $claim->customerMobile)
            ->value('id');

        if ($customer !== null
            && $coupon->countedUses()->where('website_customer_id', $customer)->count() >= $coupon->usage_limit_per_customer) {
            throw WebsiteOrderRefused::couponRefused($claim->code, 'customer_limit');
        }
    }

    /**
     * What the coupon counts of each line it covers, by position: the whole
     * line, or only as many pieces as `eligible_quantity` leaves.
     *
     * @param  array<int, WebsiteOrderLine>  $lines
     * @return array<int, Money>
     */
    protected function qualifying(WebsiteCoupon $coupon, array $lines): array
    {
        $covers = $this->covers($coupon);
        $left = $coupon->applies_to === WebsiteCouponScope::All ? null : $coupon->eligible_quantity;
        $amounts = [];

        foreach ($lines as $position => $line) {
            if (! $covers($line)) {
                continue;
            }

            $quantity = $left === null ? $line->quantity : min($line->quantity, $left);

            if ($quantity < 1) {
                break;
            }

            $left = $left === null ? null : $left - $quantity;
            $amounts[$position] = $line->unitPrice->multipliedBy($quantity);
        }

        return $amounts;
    }

    /**
     * @return callable(WebsiteOrderLine): bool
     */
    protected function covers(WebsiteCoupon $coupon): callable
    {
        if ($coupon->applies_to === WebsiteCouponScope::All) {
            return fn (WebsiteOrderLine $line): bool => true;
        }

        if ($coupon->applies_to === WebsiteCouponScope::Products) {
            $products = $coupon->products()->pluck('products.id')->all();

            return fn (WebsiteOrderLine $line): bool => in_array($line->product->id, $products, true);
        }

        if ($coupon->applies_to === WebsiteCouponScope::Brands) {
            $brands = $coupon->brands()->pluck('brands.id')->all();

            return fn (WebsiteOrderLine $line): bool => in_array($line->product->brand_id, $brands, true);
        }

        $categories = $coupon->categories()->pluck('categories.id')->all();

        if ($coupon->include_subcategories && $categories !== []) {
            $categories = [...$categories, ...Category::query()->whereIn('parent_id', $categories)->pluck('id')->all()];
        }

        return fn (WebsiteOrderLine $line): bool => in_array($line->product->category_id, $categories, true);
    }

    /**
     * A percentage is rounded down, so a discount is never a paisa more than
     * the rate says.
     */
    protected function amountOff(WebsiteCoupon $coupon, Money $base): Money
    {
        $discount = $coupon->type === WebsiteCouponType::Percent
            ? $base->percentage((string) $coupon->percent_off, RoundingMode::TowardsZero)
            : ($coupon->amount_off ?? Money::zero($base->currency));

        if ($discount->greaterThan($base)) {
            $discount = $base;
        }

        $maximum = $coupon->max_discount_amount;

        return $maximum !== null && $maximum->isPositive() && $discount->greaterThan($maximum) ? $maximum : $discount;
    }

    /**
     * The discount shared across the lines it covers, in proportion to what
     * counts of each; nothing off the others.
     *
     * @param  array<int, Money>  $qualifying
     * @return array<int, Money>
     */
    protected function shares(Money $discount, array $qualifying, int $lines): array
    {
        $shares = PriceWebsiteOrder::shareAmount($discount, $qualifying);
        $all = [];

        for ($position = 0; $position < $lines; $position++) {
            $all[$position] = $shares[$position] ?? Money::zero($discount->currency);
        }

        return $all;
    }
}
