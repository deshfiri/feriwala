<?php

namespace App\Domain\Order\Queries;

use App\Domain\Billing\Data\WholesaleLine;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\WholesaleChangeLine;
use App\Domain\Order\Data\WholesaleChangeQuote;
use App\Domain\Order\Enums\RevisionLineChange;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\WholesalePlatformFee;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Tax\Data\TaxCharge;
use App\Domain\Tax\Enums\TaxScope;
use App\Domain\Tax\TaxEngine;
use App\Domain\Wholesale\Data\WholesaleMinimumRules;
use App\Domain\Wholesale\DiscountShares;
use App\Domain\Wholesale\WholesaleCouponRevaluation;
use App\Domain\Wholesale\WholesaleOrderRequirements;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * What a change to a paid wholesale order comes to, worked out on the server
 * from what was asked (D71). Reads only.
 *
 *   - **Units already bought keep the price they were bought at.** Taking some
 *     away takes away exactly what was paid for them, their share of the order
 *     discount with them — never today's catalogue price.
 *   - **Units added are bought today**, at the wholesale price for the quantity
 *     the order will then hold. Where that is not the price the line was bought
 *     at, they are a line of their own, so nobody buys more at an old price and
 *     nobody pays a new one for what they already have.
 *   - **A price, the discount, the delivery charge and an additional charge are
 *     staff's to set**, never the business's.
 *   - **The Platform fee follows the products**, at the rate the order was placed at
 *     ({@see WholesalePlatformFee}): a delivery or an additional charge changed by
 *     itself leaves it as it is (D140).
 *   - **The delivery charge follows the quantity and the address** unless staff
 *     typed one ({@see DeliveryAfterChange}, D161).
 *   - Tax is charged on changed lines at the rules in force when the order was
 *     placed. An additional charge is not taxed.
 */
class PriceWholesaleChange
{
    public function __construct(
        protected WholesalePriceResolver $prices,
        protected ProductEligibility $eligibility,
        protected TaxEngine $tax,
        protected WholesaleOrderRequirements $requirements,
        protected WholesaleCouponRevaluation $coupons,
        protected WholesalePlatformFee $platformFee,
        protected DeliveryAfterChange $deliveryAfter,
    ) {}

    /**
     * @param  array<string, mixed>|null  $address  the delivery address as it would be; null when it is not changed
     *
     * @throws OrderRevisionRefused
     */
    public function handle(Order $order, OrderAmendment $request, bool $byAccount, ?array $address = null): WholesaleChangeQuote
    {
        $currency = Currency::from($order->currency_code);
        $zero = Money::zero($currency);
        $items = $order->items()
            ->with(['product.category.parent', 'product.variants:id,product_id,sku,is_active', 'variant.values.attribute'])
            ->orderBy('line_number')
            ->get()
            ->keyBy('public_id');

        $entries = $request->lines === null
            ? array_values($items->map(fn (OrderItem $item) => $this->kept($item))->all())
            : $this->lines($order, $request->lines, $items, $currency, $byAccount);

        if (array_filter($entries, fn (array $entry) => $entry['change'] !== RevisionLineChange::Removed) === []) {
            throw OrderRevisionRefused::because('no_lines', 'lines');
        }

        $this->holdToMinimums($order, $entries, $currency);

        $couponDiscount = null;

        if ($request->discount !== null) {
            $entries = $this->shareDiscount($entries, $this->amount($request->discount, $currency, 'discount'));
        } elseif ($request->lines !== null) {
            // The order's coupon, worked out again on the changed lines under
            // its own saved terms and today's costs (D124).
            $revalued = $this->coupons->revalue($order, $this->couponLines($entries, $currency));

            if ($revalued !== null) {
                $entries = $this->withCouponShares($entries, $revalued['shares'], $currency);
                $couponDiscount = $revalued['total'];
            }
        }

        $at = $order->placed_at;
        $entries = array_map(fn (array $entry) => $this->taxed($entry, $order, $at), $entries);

        // Delivery's own tax is what the order's lines do not account for.
        $lineTax = $items->reduce(fn (Money $sum, OrderItem $item) => $sum->plus($item->tax), $zero);
        $lineTaxIncluded = $items->reduce(fn (Money $sum, OrderItem $item) => $sum->plus($item->tax_included), $zero);
        $deliveryTax = $order->tax->minus($lineTax);
        $deliveryTaxIncluded = $order->tax_included->minus($lineTaxIncluded);
        $recalculated = $request->delivery !== null ? null : $this->deliveryAfter->for(
            $order,
            $address,
            $request->lines === null ? null : $this->deliveryAfter->weigh($this->goods($entries)),
        );
        $delivery = $request->delivery === null
            ? ($recalculated->amount ?? $order->delivery)
            : $this->amount($request->delivery, $currency, 'delivery');

        if (! $delivery->equals($order->delivery)) {
            $charge = $this->tax->charge(
                amount: $delivery,
                account: $order->businessAccount,
                at: $at,
                scope: TaxScope::Fee,
                scopeValue: FeeType::WholesaleDelivery->value,
            );
            $deliveryTax = $charge->mode->isInclusive() ? $zero : $charge->tax;
            $deliveryTaxIncluded = $charge->mode->isInclusive() ? $charge->tax : $zero;
        }

        [$extra, $extraLabel] = $this->extraCharge($order, $request, $currency);

        $subtotal = $zero;
        $discount = $zero;
        $tax = $deliveryTax;
        $taxIncluded = $deliveryTaxIncluded;

        foreach ($entries as $entry) {
            if ($entry['change'] === RevisionLineChange::Removed) {
                continue;
            }

            $line = $entry['line'];
            $item = $entry['item'];
            $subtotal = $subtotal->plus($line->subtotal ?? $item->line_subtotal ?? $zero);
            $discount = $discount->plus($line->discount ?? $item->discount ?? $zero);
            $tax = $tax->plus($line?->addedTax() ?? $item->tax ?? $zero);
            $taxIncluded = $taxIncluded->plus($line?->includedTax() ?? $item->tax_included ?? $zero);
        }

        // The products after their discount, without the tax inside their price.
        $products = $subtotal->minus($discount)->minus($taxIncluded->minus($deliveryTaxIncluded));
        $platformFee = $this->platformFee->on($order, $products);

        return new WholesaleChangeQuote(
            // As it stands now: the order itself is about to become what it is changed to.
            before: clone $order,
            entries: $entries,
            subtotal: $subtotal,
            discount: $discount,
            delivery: $delivery,
            extraCharge: $extra,
            extraChargeLabel: $extraLabel,
            tax: $tax,
            taxIncluded: $taxIncluded,
            products: $products,
            platformFee: $platformFee,
            total: $subtotal->minus($discount)->plus($delivery)->plus($tax)->plus($order->cod_fee)->plus($order->payment_fee)->plus($extra)->plus($platformFee),
            couponDiscount: $couponDiscount,
            recalculated: $recalculated,
        );
    }

    /**
     * What the changed order holds, to weigh it.
     *
     * @param  list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>  $entries
     * @return list<array{0: Product|ProductVariant|null, 1: int}>
     */
    protected function goods(array $entries): array
    {
        $goods = [];

        foreach ($entries as $entry) {
            if ($entry['change'] === RevisionLineChange::Removed) {
                continue;
            }

            $line = $entry['line'];
            $item = $entry['item'];
            $goods[] = $line !== null
                ? [$line->variant ?? $line->product, $line->quantity]
                : [$item->variant ?? $item?->product, $item->quantity ?? 0];
        }

        return $goods;
    }

    /**
     * The changed order's lines as the coupon sees them, keyed by position.
     *
     * @param  list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>  $entries
     * @return list<WholesaleLine>
     */
    protected function couponLines(array $entries, Currency $currency): array
    {
        $lines = [];

        foreach ($entries as $position => $entry) {
            if ($entry['change'] === RevisionLineChange::Removed) {
                continue;
            }

            $line = $entry['line'];
            $item = $entry['item'];
            $product = $line->product ?? $item?->product;

            if ($product === null) {
                continue;
            }

            $quantity = $line->quantity ?? $item->quantity ?? 0;
            $unitPrice = $line->unitPrice ?? $item->unit_price ?? Money::zero($currency);

            $lines[] = new WholesaleLine(
                key: 'line:'.$position,
                product: $product,
                variant: $line !== null ? $line->variant : $item?->variant,
                quantity: (int) $quantity,
                unitPrice: $unitPrice,
                lineTotal: $line->subtotal ?? $item->line_subtotal ?? $unitPrice->multipliedBy((int) $quantity),
            );
        }

        return $lines;
    }

    /**
     * Each line's coupon share, by position; nothing on a line the coupon
     * is not for. A line whose share moves is a changed line.
     *
     * @param  list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>  $entries
     * @param  array<string, Money>  $shares
     * @return list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>
     *
     * @throws OrderRevisionRefused
     */
    protected function withCouponShares(array $entries, array $shares, Currency $currency): array
    {
        $shared = [];

        foreach ($entries as $position => $entry) {
            $shared[] = $entry['change'] === RevisionLineChange::Removed
                ? $entry
                : $this->withShare($entry, $shares['line:'.$position] ?? Money::zero($currency));
        }

        return $shared;
    }

    /**
     * @param  list<array{id: string|null, sku: string|null, quantity: int, unit_price: string|null}>  $requested
     * @param  Collection<string, OrderItem>  $items
     * @return list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>
     *
     * @throws OrderRevisionRefused
     */
    protected function lines(Order $order, array $requested, Collection $items, Currency $currency, bool $byAccount): array
    {
        $entries = [];
        $seen = [];
        // What each product will come to across its lines: a limit is on the order, not the line.
        $wanted = [];

        foreach ($requested as $line) {
            $sku = mb_strtoupper(trim((string) ($line['id'] !== null ? $items->get($line['id'])?->sku : $line['sku'])));
            $wanted[$sku] = ($wanted[$sku] ?? 0) + $line['quantity'];
        }

        foreach ($requested as $line) {
            if ($line['quantity'] < 1) {
                throw OrderRevisionRefused::because('quantity_invalid', 'lines');
            }

            if ($byAccount && $line['unit_price'] !== null) {
                throw OrderRevisionRefused::because('account_wholesale_price_staff_only', 'lines');
            }

            $price = $line['unit_price'] === null ? null : $this->amount($line['unit_price'], $currency, 'lines');

            if ($line['id'] === null) {
                [$product, $variant] = $this->find((string) $line['sku']);
                $total = $wanted[mb_strtoupper($variant->sku ?? $product->sku)] ?? $line['quantity'];
                $this->assertMayBuy($order, $product, $variant, $total);
                $entries[] = [
                    'item' => null,
                    'line' => $this->line($product, $variant, $line['quantity'], $price ?? $this->prices->unitPrice($product, $variant, $total), Money::zero($currency)),
                    'change' => RevisionLineChange::Added,
                    'sku' => $variant->sku ?? $product->sku,
                ];

                continue;
            }

            $item = $items->get($line['id']);

            if ($item === null || isset($seen[$line['id']])) {
                throw OrderRevisionRefused::because('line_unknown', 'lines');
            }

            $seen[$line['id']] = true;
            array_push($entries, ...$this->keptLine($order, $item, $line['quantity'], $price, $wanted[mb_strtoupper($item->sku)]));
        }

        if ($byAccount) {
            $this->assertMayTakeAway($items, $seen, $wanted);
        }

        foreach ($items as $publicId => $item) {
            if (! isset($seen[$publicId])) {
                $entries[] = ['item' => $item, 'line' => null, 'change' => RevisionLineChange::Removed, 'sku' => $item->sku];
            }
        }

        return $entries;
    }

    /**
     * A line already on the order: as it was, fewer, more, or at a price staff set.
     *
     * @return list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>
     *
     * @throws OrderRevisionRefused
     */
    protected function keptLine(Order $order, OrderItem $item, int $quantity, ?Money $price, int $total): array
    {
        $samePrice = $price === null || $price->equals($item->unit_price);

        if ($quantity === $item->quantity && $samePrice) {
            return [$this->kept($item)];
        }

        $product = $item->product;

        // Force-deleted since: the line is history, and may only be kept or removed.
        if ($product === null || ($item->product_variant_id !== null && $item->variant === null)) {
            throw OrderRevisionRefused::because('line_product_deleted', 'lines');
        }

        $entry = fn (WholesaleChangeLine $line, RevisionLineChange $change) => ['item' => $item, 'line' => $line, 'change' => $change, 'sku' => $item->sku];

        // Staff's price is for the whole line, whatever its quantity becomes.
        if (! $samePrice) {
            $this->assertMore($order, $item, $quantity, $total);

            if ($quantity > $item->quantity && $this->isArranged($item)) {
                throw $this->refused('line_source_arranged', ['sku' => $item->sku]);
            }

            // Units set aside for this business are held in one place, and more
            // of them in another: two lines, both at the price staff set.
            if ($quantity > $item->quantity && $this->isSetAside($item)) {
                $now = $this->line($product, $item->variant, $item->quantity, $price, Money::zero($price->currency));
                $share = $item->discount->greaterThan($now->subtotal) ? $now->subtotal : $item->discount;

                return [
                    $entry($this->line($product, $item->variant, $item->quantity, $price, $share), RevisionLineChange::PriceChanged),
                    [
                        'item' => null,
                        'line' => $this->line($product, $item->variant, $quantity - $item->quantity, $price, Money::zero($price->currency)),
                        'change' => RevisionLineChange::Added,
                        'sku' => $item->sku,
                    ],
                ];
            }

            $line = $this->line($product, $item->variant, $quantity, $price, Money::zero($price->currency));
            $share = $this->shareOf($item, min($quantity, $item->quantity));
            $share = $share->greaterThan($line->subtotal) ? $line->subtotal : $share;

            return [$entry(
                $this->line($product, $item->variant, $quantity, $price, $share),
                $quantity === $item->quantity ? RevisionLineChange::PriceChanged : RevisionLineChange::QuantityChanged,
            )];
        }

        if ($quantity < $item->quantity) {
            return [$entry($this->line($product, $item->variant, $quantity, $item->unit_price, $this->shareOf($item, $quantity)), RevisionLineChange::QuantityChanged)];
        }

        $this->assertMore($order, $item, $quantity, $total);
        $today = $this->prices->unitPrice($product, $item->variant, $total);

        if ($today->equals($item->unit_price) && ! $this->staysWhereItIs($item)) {
            return [$entry($this->line($product, $item->variant, $quantity, $item->unit_price, $item->discount), RevisionLineChange::QuantityChanged)];
        }

        // Bought at today's price beside what was already bought: at the old price,
        // or from a source of its own.
        return [$this->kept($item), [
            'item' => null,
            'line' => $this->line($product, $item->variant, $quantity - $item->quantity, $today, Money::zero($today->currency)),
            'change' => RevisionLineChange::Added,
            'sku' => $item->sku,
        ]];
    }

    /**
     * Whether a line's units come from somewhere of their own: what staff set
     * aside for this business, a source staff chose, or a Vendor at an agreed
     * rate. More units then go on a line beside it, and that arrangement stands.
     */
    protected function staysWhereItIs(OrderItem $item): bool
    {
        return $this->isSetAside($item) || $this->isArranged($item);
    }

    /** Held out of what staff set aside for this business. */
    protected function isSetAside(OrderItem $item): bool
    {
        return $item->stockReservation?->stock_allocation_id !== null;
    }

    /** From a source staff chose, or a Vendor at an agreed rate. */
    protected function isArranged(OrderItem $item): bool
    {
        return $item->activeAllocations()->exists()
            || SupplierPayable::query()->where('order_item_id', $item->id)->where('status', '<>', PayableStatus::Cancelled->value)->exists();
    }

    /**
     * @return array{item: OrderItem, line: null, change: null, sku: string}
     */
    protected function kept(OrderItem $item): array
    {
        return ['item' => $item, 'line' => null, 'change' => null, 'sku' => $item->sku];
    }

    /** A line before its tax, which {@see taxed()} works out once its discount is final. */
    protected function line(Product $product, ?ProductVariant $variant, int $quantity, Money $price, Money $discount): WholesaleChangeLine
    {
        $subtotal = $price->multipliedBy($quantity);

        return new WholesaleChangeLine(
            product: $product,
            variant: $variant,
            sku: $variant->sku ?? $product->sku,
            quantity: $quantity,
            unitPrice: $price,
            subtotal: $subtotal,
            discount: $discount,
            tax: TaxCharge::none($subtotal->minus($discount)),
        );
    }

    /**
     * The part of a line's discount that stays with `$quantity` of its units, so
     * what goes back for the rest is what was paid for them after it.
     */
    protected function shareOf(OrderItem $item, int $quantity): Money
    {
        if ($quantity >= $item->quantity || ! $item->discount->isPositive()) {
            return $item->discount;
        }

        return $item->discount->allocate([$quantity, $item->quantity - $quantity])[0];
    }

    /**
     * Staff's order discount shared across every line as the checkout shares it.
     * A line whose share moves is a changed line.
     *
     * @param  list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>  $entries
     * @return list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>
     *
     * @throws OrderRevisionRefused
     */
    protected function shareDiscount(array $entries, Money $discount): array
    {
        $positions = array_keys(array_filter($entries, fn (array $entry) => $entry['change'] !== RevisionLineChange::Removed));
        $subtotals = array_map(fn (int $position) => $entries[$position]['line']->subtotal ?? $entries[$position]['item']->line_subtotal ?? $discount, $positions);
        $subtotal = array_reduce($subtotals, fn (Money $sum, Money $amount) => $sum->plus($amount), Money::zero($discount->currency));

        if ($discount->greaterThan($subtotal)) {
            throw OrderRevisionRefused::because('discount_too_large', 'discount');
        }

        $shares = array_combine($positions, DiscountShares::of($discount, $subtotals));
        $shared = [];

        foreach ($entries as $position => $entry) {
            $share = $shares[$position] ?? null;
            $shared[] = $share === null ? $entry : $this->withShare($entry, $share);
        }

        return $shared;
    }

    /**
     * @param  array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}  $entry
     * @return array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}
     *
     * @throws OrderRevisionRefused
     */
    protected function withShare(array $entry, Money $share): array
    {
        $line = $entry['line'];
        $item = $entry['item'];

        if ($line !== null) {
            return [...$entry, 'line' => $this->line($line->product, $line->variant, $line->quantity, $line->unitPrice, $share)];
        }

        if ($item === null || $share->equals($item->discount)) {
            return $entry;
        }

        if ($item->product === null || ($item->product_variant_id !== null && $item->variant === null)) {
            throw OrderRevisionRefused::because('line_product_deleted', 'discount');
        }

        return [
            'item' => $item,
            'line' => $this->line($item->product, $item->variant, $item->quantity, $item->unit_price, $share),
            'change' => RevisionLineChange::PriceChanged,
            'sku' => $item->sku,
        ];
    }

    /**
     * @param  array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}  $entry
     * @return array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}
     */
    protected function taxed(array $entry, Order $order, CarbonImmutable $at): array
    {
        $line = $entry['line'];

        if ($line === null) {
            return $entry;
        }

        $category = $line->product->category;

        $entry['line'] = new WholesaleChangeLine(
            $line->product, $line->variant, $line->sku, $line->quantity, $line->unitPrice, $line->subtotal, $line->discount,
            $this->tax->chargeGoods(
                amount: $line->subtotal->minus($line->discount),
                productSku: $line->product->sku,
                categorySlugs: array_values(array_filter([$category->slug, $category->parent?->slug])),
                account: $order->businessAccount,
                at: $at,
            ),
        );

        return $entry;
    }

    /**
     * @return array{0: Product, 1: ProductVariant|null}
     *
     * @throws OrderRevisionRefused
     */
    protected function find(string $sku): array
    {
        $sku = trim($sku);

        if ($sku === '') {
            throw OrderRevisionRefused::because('line_unknown', 'lines');
        }

        $with = ['category.parent', 'variants:id,product_id,sku,is_active'];
        $variant = ProductVariant::query()->whereRaw('upper(sku) = ?', [mb_strtoupper($sku)])->with('values.attribute')->first();

        if ($variant !== null) {
            $product = Product::query()->with($with)->find($variant->product_id);

            return $product === null ? throw OrderRevisionRefused::because('line_unknown', 'lines') : [$product, $variant];
        }

        $product = Product::query()->whereRaw('upper(sku) = ?', [mb_strtoupper($sku)])->with($with)->first();

        // A product with variations is bought as one of them.
        if ($product === null || $product->variants->isNotEmpty()) {
            throw OrderRevisionRefused::because('line_unknown', 'lines');
        }

        return [$product, null];
    }

    /**
     * The same rules the wholesale cart holds a line to.
     *
     * @throws OrderRevisionRefused
     */
    protected function assertMayBuy(Order $order, Product $product, ?ProductVariant $variant, int $total): void
    {
        $sku = $variant->sku ?? $product->sku;

        if (! $this->eligibility->isEligible($product, $order->businessAccount, SalesChannel::Wholesale) || $variant?->is_active === false) {
            throw $this->refused('wholesale_not_sold', ['sku' => $sku]);
        }

        if ($total < $product->min_order_quantity) {
            throw $this->refused('wholesale_below_minimum', ['sku' => $sku, 'minimum' => $product->min_order_quantity]);
        }

        $this->assertUnderMaximum($product, $sku, $total);
    }

    /**
     * @throws OrderRevisionRefused
     */
    protected function assertMore(Order $order, OrderItem $item, int $quantity, int $total): void
    {
        if ($quantity <= $item->quantity || $item->product === null) {
            return;
        }

        // A line still reads its product from the Trash; nobody buys more of it there.
        if ($item->product->trashed()
            || ! $this->eligibility->isEligible($item->product, $order->businessAccount, SalesChannel::Wholesale)
            || $item->variant?->is_active === false) {
            throw $this->refused('wholesale_not_sold', ['sku' => $item->sku]);
        }

        $this->assertUnderMaximum($item->product, $item->sku, $total);
    }

    /**
     * @throws OrderRevisionRefused
     */
    protected function assertUnderMaximum(Product $product, string $sku, int $total): void
    {
        if ($product->max_order_quantity !== null && $total > $product->max_order_quantity) {
            throw $this->refused('wholesale_above_maximum', ['sku' => $sku, 'maximum' => $product->max_order_quantity]);
        }
    }

    /**
     * A business taking units away keeps at least the product's minimum, and
     * never fewer than the quantity that earned the price it paid: otherwise a
     * hundred could be bought at the price for a hundred and ninety given back.
     * Removing the product altogether is always open.
     *
     * Asked of every line it keeps, changed or not, and of the product's total
     * across its lines: splitting a line and then removing the other part takes
     * just as much away.
     *
     * @param  Collection<string, OrderItem>  $items  as the order stands
     * @param  array<array-key, true>  $kept  the lines it keeps
     * @param  array<array-key, int>  $wanted  what each product comes to
     *
     * @throws OrderRevisionRefused
     */
    protected function assertMayTakeAway(Collection $items, array $kept, array $wanted): void
    {
        foreach ($items->groupBy(fn (OrderItem $item) => mb_strtoupper($item->sku)) as $sku => $lines) {
            $before = (int) $lines->sum('quantity');
            $after = $wanted[$sku] ?? 0;

            if ($after === 0 || $after >= $before) {
                continue;
            }

            foreach ($lines as $item) {
                if (isset($kept[$item->public_id])) {
                    $this->assertMayReduce($item, $before, $after);
                }
            }
        }
    }

    /**
     * @throws OrderRevisionRefused
     */
    protected function assertMayReduce(OrderItem $item, int $before, int $total): void
    {
        $product = $item->product;

        if ($product === null || ($item->product_variant_id !== null && $item->variant === null)) {
            throw OrderRevisionRefused::because('line_product_deleted', 'lines');
        }

        if ($total < $product->min_order_quantity) {
            throw $this->refused('wholesale_below_minimum', ['sku' => $item->sku, 'minimum' => $product->min_order_quantity]);
        }

        $then = $this->prices->unitPrice($product, $item->variant, $before);
        $now = $this->prices->unitPrice($product, $item->variant, $total);

        if ($now->greaterThan($then) && $now->greaterThan($item->unit_price)) {
            $least = $this->prices->tiersFor($product, $item->variant)
                ->filter(fn ($tier) => $tier->min_quantity > $total && $tier->min_quantity <= $before)
                ->min('min_quantity');

            throw $this->refused('wholesale_below_tier', ['sku' => $item->sku, 'minimum' => (int) ($least ?? $before)]);
        }
    }

    /**
     * @return array{0: Money, 1: string|null}
     *
     * @throws OrderRevisionRefused
     */
    protected function extraCharge(Order $order, OrderAmendment $request, Currency $currency): array
    {
        if ($request->extraCharge === null) {
            return [$order->extra_charge ?? Money::zero($currency), $order->extra_charge_label];
        }

        $amount = $this->amount($request->extraCharge, $currency, 'extra_charge');
        $label = trim((string) $request->extraChargeLabel);
        $label = $label === '' ? trim((string) $order->extra_charge_label) : $label;

        if ($amount->isPositive() && $label === '') {
            throw OrderRevisionRefused::because('extra_charge_unnamed', 'extra_charge_label');
        }

        return [$amount, $amount->isPositive() ? $label : null];
    }

    /**
     * @throws OrderRevisionRefused
     */
    protected function amount(string $value, Currency $currency, string $field): Money
    {
        try {
            return DecimalAmount::parse($value, $currency);
        } catch (Throwable) {
            throw OrderRevisionRefused::because('amount_invalid', $field);
        }
    }

    /**
     * The order as it would be after the change still meets the wholesale
     * minimum order rules it was placed under (D116), never today's settings.
     * An order placed before them has none, and only each product's own
     * minimum (checked above) applies.
     *
     * @param  list<array{item: OrderItem|null, line: WholesaleChangeLine|null, change: RevisionLineChange|null, sku: string}>  $entries
     *
     * @throws OrderRevisionRefused
     */
    protected function holdToMinimums(Order $order, array $entries, Currency $currency): void
    {
        $rules = WholesaleMinimumRules::fromArray($order->wholesale_minimums);

        if (! $rules->enabled) {
            return;
        }

        $lines = [];

        foreach ($entries as $entry) {
            if ($entry['change'] === RevisionLineChange::Removed) {
                continue;
            }

            $lines[] = [
                'key' => $entry['sku'],
                'quantity' => $entry['line']->quantity ?? $entry['item']->quantity ?? 0,
                'subtotal' => $entry['line']->subtotal ?? $entry['item']->line_subtotal ?? Money::zero($currency),
                // Each product's own minimum is checked where its line is read.
                'minimum' => $rules->perProduct ?? 1,
            ];
        }

        $check = $this->requirements->check($rules, $lines);

        if (! $check->met()) {
            throw new OrderRevisionRefused('wholesale_requirements', implode(' ', $check->messages()), 'lines');
        }
    }

    /**
     * @param  array<string, string|int>  $with
     */
    protected function refused(string $refusal, array $with): OrderRevisionRefused
    {
        return new OrderRevisionRefused($refusal, __("orders.revision.refused.{$refusal}", $with), 'lines');
    }
}
