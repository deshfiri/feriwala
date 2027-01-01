<?php

namespace App\Domain\Wholesale\Queries;

use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\UserAddress;
use App\Domain\Billing\CouponFinder;
use App\Domain\Billing\CouponValidator;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\DeliveryChargeResolution;
use App\Domain\Billing\Data\WholesaleLine;
use App\Domain\Billing\Data\WholesalePurchase;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
use App\Domain\Catalog\Models\Product;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\PlatformFee\Data\PlatformFeeCharge;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\Tax\Data\TaxBreakdown;
use App\Domain\Tax\Data\TaxCharge;
use App\Domain\Tax\Enums\TaxScope;
use App\Domain\Tax\TaxEngine;
use App\Domain\Wholesale\Data\CartLineQuote;
use App\Domain\Wholesale\Data\CartQuote;
use App\Domain\Wholesale\Data\CheckoutLineCharge;
use App\Domain\Wholesale\Data\CheckoutQuote;
use App\Domain\Wholesale\Models\Cart;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Price a wholesale checkout on the server, every time (§14, §36.1).
 *
 * Built only on the services that own each answer, so there is one of each:
 *
 *   - **goods** — {@see PriceCart}: eligibility, variation, quantity, stock and
 *     the unit price at quantity;
 *   - **discount** — {@see CouponValidator}, checked again against the subtotal
 *     just priced, so a code that has since expired, run out or stopped
 *     qualifying simply stops taking anything off, and says why;
 *   - **delivery** — {@see WholesaleDeliveryCharge}, by the delivery address's zone
 *     and the order's weight (D160). Where it cannot be worked out the checkout
 *     says so and cannot be confirmed; it is never quietly nothing;
 *   - **tax** — {@see TaxEngine}, per line on what the line costs after its share
 *     of the discount, and on the delivery charge;
 *   - **Platform fee** — {@see PlatformFeeRates}, on the goods after their discount
 *     and without any tax inside their price, never on delivery (D140).
 *
 * Tax exclusive of the price is added to the total; tax inclusive in it is shown
 * and never added again.
 */
class PriceCheckout
{
    public function __construct(
        protected PriceCart $pricing,
        protected CouponValidator $coupons,
        protected WholesaleDeliveryCharge $deliveries,
        protected TaxEngine $tax,
        protected CouponFinder $finder,
        protected PlatformFeeRates $platformFees,
    ) {}

    public function quote(?Cart $cart, BusinessAccount $account, ?CarbonImmutable $at = null): CheckoutQuote
    {
        $at ??= CarbonImmutable::now();

        $goods = $this->pricing->quote($cart, $account);
        $currency = $goods->subtotal->currency;

        /** @var array<int, array{0: CartLineQuote, 1: Money}> $sold */
        $sold = [];

        foreach ($goods->lines as $line) {
            if ($line->isPurchasable() && $line->lineTotal !== null) {
                $sold[] = [$line, $line->lineTotal];
            }
        }

        // Kept at Banij Warehouse, nothing is delivered, so there is no delivery
        // charge (2026-12-14). Delivered unless the Partner chooses to store it,
        // as every purchase was before the choice existed.
        $destination = $cart === null ? null : WholesaleDestination::resolveFor($cart->destination, $account);
        $shipping = $this->addressOf($cart, AddressType::Shipping);
        [$deliveryCharge, $deliveryProblem] = $this->deliveryOf($sold, $destination, $shipping, $currency, $at);
        $delivery = $deliveryCharge === null ? Money::zero($currency) : $deliveryCharge->amount;

        // The coupon typed, or with none the best that applies itself, unless
        // the partner removed it (D124). Worked out line by line.
        $purchase = $this->purchase($sold, $delivery, $currency);
        $coupon = match (true) {
            $cart?->coupon_code !== null => $this->coupons->validateForWholesale($cart->coupon_code, $account, $purchase, $at),
            $cart !== null && ! $cart->coupon_off && $sold !== [] => $this->finder->bestForWholesale($account, $purchase, $at),
            default => null,
        };

        $accepted = $coupon !== null && $coupon->isAccepted && $coupon->discount !== null;
        $deliveryDiscount = $accepted ? $coupon->deliveryDiscount : null;
        $discount = $accepted ? ($coupon->productDiscount() ?? Money::zero($currency)) : Money::zero($currency);
        $delivery = $deliveryDiscount === null ? $delivery : $delivery->minus($deliveryDiscount);

        $charges = [];
        $lineCharges = [];
        $shares = [];
        $products = Money::zero($currency);
        foreach ($sold as $index => [$line, $lineTotal]) {
            // Each line's own share, within its own profit room; none on a line the coupon is not for.
            $share = $accepted ? ($coupon->allocation[$this->lineKey($line)] ?? Money::zero($currency)) : Money::zero($currency);
            $shares[$index] = $share;
            $net = $lineTotal->minus($share);

            $charge = $this->taxOn($line, $net->isNegative() ? Money::zero($currency) : $net, $account, $at);

            $charges[] = $charge;
            $lineCharges[] = new CheckoutLineCharge($line, $shares[$index], $charge);
            $products = $products->plus($charge->net);
        }

        $deliveryTax = $this->tax->charge(
            amount: $delivery,
            account: $account,
            at: $at,
            scope: TaxScope::Fee,
            scopeValue: FeeType::WholesaleDelivery->value,
        );

        $charges[] = $deliveryTax;

        $tax = TaxBreakdown::of($charges, $currency);
        $platformFee = $this->platformFees->charge($products, PlatformFeeCategory::Wholesale);

        return new CheckoutQuote(
            cart: $goods,
            coupon: $coupon,
            discount: $discount,
            delivery: $delivery,
            tax: $tax,
            total: $goods->subtotal->minus($discount)->plus($delivery)->plus($tax->addedTotal())->plus($platformFee->amount),
            platformFee: $platformFee,
            billingAddress: $this->addressOf($cart, AddressType::Billing),
            shippingAddress: $shipping,
            lineCharges: $lineCharges,
            deliveryTax: $deliveryTax,
            destination: $destination,
            deliveryDiscount: $deliveryDiscount !== null && $deliveryDiscount->isPositive() ? $deliveryDiscount : null,
            deliveryCharge: $deliveryCharge,
            deliveryProblem: $deliveryProblem,
        );
    }

    /**
     * What delivering the purchase costs, or why that cannot be said: its
     * address is in no area Banij knows, or its zone has no rate. Neither when
     * nothing is delivered, or no delivery address is given yet.
     *
     * @param  array<int, array{0: CartLineQuote, 1: Money}>  $sold
     * @return array{0: DeliveryChargeResolution|null, 1: string|null} the charge, and a {@see DeliveryChargeRefused} reason
     */
    protected function deliveryOf(array $sold, ?WholesaleDestination $destination, ?UserAddress $shipping, Currency $currency, CarbonImmutable $at): array
    {
        if ($sold === [] || $shipping === null || $destination === WholesaleDestination::Warehouse) {
            return [null, null];
        }

        try {
            return [$this->deliveries->forAddress($shipping, array_column($sold, 0), $currency, $at), null];
        } catch (DeliveryChargeRefused $refused) {
            return [null, $refused->reason];
        }
    }

    protected function addressOf(?Cart $cart, AddressType $type): ?UserAddress
    {
        return $cart === null ? null : UserAddress::query()->currentFor($cart->user_id, $type)->first();
    }

    /**
     * The Platform fee on a cart as it stands (D140): on every line its subtotal counts, as
     * the checkout works it out, but before any coupon, which is only taken off there.
     */
    public function feeOnCart(CartQuote $cart, BusinessAccount $account, ?CarbonImmutable $at = null): PlatformFeeCharge
    {
        $at ??= CarbonImmutable::now();
        $products = $cart->subtotal;

        // Tax inside a price is not goods. With none in force, the prices are.
        if ($this->tax->isInAnyPrice($at)) {
            $products = Money::zero($products->currency);

            foreach ($cart->lines as $line) {
                $products = $line->lineTotal === null ? $products : $products->plus($this->taxOn($line, $line->lineTotal, $account, $at)->net);
            }
        }

        return $this->platformFees->charge($products, PlatformFeeCategory::Wholesale);
    }

    /**
     * Check a code against this cart as it would be checked out now (D124),
     * without keeping it. Nothing is reserved.
     */
    public function tryCoupon(Cart $cart, BusinessAccount $account, string $code, ?CarbonImmutable $at = null): CouponOutcome
    {
        $at ??= CarbonImmutable::now();
        $goods = $this->pricing->quote($cart, $account);
        $currency = $goods->subtotal->currency;
        $sold = [];

        foreach ($goods->lines as $line) {
            if ($line->isPurchasable() && $line->lineTotal !== null) {
                $sold[] = [$line, $line->lineTotal];
            }
        }

        [$delivery] = $this->deliveryOf($sold, WholesaleDestination::resolveFor($cart->destination, $account), $this->addressOf($cart, AddressType::Shipping), $currency, $at);

        return $this->coupons->validateForWholesale($code, $account, $this->purchase($sold, $delivery->amount ?? Money::zero($currency), $currency), $at);
    }

    /**
     * The checkout as a coupon sees it: each line that can be bought, by the
     * cart line's own id, and the delivery charge.
     *
     * @param  array<int, array{0: CartLineQuote, 1: Money}>  $sold
     */
    protected function purchase(array $sold, Money $delivery, Currency $currency): WholesalePurchase
    {
        return new WholesalePurchase(
            lines: array_values(array_map(fn (array $one) => new WholesaleLine(
                key: $this->lineKey($one[0]),
                product: $one[0]->item->product,
                variant: $one[0]->item->variant,
                quantity: $one[0]->item->quantity,
                unitPrice: $one[0]->unitPrice ?? $one[1],
                lineTotal: $one[1],
            ), $sold)),
            delivery: $delivery,
            currency: $currency,
        );
    }

    protected function taxOn(CartLineQuote $line, Money $amount, BusinessAccount $account, CarbonImmutable $at): TaxCharge
    {
        $product = $line->item->product;

        return $this->tax->chargeGoods(
            amount: $amount,
            productSku: $product->sku,
            categorySlugs: $this->categorySlugs($product),
            account: $account,
            at: $at,
        );
    }

    protected function lineKey(CartLineQuote $line): string
    {
        return 'cart:'.$line->item->public_id;
    }

    /**
     * The product's category, then the category above it, for tax rules that
     * name a category by its slug.
     *
     * @return array<int, string>
     */
    protected function categorySlugs(Product $product): array
    {
        $category = $product->category;

        return array_values(array_filter([$category->slug, $category->parent?->slug]));
    }
}
