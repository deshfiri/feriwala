<?php

namespace App\Domain\Order\Queries;

use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Inventory\Enums\PartnerStockMovementType;
use App\Domain\Inventory\Models\PartnerStockMovement;
use App\Domain\Inventory\PartnerStockCostLots;
use App\Domain\Order\CodFeeRate;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitLine;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Tax\Enums\TaxMode;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What a Partner earns on a Storefront order (D40, amended 2026-11-29 and
 * 2026-12-03):
 *
 *     Partner profit   = final selling price − calculated wholesale price − delivery charge − tax − Banij fees − Platform fee
 *     Banij receivable = calculated wholesale price + delivery charge + Banij fees + Platform fee
 *
 * The **Platform fee** (formula version 5, D140) is the order's rate — the one in
 * force until it is paid, its own from then on ({@see PlatformFeeTerms}) — of the
 * products the customer kept, after discounts and without tax, less whatever
 * staff recorded they were let off at the door. Never of the delivery charge, a
 * tax or another fee, and beside the payment gateway fee, never instead of it.
 *
 * An order paid before it has the **COD charge** instead (formula version 2):
 * the COD fee — the rate set in Admin → Delivery settings, 1% unless changed
 * ({@see CodFeeRate}) — of the customer collection — the product selling price
 * plus the delivery charge — on a cash-on-delivery order only, never on one
 * paid online. A profit credited under version 1 is always worked out under
 * version 1 again ({@see versionFor()}), so the charge is never taken back from
 * a profit that was not credited under it; a profit credited at one rate keeps
 * that rate ({@see codChargePercentFor()}).
 *
 * The **final selling price** is what the customer pays and already includes
 * the delivery charge, so the delivery charge is in it once and taken off the
 * Partner once. Tax belongs to neither side. Only when the order has a delivery
 * charge and at least one unit was kept.
 *
 * **Per line**, the selling side is the line's goods after its discount (the
 * order's discount is already shared across the lines, exactly, when the order
 * is priced) and without the tax inside the price.
 *
 * The **calculated wholesale price** — never the base cost and never today's
 * catalogue price. By where the units came from:
 *
 *   - Banij's central stock: the product's **current** calculated wholesale
 *     unit price × the units kept, until the profit is credited — a price
 *     raised or cut after the order was placed changes what the Partner earns
 *     (owner's decision of 2026-12-05). Once credited, the unit price it was
 *     credited on (`partner_storefront_profit_lines.wholesale_unit_price`),
 *     never today's. When the current price cannot be worked out, or for a
 *     line credited before that was kept, the price frozen at placement
 *     (`order_items.calculated_wholesale_unit_price`) or the reviewed backfill;
 *   - the Partner's own stock: the wholesale price they actually paid for those
 *     exact units, from the cost lots the sale took them from, first in, first
 *     out, or the one price they paid before cost lots existed;
 *   - a cost staff set deliberately for the line, when they have.
 *
 * With no order-time value the cost is unproven (`missing_wholesale_snapshot`)
 * and the profit waits for review. Both sides count only the units kept — and
 * units an exchange swapped for a replacement are kept: the customer still has
 * a product, so the sale stands (D35, amended 2027-01-16).
 */
class StorefrontProfitCalculator
{
    /**
     * What a profit not yet credited is worked out under, when its order was
     * paid before the Platform fee.
     *
     * Formula 4 (2026-12-14, Project Owner: "When fulfilling orders from that
     * partner's owned inventory, Banij charges only the applicable service
     * charges, never the product purchase cost again"): the Partner's own
     * units were paid for when they bought them, so their cost is reported
     * (`prepaid_cost`) and never taken from the sale. A profit already credited
     * keeps the formula it was credited under.
     */
    public const COD_FEE_FORMULA = 4;

    /** Formula 4 with the order's Platform fee in place of the COD fee (D140). */
    public const PLATFORM_FEE_FORMULA = 5;

    public function __construct(
        protected PartnerStockCostLots $lots,
        protected WholesalePriceResolver $wholesalePrices,
        protected ?CodFeeRate $codFee = null,
        protected ?PlatformFeeTerms $platformFeeTerms = null,
    ) {}

    /**
     * The formula an order's profit is worked out under: the one it was credited
     * under once credited, the current one until then.
     */
    public function versionFor(Order $order): int
    {
        $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->first(['id', 'order_id', 'status', 'formula_version']);

        return $profit !== null && $profit->figuresAreFixed() ? (int) $profit->formula_version : $this->currentFormula($order);
    }

    /**
     * What an order's profit is worked out under until it is credited: with the
     * Platform fee, unless the order was paid before there was one.
     */
    public function currentFormula(Order $order): int
    {
        return $this->platformFeeTerms()->of($order) === null ? self::COD_FEE_FORMULA : self::PLATFORM_FEE_FORMULA;
    }

    /**
     * The COD fee rate an order's profit is worked out at: the one it was
     * credited at once credited, the current setting until then.
     */
    public function codChargePercentFor(Order $order): string
    {
        return $this->codFee()->forProfit(PartnerStorefrontProfit::query()->where('order_id', $order->id)->first(['id', 'order_id', 'status', 'cod_charge_percent']));
    }

    protected function codFee(): CodFeeRate
    {
        return $this->codFee ??= app(CodFeeRate::class);
    }

    protected function platformFeeTerms(): PlatformFeeTerms
    {
        return $this->platformFeeTerms ??= app(PlatformFeeTerms::class);
    }

    /**
     * The order's figures for the kept units:
     *
     *   - `selling` — the **final selling price**, what the customer pays for
     *     what they kept: the goods after discount, the delivery charge and the
     *     tax, so the delivery charge is in it exactly once;
     *   - `goods`, `delivery`, `tax` and `fees` — its parts; the tax is product
     *     tax (added or inside the price) plus tax added on top of the delivery
     *     charge, and is owned by neither the Partner nor Banij's receivable;
     *     the fees are Banij's own (the cash-on-delivery fee);
     *   - `cost` — the Partner base cost;
     *   - `platform_fee` — `platform_fee_percent`, the order's rate, of
     *     `platform_fee_products` (formula 5, D140), rounded to the paisa; zero
     *     under an older formula;
     *   - `collection` — the customer collection the COD charge is taken on:
     *     the goods plus the delivery charge;
     *   - `cod_charge` — `cod_charge_percent` of what was collected of the
     *     collection on a cash-on-delivery order under formulas 2 to 4, rounded
     *     to the paisa; zero otherwise;
     *   - `cod_charge_percent` — the COD fee rate the order is worked out at
     *     ({@see codChargePercentFor()}), whether or not it is charged; zero
     *     under formula 5, which has none;
     *   - `gateway_fee` — on an order paid online through Banij's gateway whose
     *     Partner covers the payment gateway fee (formula 3, D54): the frozen
     *     rate of the goods + delivery + tax kept, rounded to the paisa; zero
     *     otherwise. A fee the customer covered is in `selling` and, on Banij's
     *     gateway, in `fees` (Banij's); on the Partner's own gateway (D36) it is
     *     the Partner's;
     *   - `profit` = selling − delivery − cost − tax − fees − platform_fee − cod_charge − gateway_fee;
     *   - `banij_receivable` = cost + delivery + fees + platform_fee + cod_charge + gateway_fee.
     *
     * So selling = profit + banij_receivable + tax, always. Null cost, profit and
     * receivable only when a line's product no longer exists at all.
     *
     * @param  list<array{item: OrderItem, basis: string, quantity: int, returned: int, selling: Money, cost: Money|null, profit: Money|null, unproven: string|null, unit_cost: Money|null}>  $lines
     *                                                                                                                                                                                                A reduced COD collection that staff recorded with a reason (D55) comes out
     *                                                                                                                                                                                                of the Partner's profit alone, and the fee is worked out on what was
     *                                                                                                                                                                                                actually collected. Banij's cost, delivery and fees are never reduced by it.
     * @param  int|null  $formula  null: the version this order's profit is worked out under
     * @param  Money|null  $codAdjustment  null: the order's own recorded adjustment, if any
     * @return array{selling: Money, goods: Money, delivery: Money, tax: Money, fees: Money, collection: Money, platform_fee: Money, platform_fee_percent: string|null, platform_fee_products: Money, cod_charge: Money, cod_charge_percent: string, cod_adjustment: Money, gateway_fee: Money, gateway_fee_percent: string|null, gateway_fee_payer: string|null, customer_gateway_fee: Money, cost: Money|null, prepaid_cost: Money, profit: Money|null, banij_receivable: Money|null, formula: int, payment_method: string}
     */
    public function totals(Order $order, array $lines, ?int $formula = null, ?Money $codAdjustment = null): array
    {
        $formula ??= $this->versionFor($order);
        $terms = $formula >= self::PLATFORM_FEE_FORMULA ? $this->platformFeeTerms()->of($order) : null;
        $codChargePercent = $formula >= self::PLATFORM_FEE_FORMULA ? '0.00' : $this->codChargePercentFor($order);
        $currency = Currency::from($order->currency_code);
        $goods = Money::zero($currency);
        $tax = Money::zero($currency);
        $cost = Money::zero($currency);
        $prepaid = Money::zero($currency);
        $proven = true;
        $kept = 0;

        foreach ($lines as $line) {
            $lineKept = $line['quantity'] - $line['returned'];
            $goods = $goods->plus($line['selling']);
            $tax = $tax->plus($this->lots->share($line['item']->tax->plus($line['item']->tax_included), $line['quantity'], 0, $lineKept));
            $kept += $lineKept;

            // The Partner's own units (formula 4): already paid for, so their cost
            // is reported and never charged again, and an unknown one holds nothing up.
            if ($formula >= 4 && $line['item']->stockReservation?->isPartnerSourced() === true) {
                if ($line['cost'] !== null) {
                    $prepaid = $prepaid->plus($line['cost']);
                }

                continue;
            }

            if ($line['cost'] === null) {
                $proven = false;

                continue;
            }

            $cost = $cost->plus($line['cost']);
        }

        // Nothing kept, nothing delivered to keep: no delivery charge either.
        $delivery = Money::zero($currency);

        if ($kept > 0 && $order->delivery->isPositive()) {
            $delivery = $order->delivery;

            // Tax inside the delivery charge is already in it; tax added on top
            // of it is tax, not delivery.
            $deliveryTaxMode = TaxMode::tryFrom((string) $order->delivery_tax_mode) ?? TaxMode::default();

            if ($order->delivery_tax !== null && ! $deliveryTaxMode->isInclusive()) {
                $tax = $tax->plus($order->delivery_tax);
            }
        }

        // A fee the customer paid Banij on top (the cash-on-delivery fee) is in
        // the final selling price and is Banij's, like the delivery charge.
        $fees = $kept > 0 && $order->cod_fee->isPositive() ? $order->cod_fee : Money::zero($currency);

        /*
         * The payment gateway fee (D54), on orders placed under it only — older
         * orders carry no terms and settle as before. A fee the customer paid on
         * top is in what they paid: Banij's on Banij's gateway, the Partner's
         * own when their own gateway took the money (D36).
         */
        $partnerGateway = $order->payment?->gateway_ownership === GatewayOwnership::Partner;
        $customerFee = $kept > 0 && $order->payment_fee->isPositive() ? $order->payment_fee : Money::zero($currency);

        $selling = $goods->plus($delivery)->plus($tax)->plus($fees)->plus($customerFee);

        if (! $partnerGateway) {
            $fees = $fees->plus($customerFee);
        }

        // The customer collection: the product selling price plus the delivery
        // charge. The COD fee of what was collected of it on a cash-on-delivery
        // order (formula 2) — never on an order paid online, and nothing when
        // nothing was kept.
        $collection = $goods->plus($delivery);
        $cod = $order->isCashOnDelivery();
        $adjustment = $cod && $kept > 0 ? ($codAdjustment ?? $this->recordedCodAdjustment($order)) : Money::zero($currency);
        $collectedForCharge = $collection->minus($adjustment);
        $codCharge = $formula >= 2 && $formula < self::PLATFORM_FEE_FORMULA && $cod && $kept > 0 && $collectedForCharge->isPositive()
            ? $this->codFee()->charge($collectedForCharge, $codChargePercent)
            : Money::zero($currency);

        // The Platform fee (formula 5, D140): the order's rate on the products kept.
        // What the customer was let off at the door comes off the products first,
        // all of it.
        $paidWith = $cod ? PlatformFeeCategory::COD : PlatformFeeCategory::ONLINE;
        $feeProducts = $goods->minus($adjustment);
        $feeProducts = $terms !== null && $feeProducts->isPositive() ? $feeProducts : Money::zero($currency);
        $platformFeePercent = $terms?->percentFor($paidWith);
        $platformFee = $platformFeePercent === null ? Money::zero($currency) : $feeProducts->percentage($platformFeePercent);

        // The Partner covers the fee on an online order through Banij's gateway:
        // the rate frozen at placement, of what the customer paid for what was kept.
        $gatewayFee = $formula >= 3 && ! $cod && $kept > 0 && ! $partnerGateway
            && $order->payment_fee_payer === PaymentGatewayFee::PAYER_PARTNER && $order->payment_fee_percent !== null
            ? $goods->plus($delivery)->plus($tax)->percentage($order->payment_fee_percent)
            : Money::zero($currency);

        return [
            'selling' => $selling,
            'goods' => $goods,
            'delivery' => $delivery,
            'tax' => $tax,
            'fees' => $fees,
            'collection' => $collection,
            'platform_fee' => $platformFee,
            'platform_fee_percent' => $platformFeePercent,
            'platform_fee_products' => $feeProducts,
            'cod_charge' => $codCharge,
            'cod_charge_percent' => $codChargePercent,
            'gateway_fee' => $gatewayFee,
            'gateway_fee_percent' => $cod ? null : $order->payment_fee_percent,
            'gateway_fee_payer' => $cod ? null : $order->payment_fee_payer,
            'customer_gateway_fee' => $customerFee,
            'cost' => $proven ? $cost : null,
            // What the Partner already paid for its own units sold here: for profit
            // and loss only, never in `profit` or `banij_receivable` (formula 4).
            'prepaid_cost' => $prepaid,
            'cod_adjustment' => $adjustment,
            'profit' => $proven ? $selling->minus($delivery)->minus($cost)->minus($tax)->minus($fees)->minus($platformFee)->minus($codCharge)->minus($gatewayFee)->minus($adjustment) : null,
            'banij_receivable' => $proven ? $cost->plus($delivery)->plus($fees)->plus($platformFee)->plus($codCharge)->plus($gatewayFee) : null,
            'formula' => $formula,
            'payment_method' => $cod ? 'cod' : 'online',
        ];
    }

    /**
     * What staff recorded the customer was let off on a delivered COD order,
     * with a reason (D55). Zero when nothing was recorded.
     */
    public function recordedCodAdjustment(Order $order): Money
    {
        $outcome = OrderDeliveryOutcome::currentFor($order);

        return $outcome !== null && $outcome->hasApprovedCodAdjustment()
            ? $outcome->cod_adjustment_amount
            : Money::zero(Currency::from($order->currency_code));
    }

    /**
     * @param  array<int, int>|null  $returned  units not kept, by order line id; null: as the order's records say
     * @param  Collection<int, Money|null>|null  $unitPrices  wholesale unit prices to work Banij's own lines out on, by order line id, instead of today's (D72)
     * @return list<array{item: OrderItem, basis: string, quantity: int, returned: int, selling: Money, cost: Money|null, profit: Money|null, unproven: string|null, unit_cost: Money|null}>
     */
    public function lines(Order $order, ?array $returned = null, ?Collection $unitPrices = null): array
    {
        $order->loadMissing(['items.stockReservation', 'items.product', 'items.variant']);
        $returned ??= $this->returnedQuantities($order);
        $lines = [];

        [$credited, $creditedPrices] = $this->creditedPrices($order);

        foreach ($order->items as $item) {
            $back = min($item->quantity, $returned[$item->id] ?? 0);
            $kept = $item->quantity - $back;

            $selling = $this->lots->share($this->netSelling($item), $item->quantity, 0, $kept);
            [$basis, $cost, $unproven, $unit] = $this->cost($order, $item, $back, $kept, $creditedPrices->get($item->id)->wholesale_unit_price ?? $unitPrices?->get($item->id), live: ! $credited);

            $lines[] = [
                'item' => $item,
                'basis' => $basis,
                'quantity' => $item->quantity,
                'returned' => $back,
                'selling' => $selling,
                'cost' => $cost,
                'profit' => $cost === null ? null : $selling->minus($cost),
                'unproven' => $cost === null ? ($unproven ?? 'cost_unproven') : null,
                'unit_cost' => $unit,
            ];
        }

        return $lines;
    }

    /**
     * What `$units` of one line cost, on exactly the rules its profit uses — the
     * credited, current, frozen or backfilled calculated wholesale price for
     * Banij's central stock, the cost lots the units were taken from for the
     * Partner's own (the newest first, as for a return) — so an exchange values
     * the units it takes back as the sale that stands values them (D35, amended
     * 2027-01-16). Null, with why, when it cannot be proven.
     *
     * @return array{0: Money|null, 1: string|null}
     */
    public function costOfUnits(Order $order, OrderItem $item, int $units): array
    {
        $item->loadMissing(['stockReservation', 'product', 'variant']);
        $units = max(0, min($units, $item->quantity));
        [$credited, $creditedPrices] = $this->creditedPrices($order);
        $creditedUnit = $creditedPrices->get($item->id)?->wholesale_unit_price;

        [, $whole, $wholeUnproven] = $this->cost($order, $item, 0, $item->quantity, $creditedUnit, live: ! $credited);
        [, $rest, $restUnproven] = $this->cost($order, $item, $units, $item->quantity - $units, $creditedUnit, live: ! $credited);

        if ($whole === null || $rest === null) {
            return [null, $wholeUnproven ?? $restUnproven ?? 'cost_unproven'];
        }

        return [$whole->minus($rest), null];
    }

    /**
     * Credited, or charged as a shortfall (D72): each line stays on the unit
     * price that was done on.
     *
     * @return array{0: bool, 1: Collection<int|string, PartnerStorefrontProfitLine>}
     */
    protected function creditedPrices(Order $order): array
    {
        $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->first(['id', 'order_id', 'status']);
        $credited = $profit !== null && $profit->figuresAreFixed();

        return [$credited, $credited
            ? PartnerStorefrontProfitLine::query()->where('partner_storefront_profit_id', $profit->id)->whereNotNull('wholesale_unit_price')->get(['order_item_id', 'wholesale_unit_price'])->keyBy('order_item_id')
            : collect()];
    }

    /**
     * The line's goods as sold: after discount, without the tax in the price.
     */
    public function netSelling(OrderItem $item): Money
    {
        return $item->line_subtotal->minus($item->discount)->minus($item->tax_included);
    }

    /**
     * @return array{0: string, 1: Money|null, 2: string|null, 3: Money|null} basis, cost of the kept units, why unproven, the wholesale unit price a central-stock line used
     */
    protected function cost(Order $order, OrderItem $item, int $back, int $kept, ?Money $creditedUnit = null, bool $live = false): array
    {
        $correction = DB::table('partner_storefront_profit_corrections')
            ->where('order_item_id', $item->id)
            ->orderByDesc('id')
            ->first(['cost_amount', 'currency_code']);

        if ($correction !== null) {
            $whole = Money::fromDecimal((string) $correction->cost_amount, Currency::from((string) $correction->currency_code));

            return [PartnerStorefrontProfitLine::BASIS_FINANCE_CORRECTION, $this->lots->share($whole, $item->quantity, 0, $kept), null, null];
        }

        if ($item->stockReservation?->isPartnerSourced() !== true) {
            // The Product's or Variant's calculated wholesale price (fixed, or base
            // cost + markup) at the line's quantity tier: the one it was credited
            // on, else today's until it is credited, else the one frozen at
            // placement or the reviewed backfill. Never `product_cost`, which on
            // older lines may hold a figure that was never the calculated price.
            $unit = $creditedUnit
                ?? ($live ? $this->currentUnitPrice($item) : null)
                ?? $item->calculated_wholesale_unit_price
                ?? $this->backfilledUnitPrice($item);

            if ($unit !== null) {
                return [PartnerStorefrontProfitLine::BASIS_WHOLESALE_PRICE, $this->lots->share($unit->multipliedBy($item->quantity), $item->quantity, 0, $kept), null, $unit];
            }

            // Never the base cost.
            return [PartnerStorefrontProfitLine::BASIS_WHOLESALE_PRICE, null, 'missing_wholesale_snapshot', null];
        }

        $fromLots = $this->lots->keptCost($item, $back);

        if ($fromLots !== null) {
            return [PartnerStorefrontProfitLine::BASIS_FIFO_LOTS, $fromLots, null, null];
        }

        [$basis, $cost] = $this->historicalSingleCost($order, $item, $kept);

        return $cost !== null ? [$basis, $cost, null, null] : [$basis, null, 'missing_wholesale_snapshot', null];
    }

    /**
     * The product's calculated wholesale price per unit today, at the line's
     * quantity, in the line's currency; null when the product is gone or its
     * pricing cannot be worked out.
     */
    protected function currentUnitPrice(OrderItem $item): ?Money
    {
        if ($item->product === null) {
            return null;
        }

        try {
            $unit = $this->wholesalePrices->calculatedUnitPrice($item->product, $item->variant, $item->quantity);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $unit->currency->value === $item->currency_code ? $unit : null;
    }

    /**
     * The reviewed calculated wholesale price finance recorded for a line placed
     * before the snapshot existed: the latest, when one was corrected.
     */
    protected function backfilledUnitPrice(OrderItem $item): ?Money
    {
        $row = DB::table('order_item_wholesale_backfills')->where('order_item_id', $item->id)->orderByDesc('id')->first(['unit_price', 'currency_code']);

        return $row === null ? null : Money::fromDecimal((string) $row->unit_price, Currency::from((string) $row->currency_code));
    }

    /**
     * A sale from before cost lots: its cost is proven only when every purchase
     * of that unit the Partner made before the sale was at one and the same net
     * unit price.
     *
     * @return array{0: string, 1: Money|null, 2: string|null}
     */
    public function historicalSingleCost(Order $order, OrderItem $item, int $kept): array
    {
        $basis = PartnerStorefrontProfitLine::BASIS_HISTORICAL_SINGLE_COST;
        $stockItemId = $item->stockReservation?->partner_stock_item_id;

        if ($stockItemId === null) {
            return [$basis, null, 'no_purchase_record'];
        }

        $purchaseLines = PartnerStockMovement::query()
            ->where('partner_stock_item_id', $stockItemId)
            ->where('type', PartnerStockMovementType::PurchaseReceived->value)
            ->where('source_type', 'order_item')
            ->where('occurred_at', '<=', $order->placed_at ?? $order->created_at)
            ->pluck('source_id');

        $purchases = OrderItem::query()->whereIn('id', $purchaseLines)->get();

        if ($purchases->isEmpty()) {
            return [$basis, null, 'no_purchase_record'];
        }

        /** @var OrderItem $reference */
        $reference = $purchases->first();
        $referenceNet = $this->lots->netCostOf($reference);

        foreach ($purchases as $purchase) {
            // Same net unit price exactly: a × qb = b × qa, with no division.
            $same = bccomp(
                bcmul($this->lots->netCostOf($purchase)->toDecimal(), (string) $reference->quantity, 2),
                bcmul($referenceNet->toDecimal(), (string) $purchase->quantity, 2),
                2,
            ) === 0;

            if (! $same) {
                return [$basis, null, 'ambiguous_purchase_cost'];
            }
        }

        return [$basis, $this->lots->share($referenceNet, $reference->quantity, 0, $kept), null];
    }

    /**
     * Units that did not stay with the customer, by order line: received on a
     * return that was not rejected or cancelled, plus those a partial delivery
     * says the customer did not keep (D65).
     *
     * @return array<int, int>
     */
    protected function returnedQuantities(Order $order): array
    {
        $returned = $this->returnedOnCases($order);

        foreach (OrderDeliveryOutcome::currentFor($order)?->returnedQuantities($order) ?? [] as $itemId => $quantity) {
            $returned[$itemId] = ($returned[$itemId] ?? 0) + $quantity;
        }

        return $returned;
    }

    /**
     * Units received on a return case that was not rejected or cancelled.
     *
     * Not those an exchange took back: they were swapped, not refunded, so the
     * original sale stands and its profit with it (D35, amended 2027-01-16) —
     * unless the replacement was called off, when the customer kept nothing.
     *
     * @return array<int, int>
     */
    protected function returnedOnCases(Order $order): array
    {
        // Returns, and exchanges whose replacement came back too ({@see UnitsBack}).
        return UnitsBack::forItems($order->items->pluck('id'));
    }
}
