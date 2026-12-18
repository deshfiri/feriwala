<?php

namespace App\Domain\Catalog;

use App\Domain\Account\AccountTypeRules;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Models\Product;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;

/**
 * The products a business account has bought, which are the only ones it may put
 * on a website.
 *
 * "Bought" is a paid wholesale order of the account that was not cancelled. An
 * order that is merely placed does not count, and neither does one the account
 * never paid for. And the account must still **own units of it** (D34): the
 * purchase gave it stock, and a purchase that has since been reversed — its units
 * taken back — stops being one. A product whose units are all sold or reserved
 * still counts, because the account has accounted for every one of them.
 *
 * Buying a product makes it eligible, nothing more: it reaches a storefront only
 * when the owner selects it for that storefront. The server's answer, and the
 * only one: the catalogue, the website picker and the selection action all ask
 * here.
 */
class PurchasedProducts
{
    public function has(BusinessAccount $account, Product $product): bool
    {
        return $this->productIds($account)->where('product_id', $product->id)->exists();
    }

    /**
     * Whether the account may put this product on a website: every account
     * type sells straight from the catalogue, and Banij recovers the product
     * cost from the order's collected proceeds. (A Conditional account's
     * wallet must cover each order instead: {@see AccountTypeRules}.)
     */
    public function maySell(BusinessAccount $account, Product $product): bool
    {
        return true;
    }

    /**
     * Restrict a product query to what the account may sell on a website: the
     * whole catalogue, for every account type.
     *
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    public function onlySellable(Builder $products, BusinessAccount $account): Builder
    {
        return $products;
    }

    /**
     * Which of these products the account has bought.
     *
     * @param  iterable<int, int>  $productIds
     * @return array<int, int> the ids it has bought, keyed by id
     */
    public function among(BusinessAccount $account, iterable $productIds): array
    {
        $ids = collect($productIds)->all();

        if ($ids === []) {
            return [];
        }

        return $this->productIds($account)
            ->whereIn('product_id', $ids)
            ->distinct()
            ->pluck('product_id')
            ->mapWithKeys(fn (mixed $id) => [(int) $id => (int) $id])
            ->all();
    }

    /**
     * Restrict a product query to what the account has bought.
     *
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    public function only(Builder $products, BusinessAccount $account): Builder
    {
        return $products->whereIn('products.id', $this->productIds($account));
    }

    /**
     * Restrict a product query to what the account has bought and still has
     * units of at Banij Warehouse: free, held for an order, on the way, or back
     * awaiting inspection. Once every unit is sold, sent to the Partner or
     * taken back, the product leaves My Products (owner, 2026-12-18).
     *
     * @param  Builder<Product>  $products
     * @return Builder<Product>
     */
    public function onlyStillHeld(Builder $products, BusinessAccount $account): Builder
    {
        return $this->only($products, $account)->whereExists(fn ($held) => $held
            ->selectRaw('1')
            ->from('partner_stock_items')
            ->whereColumn('partner_stock_items.product_id', 'products.id')
            ->where('partner_stock_items.business_account_id', $account->id)
            ->whereRaw('(partner_stock_items.available + partner_stock_items.reserved + partner_stock_items.processing + partner_stock_items.returned) > 0'));
    }

    /**
     * @return Builder<OrderItem>
     */
    protected function productIds(BusinessAccount $account): Builder
    {
        return OrderItem::query()
            ->select('product_id')
            ->whereNotNull('product_id')
            ->whereIn('order_id', Order::query()
                ->select('id')
                ->where('business_account_id', $account->id)
                ->where('source', OrderSource::ErpWholesale)
                // "Send my stock to me" ships units already owned: it buys nothing.
                ->where('ships_partner_stock', false)
                ->whereNotNull('paid_at')
                ->whereNull('cancelled_at'))
            ->whereExists(fn ($owned) => $owned
                ->selectRaw('1')
                ->from('partner_stock_items')
                ->whereColumn('partner_stock_items.product_id', 'order_items.product_id')
                ->where('partner_stock_items.business_account_id', $account->id)
                ->whereRaw('(available + reserved + processing + sold + returned + damaged) > 0'));
    }
}
