<?php

namespace App\Domain\Order\Queries;

use App\Domain\Billing\Data\DeliveryChargeResolution;
use App\Domain\Billing\DeliveryWeightSettings;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Catalog\PurchasedProducts;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Order\Data\WebsiteCouponClaim;
use App\Domain\Order\Data\WebsiteOrderLine;
use App\Domain\Order\Data\WebsiteOrderQuote;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\ManualOrderPrice;
use App\Domain\Order\PartnerMargin;
use App\Domain\Order\WebsiteCouponDiscount;
use App\Domain\Package\Entitlements;
use App\Domain\Tax\Data\TaxBreakdown;
use App\Domain\Tax\Data\TaxCharge;
use App\Domain\Tax\Enums\TaxScope;
use App\Domain\Tax\TaxEngine;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What a website order costs, from the ERP's own data (contract §6.1, §6.1.1,
 * §17.3, P5-23, D12).
 *
 * **Nothing the storefront sends is a price.** For each line:
 *
 *   - the SKU must be sellable on this website — a published selection of an
 *     active product, the variation active, or the product itself when it has
 *     no variations — exactly the SKUs the inventory endpoint answers for. An
 *     order a Partner takes by hand is not held to the listing: it may name any
 *     product they are eligible to sell (D144, {@see ManualOrderPrice});
 *   - the product must still be eligible for the website's owner on the
 *     Partner Selling channel, and the quantity inside the product's bounds;
 *   - the price is the website's own selling price — the promotion while it
 *     applies, its window included ({@see WebsiteProduct::sellingPrice()}) —
 *     and is taxed per line at the rule in force for the product.
 *
 * Delivery is one charge per order, by the zone the delivery address is in and
 * what the order weighs ({@see OrderDeliveryCharges}, D37, D46), taxed as a fee. Without a delivery location the goods are priced and the
 * delivery is not: the quote says so, and placement refuses it. An address
 * with no resolvable district, or an area with no rate, is refused -- never
 * charged nothing. A coupon the partner made for this website takes its
 * discount off the lines it covers ({@see WebsiteCouponDiscount}, D44). The
 * customer is a consumer, never a business account, so no account's tax
 * exemption applies.
 */
class PriceWebsiteOrder
{
    /** How often the most a Partner may give is priced again to settle its last paisa. */
    private const int LIMIT_ATTEMPTS = 5;

    public function __construct(
        protected ProductEligibility $eligibility,
        protected PurchasedProducts $purchased,
        protected OrderDeliveryCharges $deliveryCharges,
        protected DeliveryWeightSettings $weights,
        protected TaxEngine $tax,
        protected WebsiteCouponDiscount $coupons,
        protected PartnerMargin $margin,
        protected ManualOrderPrice $manualPrices,
        protected Entitlements $entitlements,
    ) {}

    /**
     * @param  array<int, array{sku: string, quantity: int}>  $items
     * @param  Money|null  $discount  a seller's discount on the goods, shared across the lines; none for a storefront's own order
     * @param  WebsiteCouponClaim|null  $coupon  a coupon code the customer typed; never together with a seller's discount
     * @param  BdLocation|AddressArea|null  $deliveryLocation  where the order goes (an area, or any older place at or below its district); null prices the goods only
     * @param  bool  $wholeCatalogue  an order the Partner takes by hand: any product they are eligible to sell, listed on the website or not (D144)
     *
     * @throws WebsiteOrderRefused
     */
    public function quote(Website $website, array $items, ?CarbonImmutable $at = null, ?Money $discount = null, BdLocation|AddressArea|null $deliveryLocation = null, ?WebsiteCouponClaim $coupon = null, ?string $paymentMethod = null, bool $wholeCatalogue = false): WebsiteOrderQuote
    {
        $at ??= CarbonImmutable::now();
        $currency = Currency::tryFrom($website->currency_code) ?? Currency::BDT;

        $lines = [];
        $subtotal = Money::zero($currency);

        foreach (array_values($items) as $item) {
            $line = $this->line($website, $item['sku'], $item['quantity'], $currency, $at, $wholeCatalogue);

            $lines[] = $line;
            $subtotal = $subtotal->plus($line->subtotal);
        }

        $undiscounted = $lines;

        // A discount the seller gives: shared across the lines exactly, and each
        // line is taxed on what is left of it.
        $discount ??= Money::zero($currency);
        $couponResult = null;
        $wholeOrderOff = false;

        if ($coupon !== null) {
            if ($discount->isPositive()) {
                throw WebsiteOrderRefused::couponRefused($coupon->code, 'too_large');
            }

            $couponResult = $this->coupons->apply($website, $coupon, $lines, $at);
            $discount = $couponResult->discount;

            foreach ($lines as $position => $line) {
                $share = $couponResult->shares[$position];
                $lines[$position] = $share->isZero() ? $line : $this->discounted($line, $share, $at);
            }
        } elseif ($discount->isPositive()) {
            if ($discount->currency !== $currency) {
                throw WebsiteOrderRefused::discountTooLarge();
            }

            // As much as the goods cost or more cannot be shared across them:
            // refused below, with the most that may be given.
            $wholeOrderOff = ! $discount->lessThan($subtotal);
            $lines = $wholeOrderOff ? $lines : $this->sharedAcross($discount, $lines, $at);
        }

        // One delivery charge per order, by the address's zone, plus the zone's
        // extra per kilogram on a heavy order (D37, D46).
        $deliveryCharge = null;

        if ($lines !== [] && $deliveryLocation !== null) {
            try {
                $deliveryCharge = $this->deliveryCharges->forLocation($deliveryLocation, $currency, $at, $this->weightOf($lines));
            } catch (DeliveryChargeRefused $refused) {
                throw WebsiteOrderRefused::fromDeliveryCharge($refused);
            }
        }

        $delivery = $deliveryCharge === null ? Money::zero($currency) : $deliveryCharge->amount;

        $deliveryTax = $this->tax->charge(
            amount: $delivery,
            at: $at,
            scope: TaxScope::Fee,
            scopeValue: OrderDeliveryCharges::taxScopeValue(),
        );

        $build = fn (array $lines, Money $discount): WebsiteOrderQuote => $this->assembled(
            $lines, $currency, $subtotal, $discount, $delivery, $deliveryTax, $deliveryCharge, $couponResult?->coupon,
        );

        $quote = $build($lines, $discount);

        if ($coupon === null && $discount->isPositive() && ($wholeOrderOff || ! $this->margin->covers($website, $quote, $paymentMethod ?? 'cod'))) {
            throw WebsiteOrderRefused::discountAboveMargin($this->discountLimit(
                $website,
                $build($undiscounted, Money::zero($currency)),
                $paymentMethod ?? 'cod',
                fn (Money $smaller) => $build($this->sharedAcross($smaller, $undiscounted, $at), $smaller),
            ));
        }

        if ($coupon !== null) {
            $this->coupons->assertAffordable($website, $coupon, $quote);
        }

        /*
         * Paid online, the order carries the payment gateway fee instead of the
         * cash-on-delivery charge (D54): its rate and payer are frozen on the
         * quote, and when this storefront has its customers cover it, it is in
         * the total they pay. Cash on delivery (or no method yet) carries none.
         */
        if ($paymentMethod !== null && $paymentMethod !== 'cod') {
            $quote = $quote->withPaymentFee(app(PaymentGatewayFee::class)->percent(), PaymentGatewayFee::customerPays($website));
        }

        return $quote;
    }

    /**
     * The most a Partner may take off by hand. Worked out from the
     * order priced without a discount and with half its goods off, then priced
     * once more: sharing it across the lines and taxing them can round against
     * it by a paisa or two, and what they are told must be what is accepted.
     *
     * @param  callable(Money): WebsiteOrderQuote  $discountedBy
     */
    protected function discountLimit(Website $website, WebsiteOrderQuote $without, string $paymentMethod, callable $discountedBy): Money
    {
        $half = $without->subtotal->dividedBy(2);

        if (! $half->isPositive()) {
            return $half;
        }

        $limit = $this->margin->limit($website, $without, $discountedBy($half), $paymentMethod);
        $paisa = Money::fromDecimal($limit->currency->smallestUnit(), $limit->currency);

        for ($attempt = 0; $attempt < self::LIMIT_ATTEMPTS && $limit->isPositive(); $attempt++) {
            if ($this->margin->covers($website, $discountedBy($limit), $paymentMethod)) {
                return $limit;
            }

            $limit = $limit->minus($paisa);
        }

        return Money::zero($limit->currency);
    }

    /**
     * A discount shared across the lines exactly, each taxed on what is left of it.
     *
     * @param  array<int, WebsiteOrderLine>  $lines
     * @return array<int, WebsiteOrderLine>
     *
     * @throws WebsiteOrderRefused
     */
    protected function sharedAcross(Money $discount, array $lines, CarbonImmutable $at): array
    {
        $shares = self::shareAmount($discount, array_map(fn (WebsiteOrderLine $line) => $line->subtotal, $lines));

        foreach ($lines as $position => $line) {
            $lines[$position] = $shares[$position]->isZero() ? $line : $this->discounted($line, $shares[$position], $at);
        }

        return $lines;
    }

    /**
     * @param  array<int, WebsiteOrderLine>  $lines
     */
    protected function assembled(array $lines, Currency $currency, Money $subtotal, Money $discount, Money $delivery, TaxCharge $deliveryTax, ?DeliveryChargeResolution $deliveryCharge, ?WebsiteCoupon $coupon): WebsiteOrderQuote
    {
        $tax = TaxBreakdown::of([...array_map(fn (WebsiteOrderLine $line) => $line->tax, $lines), $deliveryTax], $currency);

        return new WebsiteOrderQuote(
            lines: $lines,
            currency: $currency,
            subtotal: $subtotal,
            discount: $discount,
            delivery: $delivery,
            deliveryTax: $deliveryTax,
            tax: $tax,
            total: $subtotal->minus($discount)->plus($delivery)->plus($tax->addedTotal()),
            deliveryCharge: $deliveryCharge,
            coupon: $coupon,
        );
    }

    /**
     * An amended order priced again (D38, D40): the same tax, discount sharing
     * and delivery tax as {@see quote()}, but each line's unit price is given.
     *
     * A line staff kept from the order (`selection` given) keeps its frozen
     * price unless staff set another, and is not held to today's listing — the
     * sale already happened. A line staff add (`selection` null) must be one the
     * website sells today, at its selling price unless staff set another.
     * Delivery is the order's own amount, not looked up again: its area was
     * frozen when the order was placed.
     *
     * @param  list<array{sku: string, quantity: int, unit_price: Money|null, kept: array{selection: WebsiteProduct|null, product: Product, variant: ProductVariant|null}|null}>  $items
     * @param  array<int, Money>|null  $discountWeights  by line position: how a coupon's discount was shared before, so it stays on the lines it was given for (D44)
     * @param  bool  $wholeCatalogue  an order the Partner took by hand: an added product need not be listed on the website (D144)
     *
     * @throws WebsiteOrderRefused
     */
    public function requote(Website $website, array $items, Money $discount, Money $delivery, CarbonImmutable $taxAt, ?CarbonImmutable $at = null, ?array $discountWeights = null, bool $wholeCatalogue = false): WebsiteOrderQuote
    {
        $at ??= CarbonImmutable::now();
        $currency = Currency::tryFrom($website->currency_code) ?? Currency::BDT;
        $lines = [];
        $subtotal = Money::zero($currency);

        foreach ($items as $item) {
            $kept = $item['kept'];

            if ($kept === null) {
                $line = $this->line($website, $item['sku'], $item['quantity'], $currency, $at, $wholeCatalogue);
            } else {
                $line = $this->priced($kept['selection'], $kept['product'], $kept['variant'], $item['sku'], $item['quantity'], $item['unit_price'] ?? throw WebsiteOrderRefused::productUnavailable($item['sku']), $taxAt);
            }

            if ($item['unit_price'] !== null && ! $item['unit_price']->equals($line->unitPrice)) {
                $line = $this->priced($line->selection, $line->product, $line->variant, $line->sku, $line->quantity, $item['unit_price'], $taxAt);
            }

            if (! $line->unitPrice->isPositive() || $line->unitPrice->currency !== $currency) {
                throw WebsiteOrderRefused::productUnavailable($line->sku);
            }

            $lines[] = $line;
            $subtotal = $subtotal->plus($line->subtotal);
        }

        if ($discount->isPositive()) {
            if ($discount->currency !== $currency || ! $discount->lessThan($subtotal)) {
                throw WebsiteOrderRefused::discountTooLarge();
            }

            $shares = $this->sharesAsBefore($discount, $lines, $discountWeights)
                ?? self::shareAmount($discount, array_map(fn (WebsiteOrderLine $line) => $line->subtotal, $lines));

            foreach ($lines as $position => $line) {
                $lines[$position] = $shares[$position]->isZero() ? $line : $this->discounted($line, $shares[$position], $taxAt);
            }
        }

        $deliveryTax = $this->tax->charge(amount: $delivery, at: $taxAt, scope: TaxScope::Fee, scopeValue: OrderDeliveryCharges::taxScopeValue());
        $tax = TaxBreakdown::of([...array_map(fn (WebsiteOrderLine $line) => $line->tax, $lines), $deliveryTax], $currency);

        return new WebsiteOrderQuote(
            lines: $lines,
            currency: $currency,
            subtotal: $subtotal,
            discount: $discount,
            delivery: $delivery,
            deliveryTax: $deliveryTax,
            tax: $tax,
            total: $subtotal->minus($discount)->plus($delivery)->plus($tax->addedTotal()),
        );
    }

    /**
     * What the order weighs: each product's own weight times its quantity. A
     * product with none recorded counts as what staff set for such products.
     *
     * @param  array<int, WebsiteOrderLine>  $lines
     */
    protected function weightOf(array $lines): int
    {
        $grams = 0;

        foreach ($lines as $line) {
            $each = ($line->variant ?? $line->product)->logistics()->unitWeightGrams() ?? $this->weights->defaultItemGrams();
            $grams += $line->quantity * max(0, $each);
        }

        return $grams;
    }

    protected function priced(?WebsiteProduct $selection, Product $product, ?ProductVariant $variant, string $sku, int $quantity, Money $unitPrice, CarbonImmutable $at): WebsiteOrderLine
    {
        $subtotal = $unitPrice->multipliedBy($quantity);

        return new WebsiteOrderLine(
            selection: $selection,
            product: $product,
            variant: $variant,
            sku: $sku,
            quantity: $quantity,
            unitPrice: $unitPrice,
            subtotal: $subtotal,
            discount: Money::zero($subtotal->currency),
            tax: $this->tax->chargeGoods(amount: $subtotal, productSku: $product->sku, categorySlugs: $this->categorySlugs($product), at: $at),
        );
    }

    /**
     * @throws WebsiteOrderRefused
     */
    protected function line(Website $website, string $sku, int $quantity, Currency $currency, CarbonImmutable $at, bool $wholeCatalogue = false): WebsiteOrderLine
    {
        [$product, $variant] = $this->resolve($sku);

        if ($product === null) {
            throw WebsiteOrderRefused::productUnavailable($sku);
        }

        /** @var WebsiteProduct|null $selection */
        $selection = WebsiteProduct::query()
            ->where('website_id', $website->id)
            ->where('product_id', $product->id)
            ->when(! $wholeCatalogue, fn ($query) => $query->published())
            ->first();

        // At the quote's own instant, so a flash deal's edge cannot fall
        // between two lines of one order (C4).
        $price = $wholeCatalogue
            ? $this->manualPrices->for($product, $variant, $selection, $this->entitlements->activePackage($website->businessAccount)?->package, $at)
            : $selection?->sellingPrice($at);

        if ($price === null || $price->currency !== $currency || ! $price->isPositive()
            || ! $this->eligibility->isEligible($product, $website->businessAccount, SalesChannel::PartnerSelling)
            // Only what the owner may sell: the same answer the catalogue gives.
            || ! $this->purchased->maySell($website->businessAccount, $product)) {
            throw WebsiteOrderRefused::productUnavailable($sku);
        }

        if (! $product->acceptsQuantity($quantity)) {
            throw WebsiteOrderRefused::quantityNotAllowed($sku, $quantity, $product->min_order_quantity, $product->max_order_quantity);
        }

        $subtotal = $price->multipliedBy($quantity);

        $charge = $this->tax->chargeGoods(
            amount: $subtotal,
            productSku: $product->sku,
            categorySlugs: $this->categorySlugs($product),
            at: $at,
        );

        return new WebsiteOrderLine(
            selection: $selection,
            product: $product,
            variant: $variant,
            sku: $variant !== null ? $variant->sku : $product->sku,
            quantity: $quantity,
            unitPrice: $price,
            subtotal: $subtotal,
            discount: Money::zero($currency),
            tax: $charge,
        );
    }

    /**
     * The line with its share of the order discount taken off, and its tax
     * worked out again on what is left.
     *
     * @throws WebsiteOrderRefused
     */
    protected function discounted(WebsiteOrderLine $line, Money $share, CarbonImmutable $at): WebsiteOrderLine
    {
        $net = $line->subtotal->minus($share);

        if (! $net->isPositive()) {
            throw WebsiteOrderRefused::discountTooLarge();
        }

        return new WebsiteOrderLine(
            selection: $line->selection,
            product: $line->product,
            variant: $line->variant,
            sku: $line->sku,
            quantity: $line->quantity,
            unitPrice: $line->unitPrice,
            subtotal: $line->subtotal,
            discount: $share,
            tax: $this->tax->chargeGoods(
                amount: $net,
                productSku: $line->product->sku,
                categorySlugs: $this->categorySlugs($line->product),
                at: $at,
            ),
        );
    }

    /**
     * An amount shared across the lines in proportion to what each costs, with
     * the shares adding back to it exactly ({@see Money::allocate()}).
     *
     * @param  array<int, Money>  $lineTotals
     * @return array<int, Money> under the same keys
     */
    public static function shareAmount(Money $discount, array $lineTotals): array
    {
        $weights = array_map(fn (Money $total) => (int) bcdiv($total->toDecimal(), $total->currency->smallestUnit(), 0), $lineTotals);

        // Money::allocate multiplies the amount by each weight: past what an
        // integer holds, weigh in coarser parts of the subtotal instead.
        $sum = array_sum($weights);
        $units = (int) bcdiv($discount->toDecimal(), $discount->currency->smallestUnit(), 0);

        if ($units > intdiv(PHP_INT_MAX, max(1, $sum))) {
            $step = intdiv($sum, 1_000_000) + 1;
            $weights = array_map(fn (int $weight) => intdiv($weight, $step), $weights);
        }

        $shares = [];

        foreach ($discount->allocate($weights) as $position => $share) {
            $shares[(int) $position] = $share;
        }

        return $shares;
    }

    /**
     * A discount kept on the lines it was given for, in the proportion it was
     * first shared in; null when there is no such proportion, or a line can no
     * longer carry its part.
     *
     * @param  array<int, WebsiteOrderLine>  $lines
     * @param  array<int, Money>|null  $weights
     * @return array<int, Money>|null
     */
    protected function sharesAsBefore(Money $discount, array $lines, ?array $weights): ?array
    {
        $weights = array_filter($weights ?? [], fn (Money $weight) => $weight->isPositive());

        if ($weights === []) {
            return null;
        }

        $given = self::shareAmount($discount, $weights);
        $shares = [];

        foreach ($lines as $position => $line) {
            $shares[$position] = $given[$position] ?? Money::zero($discount->currency);

            if (! $shares[$position]->lessThan($line->subtotal)) {
                return null;
            }
        }

        return $shares;
    }

    /**
     * The product and variation a SKU names, when it names something sellable:
     * an active variation, or a product with no variations at all.
     *
     * @return array{0: Product|null, 1: ProductVariant|null}
     */
    protected function resolve(string $sku): array
    {
        $normalised = mb_strtoupper(trim($sku));

        /** @var ProductVariant|null $variant */
        $variant = ProductVariant::query()
            ->whereRaw('upper(sku) = ?', [$normalised])
            ->where('is_active', true)
            ->with('product')
            ->first();

        if ($variant !== null) {
            return [$variant->product, $variant];
        }

        /** @var Product|null $product */
        $product = Product::query()
            ->whereRaw('upper(sku) = ?', [$normalised])
            ->whereDoesntHave('variants')
            ->first();

        return [$product, null];
    }

    /**
     * The product's category, then the one above it, for tax rules that name a
     * category by its slug.
     *
     * @return array<int, string>
     */
    protected function categorySlugs(Product $product): array
    {
        $category = $product->category;

        return array_values(array_filter([$category->slug, $category->parent?->slug]));
    }
}
