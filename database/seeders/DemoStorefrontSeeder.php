<?php

namespace Database\Seeders;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Catalog\Enums\AccountScope;
use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Actions\ReceivePartnerPurchase;
use App\Domain\Order\Actions\StoreWholesalePurchase;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Website\Actions\SelectProductForWebsite;
use App\Domain\Website\Actions\SetWebsiteProductPublication;
use App\Domain\Website\Actions\UpdateWebsiteProduct;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * A partner storefront with something to sell: demo products, the partner's
 * stock of them, published and ready to browse.
 *
 *     php artisan db:seed --class=DemoStorefrontSeeder
 *
 * It goes the way a real partner does, through the application's own actions:
 * the products are bought on a paid wholesale order, that order's stock is
 * received, and each product is then selected for the website and published. So the storefront API serves them exactly
 * as it would real ones.
 *
 * Needs `partner1@banij.test` (see {@see FakeDataSeeder}) with an active package
 * that allows Partner Selling, and a website for that account. Safe to run again:
 * products and selections are matched, and a wholesale order is
 * only placed for products the partner holds no stock of yet.
 */
class DemoStorefrontSeeder extends Seeder
{
    public const PARTNER_EMAIL = 'partner1@banij.test';

    /** Units of each product the partner buys. */
    public const STOCK = 25;

    /**
     * [sku, name, parent category, subcategory, wholesale, retail, featured]
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: bool}>
     */
    protected const PRODUCTS = [
        ['DEMO-EARBUDS', 'Wireless Earbuds Pro', 'Electronics', 'Audio & Headphones', '1200.00', '1890.00', true],
        ['DEMO-POWERBANK', '20000mAh Power Bank', 'Electronics', 'Mobile Accessories', '1100.00', '1650.00', false],
        ['DEMO-WATCH', 'Fitness Smart Watch', 'Electronics', 'Smartwatches & Wearables', '1800.00', '2790.00', true],
        ['DEMO-PANJABI', 'Cotton Panjabi — Navy', "Men's Fashion", 'Panjabi & Kurtas', '950.00', '1490.00', true],
        ['DEMO-TSHIRT', 'Basic Crew-neck T-Shirt', "Men's Fashion", 'T-Shirts', '280.00', '450.00', false],
        ['DEMO-POLO', 'Pique Polo Shirt', "Men's Fashion", 'Polo Shirts', '420.00', '690.00', false],
        ['DEMO-FRYPAN', 'Non-stick Frying Pan 26cm', 'Kitchen & Dining', 'Cookware', '650.00', '990.00', false],
        ['DEMO-BOTTLE', 'Insulated Steel Bottle 750ml', 'Kitchen & Dining', 'Drinkware', '380.00', '590.00', true],
        ['DEMO-KNIFESET', 'Kitchen Knife Set (5 pcs)', 'Kitchen & Dining', 'Kitchen Tools', '720.00', '1150.00', false],
        ['DEMO-BEDSHEET', 'Cotton Bedsheet Set — King', 'Home & Living', 'Bedding', '1050.00', '1590.00', false],
        ['DEMO-LAMP', 'Wooden Table Lamp', 'Home & Living', 'Home Decor', '850.00', '1290.00', false],
        ['DEMO-BACKPACK', 'Everyday Laptop Backpack', 'Shoes & Accessories', 'Bags', '900.00', '1390.00', false],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoStorefrontSeeder creates demo stock and orders and must never run in production.');
        }

        $owner = User::query()->where('email', self::PARTNER_EMAIL)->first()
            ?? throw new RuntimeException('No '.self::PARTNER_EMAIL.'. Run FakeDataSeeder (or create the partner) first.');

        $account = BusinessAccount::query()->where('owner_id', $owner->id)->firstOrFail();

        $website = Website::query()->where('business_account_id', $account->id)->orderBy('id')->first()
            ?? throw new RuntimeException("{$account->name} has no website. Create one in the dashboard first.");

        $this->call(CategorySeeder::class);

        $products = [];

        foreach (self::PRODUCTS as $row) {
            $products[$row[0]] = $this->product($row);
        }

        $this->buyStock($account, $owner, $products);

        $published = 0;

        foreach (self::PRODUCTS as [$sku, , , , , , $featured]) {
            $published += $this->list($website, $products[$sku], $owner, $featured) ? 1 : 0;
        }

        $this->command?->info(sprintf(
            '%s: %d demo products listed (%d newly published).',
            $website->host(),
            count(self::PRODUCTS),
            $published,
        ));
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: bool}  $row
     */
    protected function product(array $row): Product
    {
        [$sku, $name, $parent, $sub, $wholesale, $retail] = $row;

        $category = Category::query()
            ->where('name', $sub)
            ->whereIn('parent_id', Category::query()->select('id')->where('name', $parent)->whereNull('parent_id'))
            ->firstOrFail();

        return Product::query()->firstOrCreate(['sku' => $sku], [
            'name' => $name,
            'category_id' => $category->id,
            'short_description' => "Demo product for trying the storefront: {$name}.",
            'status' => ProductStatus::Active,
            'currency_code' => 'BDT',
            'base_cost' => Money::fromDecimal($wholesale, Currency::BDT),
            'wholesale_price' => Money::fromDecimal($wholesale, Currency::BDT),
            'suggested_selling_price' => Money::fromDecimal($retail, Currency::BDT),
            'wholesale_status' => ProductStatus::WholesaleEnabled,
            'partner_selling_status' => ProductStatus::PartnerSellingEnabled,
            'package_scope' => PackageScope::AllPackages,
            'account_scope' => AccountScope::AnyAccount,
        ]);
    }

    /**
     * One paid wholesale order for every product the partner holds none of, and
     * its stock received — what makes a product theirs to sell.
     *
     * @param  array<string, Product>  $products
     */
    protected function buyStock(BusinessAccount $account, User $owner, array $products): void
    {
        $owned = WebsiteProduct::query()->getConnection()->table('partner_stock_items')
            ->where('business_account_id', $account->id)
            ->pluck('product_id')
            ->all();

        $missing = array_values(array_filter($products, fn (Product $product) => ! in_array($product->id, $owned, true)));

        if ($missing === []) {
            return;
        }

        $total = Money::zero(Currency::BDT);

        foreach ($missing as $product) {
            $total = $total->plus($product->wholesale_price->multipliedBy(self::STOCK));
        }

        $order = Order::factory()->create([
            'business_account_id' => $account->id,
            'placed_by' => $owner->id,
            'status' => OrderStatus::Paid,
            'paid_at' => now(),
            // Kept at Banij Warehouse: only that makes it the partner's own stock.
            'wholesale_destination' => WholesaleDestination::Warehouse,
            'subtotal' => $total,
            'total' => $total,
        ]);

        $order->payment?->forceFill(['status' => PaymentStatus::Paid, 'amount' => $total, 'completed_at' => now()])->save();

        foreach ($missing as $position => $product) {
            $lineTotal = $product->wholesale_price->multipliedBy(self::STOCK);

            OrderItem::create([
                'order_id' => $order->id,
                'line_number' => $position + 1,
                'product_id' => $product->id,
                'sku' => $product->sku,
                'product_name' => $product->name,
                'quantity' => self::STOCK,
                'currency_code' => 'BDT',
                'unit_price' => $product->wholesale_price,
                'line_subtotal' => $lineTotal,
                'line_total' => $lineTotal,
                'created_at' => now(),
            ]);
        }

        app(ReceivePartnerPurchase::class)->handle($order->refresh());
        app(StoreWholesalePurchase::class)->handle($order);
    }

    /**
     * Select and publish one product. True when it was newly published.
     */
    protected function list(Website $website, Product $product, User $owner, bool $featured): bool
    {
        $selection = WebsiteProduct::query()->where('website_id', $website->id)->where('product_id', $product->id)->first()
            ?? app(SelectProductForWebsite::class)->handle($website, $product, $owner);

        $selection = app(UpdateWebsiteProduct::class)->handle($selection, $owner, [
            'is_featured' => $featured,
        ]);

        if ($selection->status === WebsiteProductStatus::Published) {
            return false;
        }

        app(SetWebsiteProductPublication::class)->publish($selection, $owner);

        return true;
    }
}
