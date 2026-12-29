<?php

namespace App\Domain\Order;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Package\Models\Package;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Queries\ResolveWebsitePriceRule;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What one unit sells for on an order a Partner takes by hand (D144).
 *
 *   - Published on the storefront the order is for: that storefront's price
 *     today, its promotion included, exactly as its own customers pay.
 *   - Selected there but not published: the price the Partner gave it, while
 *     Banij's pricing rules still allow it.
 *   - Anything else in the catalogue: Banij's suggested selling price, or the
 *     minimum where none is suggested, and never less than what leaves the
 *     wholesale price once the tax inside it is taken out ({@see WholesaleFloor}).
 *
 * Reading a price never selects or publishes the product anywhere.
 */
class ManualOrderPrice
{
    public function __construct(
        protected ResolveWebsitePriceRule $priceRules,
        protected WholesalePriceResolver $wholesalePrices,
        protected WholesaleFloor $floor,
    ) {}

    public function for(Product $product, ?ProductVariant $variant, ?WebsiteProduct $selection, ?Package $package, ?CarbonImmutable $at = null): Money
    {
        $own = $selection?->sellingPrice($at);

        if ($own !== null && $selection->status === WebsiteProductStatus::Published) {
            return $own;
        }

        $terms = $this->priceRules->for($product, $package, $at);
        // One unit's: the most a quantity can cost, as tiers only lower it.
        $least = $this->floor->leastPrice($product, $this->wholesalePrices->calculatedUnitPrice($product, $variant, 1), $at);

        if ($own !== null && $own->currency === $least->currency && $terms->refusalFor($own) === null && ! $own->lessThan($least)) {
            return $own;
        }

        foreach ([$terms->suggested, $terms->minimum] as $price) {
            if ($price?->isPositive() === true) {
                return $price->currency === $least->currency && $price->lessThan($least) ? $least : $price;
            }
        }

        return $least;
    }
}
