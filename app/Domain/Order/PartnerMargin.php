<?php

namespace App\Domain\Order;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Order\Data\WebsiteOrderLine;
use App\Domain\Order\Data\WebsiteOrderQuote;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Models\Package;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Queries\ResolveWebsitePriceRule;
use App\Support\Money\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RoundingMode;

/**
 * What a Partner may give away: their own profit, and nothing past it (D144).
 *
 * The one rule behind a discount typed on a manual order and a coupon used at
 * any checkout, so neither is a way around the other. With the discount taken
 * off:
 *
 *   - **each discounted product** still sells for at least its wholesale price
 *     (tax inside the price is not the Partner's, so it does not count), and for
 *     at least Banij's minimum selling price where that is held;
 *   - **the order** still leaves the Partner no loss once the Platform fee and a
 *     payment gateway fee they cover are paid.
 *
 * The wholesale price is today's, for the quantity on the line, whichever stock
 * fills it.
 */
class PartnerMargin
{
    /** Places kept while working out a share, well past the currency's own. */
    private const int RATIO_SCALE = 12;

    public function __construct(
        protected WholesalePriceResolver $wholesalePrices,
        protected ResolveWebsitePriceRule $priceRules,
        protected Entitlements $entitlements,
        protected PlatformFeeRates $platformFees,
    ) {}

    /**
     * Whether the discount on this quote stays within the Partner's profit.
     *
     * @param  Collection<int, StockReservation>|null  $held  what the order holds already when it is being changed: its own units come back to it
     */
    public function covers(Website $website, WebsiteOrderQuote $quote, string $paymentMethod, ?Collection $held = null): bool
    {
        foreach ($this->leftOver($website, $quote, $paymentMethod, $this->discounted($quote), $held) as $left) {
            if ($left->isNegative()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The most that could be taken off an order, read from its price without a
     * discount and with one of any size. What each product and the order have
     * left falls in step with the discount, so where each reaches zero follows
     * from the two. Zero when there is no profit to give.
     */
    public function limit(Website $website, WebsiteOrderQuote $without, WebsiteOrderQuote $with, string $paymentMethod): Money
    {
        $discounted = $this->discounted($with);
        $before = $this->leftOver($website, $without, $paymentMethod, $discounted);
        $after = $this->leftOver($website, $with, $paymentMethod, $discounted);
        $limit = $without->subtotal;

        foreach ($before as $key => $left) {
            if (! $left->isPositive()) {
                return Money::zero($limit->currency);
            }

            $taken = $left->minus($after[$key]);

            if (! $taken->isPositive()) {
                continue;
            }

            $share = bcdiv($left->toDecimal(), $taken->toDecimal(), self::RATIO_SCALE);
            $most = Money::fromDecimal(bcmul($with->discount->toDecimal(), $share, self::RATIO_SCALE), $limit->currency, RoundingMode::TowardsZero);

            $limit = $most->lessThan($limit) ? $most : $limit;
        }

        return $limit;
    }

    /**
     * The first line that would sell for less than its wholesale price with no
     * discount at all, or null when none does. Only goods Banij supplies are
     * held to it: what the Partner already bought and owns, they price freely.
     *
     * @param  array<int, StockReservation>|null  $reservations  by line position, once the stock is held; what the Partner owns now decides before that
     */
    public function lineBelowWholesale(Website $website, WebsiteOrderQuote $quote, ?array $reservations = null): ?WebsiteOrderLine
    {
        $fromCentral = $reservations === null
            ? $this->fromCentral($website->businessAccount, $quote->lines)
            : array_map(fn (StockReservation $reservation) => ! $reservation->isPartnerSourced(), $reservations);

        foreach ($quote->lines as $position => $line) {
            if (($fromCentral[$position] ?? true) && $this->overWholesale($line)->isNegative()) {
                return $line;
            }
        }

        return null;
    }

    /**
     * What a line sells for beyond its wholesale price.
     */
    public function overWholesale(WebsiteOrderLine $line): Money
    {
        return $line->subtotal->minus($line->discount)->minus($line->includedTax())->minus($this->wholesaleOf($line));
    }

    /**
     * What each discounted product, and the order, have left above their floor.
     *
     * @param  list<int>  $discounted  the positions of the lines the discount is on
     * @param  Collection<int, StockReservation>|null  $held
     * @return array<string, Money>
     */
    protected function leftOver(Website $website, WebsiteOrderQuote $quote, string $paymentMethod, array $discounted, ?Collection $held = null): array
    {
        $account = $website->businessAccount;
        $package = $this->entitlements->activePackage($account)?->package;
        $minimumHeld = $account->isNonConditional() ? null : $this->fromCentral($account, $quote->lines, $held);
        $left = [];
        $order = Money::zero($quote->currency);

        foreach ($quote->lines as $position => $line) {
            $overWholesale = $this->overWholesale($line);
            $order = $order->plus($overWholesale);

            if (! in_array($position, $discounted, true)) {
                continue;
            }

            $left['wholesale:'.$position] = $overWholesale;

            // Banij's minimum selling price: held on every line of a
            // Non-Conditional account, and on what Banij supplies to any other.
            $overMinimum = $minimumHeld === null || $minimumHeld[$position] ? $this->overMinimum($line, $package) : null;

            if ($overMinimum !== null) {
                $left['minimum:'.$position] = $overMinimum;
            }
        }

        $goods = $quote->subtotal->minus($quote->discount)->minus($quote->tax->includedTotal());
        $cod = $paymentMethod === 'cod';

        // The Platform fee in force, which this order would be under (D140).
        $order = $order->minus($this->platformFees->on($goods, PlatformFeeCategory::forPartnerSelling($cod ? PlatformFeeCategory::COD : PlatformFeeCategory::ONLINE)));

        if (! $cod && ! PaymentGatewayFee::customerPays($website)) {
            // Online, the Partner covers the payment gateway fee too (D54).
            $order = $order->minus(app(PaymentGatewayFee::class)->on($quote->total));
        }

        return [...$left, 'order' => $order];
    }

    protected function overMinimum(WebsiteOrderLine $line, ?Package $package): ?Money
    {
        $minimum = $this->priceRules->for($line->product, $package)->minimum;

        return $minimum === null ? null : $line->subtotal->minus($line->discount)->minus($minimum->multipliedBy($line->quantity));
    }

    protected function wholesaleOf(WebsiteOrderLine $line): Money
    {
        return $this->wholesalePrices->calculatedUnitPrice($line->product, $line->variant, $line->quantity)->multipliedBy($line->quantity);
    }

    /**
     * @return list<int>
     */
    protected function discounted(WebsiteOrderQuote $quote): array
    {
        return array_keys(array_filter($quote->lines, fn (WebsiteOrderLine $line) => $line->discount->isPositive()));
    }

    /**
     * Which lines Banij's own stock would fill: those the Partner has too few
     * units of, as placement decides it.
     *
     * @param  array<int, WebsiteOrderLine>  $lines
     * @param  Collection<int, StockReservation>|null  $held  units an order being changed already holds
     * @return array<int, bool> by line position
     */
    protected function fromCentral(BusinessAccount $account, array $lines, ?Collection $held = null): array
    {
        $owned = DB::table('partner_stock_items')
            ->where('business_account_id', $account->id)
            ->whereIn('product_id', array_values(array_unique(array_map(fn (WebsiteOrderLine $line) => $line->product->id, $lines))))
            ->get(['id', 'product_id', 'product_variant_id', 'available'])
            ->mapWithKeys(fn (object $row) => [
                $row->product_id.':'.$row->product_variant_id => (int) $row->available
                    + (int) $held?->where('partner_stock_item_id', $row->id)->sum('quantity'),
            ]);

        return array_map(
            fn (WebsiteOrderLine $line) => (int) $owned->get($line->product->id.':'.$line->variant?->id, 0) < $line->quantity,
            $lines,
        );
    }
}
