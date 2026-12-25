<?php

namespace Database\Seeders;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Catalog\Actions\SetPriceTiers;
use App\Domain\Catalog\Enums\AccountScope;
use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockLedger;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use GdImage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Active demo products with Banij stock and a photo each, for trying the
 * Partner panel locally: the catalogue, a product's page, wholesale checkout
 * and the New order page.
 *
 *     php artisan db:seed --class=DemoCatalogSeeder
 *
 * Adds a handful of products to the ones {@see DemoStorefrontSeeder} makes,
 * a default Dhaka warehouse, {@see self::STOCK} available units of every
 * `DEMO-` product there, and a generated placeholder photo for any demo
 * product without one. Development only, and safe to run again: products,
 * the warehouse and photos are matched, and stock is only topped up.
 */
class DemoCatalogSeeder extends Seeder
{
    /** Available units of each demo product in the warehouse. */
    public const STOCK = 200;

    /**
     * [sku, name, parent category, subcategory, wholesale, retail]
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    protected const PRODUCTS = [
        ['DEMO-HEADPHONES', 'Over-ear Bluetooth Headphones', 'Electronics', 'Audio & Headphones', '1450.00', '2190.00'],
        ['DEMO-CHARGER', '65W Fast Charger', 'Electronics', 'Mobile Accessories', '650.00', '990.00'],
        ['DEMO-GRAPHICTEE', 'Graphic Print T-Shirt', "Men's Fashion", 'T-Shirts', '320.00', '520.00'],
        ['DEMO-MUGSET', 'Ceramic Coffee Mug Set (2 pcs)', 'Kitchen & Dining', 'Drinkware', '340.00', '550.00'],
        ['DEMO-SPATULA', 'Silicone Spatula Set (4 pcs)', 'Kitchen & Dining', 'Kitchen Tools', '260.00', '420.00'],
        ['DEMO-CUSHION', 'Velvet Cushion Cover (2 pcs)', 'Home & Living', 'Home Decor', '420.00', '690.00'],
        ['DEMO-PILLOW', 'Soft Fibre Pillow', 'Home & Living', 'Bedding', '480.00', '750.00'],
        ['DEMO-WALLET', 'Leather Bifold Wallet', 'Shoes & Accessories', 'Bags', '520.00', '850.00'],
    ];

    /**
     * Quantity pricing for a few demo products: from that many units, each costs
     * this much — so the tiers can be tried in the catalogue, cart and checkout.
     *
     * @var array<string, list<array{min_quantity: int, unit_price: string}>>
     */
    protected const TIERS = [
        'DEMO-TSHIRT' => [['min_quantity' => 10, 'unit_price' => '260.00'], ['min_quantity' => 50, 'unit_price' => '240.00'], ['min_quantity' => 100, 'unit_price' => '220.00']],
        'DEMO-GRAPHICTEE' => [['min_quantity' => 10, 'unit_price' => '300.00'], ['min_quantity' => 50, 'unit_price' => '280.00'], ['min_quantity' => 100, 'unit_price' => '260.00']],
        'DEMO-EARBUDS' => [['min_quantity' => 5, 'unit_price' => '1150.00'], ['min_quantity' => 20, 'unit_price' => '1100.00']],
        'DEMO-BOTTLE' => [['min_quantity' => 12, 'unit_price' => '360.00'], ['min_quantity' => 48, 'unit_price' => '340.00']],
        'DEMO-MUGSET' => [['min_quantity' => 6, 'unit_price' => '320.00'], ['min_quantity' => 24, 'unit_price' => '300.00']],
        'DEMO-CHARGER' => [['min_quantity' => 10, 'unit_price' => '620.00'], ['min_quantity' => 30, 'unit_price' => '590.00']],
    ];

    /**
     * Soft backgrounds for the placeholder photos, one per product in turn.
     *
     * @var list<array{0: int<0, 255>, 1: int<0, 255>, 2: int<0, 255>}>
     */
    protected const COLOURS = [
        [236, 228, 216], [221, 232, 238], [232, 222, 236], [222, 236, 226],
        [240, 226, 222], [228, 230, 240], [238, 236, 220], [226, 236, 236],
    ];

    public function run(StockLedger $ledger, SetPriceTiers $setTiers): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoCatalogSeeder creates demo products and stock and must never run in production.');
        }

        $this->call(CategorySeeder::class);

        foreach (self::PRODUCTS as $row) {
            $this->product($row);
        }

        $warehouse = Warehouse::query()->firstOrCreate(['code' => 'DHK'], [
            'name' => 'Dhaka Central Warehouse',
            'is_active' => true,
            'is_default' => ! Warehouse::query()->where('is_default', true)->exists(),
        ]);

        $products = Product::query()->where('sku', 'like', 'DEMO-%')->orderBy('id')->get();

        foreach ($products as $index => $product) {
            $this->stock($ledger, $warehouse, $product);
            $this->photo($product, self::COLOURS[$index % count(self::COLOURS)]);
        }

        $priced = $this->tiers($setTiers, $products->keyBy('sku')->all());

        $this->command?->info(sprintf('%d active demo products, each with %d units in %s and a photo; %d with quantity pricing.', $products->count(), self::STOCK, $warehouse->name, $priced));
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}  $row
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
            'short_description' => "Demo product for testing: {$name}.",
            'status' => ProductStatus::Active,
            'currency_code' => 'BDT',
            'base_cost' => Money::fromDecimal($wholesale, Currency::BDT),
            'wholesale_price' => Money::fromDecimal($wholesale, Currency::BDT),
            'suggested_selling_price' => Money::fromDecimal($retail, Currency::BDT),
            'min_order_quantity' => 1,
            'wholesale_status' => ProductStatus::WholesaleEnabled,
            'partner_selling_status' => ProductStatus::PartnerSellingEnabled,
            'package_scope' => PackageScope::AllPackages,
            'account_scope' => AccountScope::AnyAccount,
        ]);
    }

    /**
     * Quantity pricing through the catalogue's own action, as a Super Admin sets
     * it, for each listed product that has none yet.
     *
     * @param  array<string, Product>  $products
     * @return int how many products have quantity pricing
     */
    protected function tiers(SetPriceTiers $setTiers, array $products): int
    {
        $admin = User::role(PlatformRole::SuperAdmin->value)->first();

        if ($admin === null) {
            $this->command?->warn('No Super Admin to set quantity pricing as. Run DemoSeeder first.');

            return 0;
        }

        $priced = 0;

        foreach (self::TIERS as $sku => $tiers) {
            $product = $products[$sku] ?? null;

            if ($product === null) {
                continue;
            }

            if (! $product->priceTiers()->exists()) {
                $setTiers->handle($admin, $product, null, $tiers);
            }

            $priced++;
        }

        return $priced;
    }

    /** Top the product's available units up to {@see self::STOCK}, through the stock ledger. */
    protected function stock(StockLedger $ledger, Warehouse $warehouse, Product $product): void
    {
        $item = StockItem::query()->firstOrCreate(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'product_variant_id' => null]);
        $missing = self::STOCK - (int) $item->available;

        if ($missing > 0) {
            $ledger->move($item, null, StockBucket::Available, $missing, StockMovementType::Adjustment, new MovementContext(reason: 'Demo stock for local testing.'));
        }
    }

    /**
     * A plain square photo with the product's initials, for a demo product
     * that has none.
     *
     * @param  array{0: int<0, 255>, 1: int<0, 255>, 2: int<0, 255>}  $colour
     */
    protected function photo(Product $product, array $colour): void
    {
        if (ProductMedia::query()->where('product_id', $product->id)->exists()) {
            return;
        }

        $small = imagecreatetruecolor(100, 100);
        imagefill($small, 0, 0, $this->ink($small, ...$colour));
        imagefilledellipse($small, 50, 50, 70, 70, $this->ink($small, 255, 255, 255));

        $initials = collect(explode(' ', preg_replace('/[^A-Za-z ]/', '', $product->name) ?? ''))
            ->filter()
            ->take(2)
            ->map(fn (string $word) => strtoupper($word[0]))
            ->implode('');
        $ink = $this->ink($small, 60, 56, 52);
        imagestring($small, 5, (int) (50 - strlen($initials) * 4.5), 42, $initials, $ink);

        $large = imagecreatetruecolor(800, 800);
        imagecopyresampled($large, $small, 0, 0, 0, 0, 800, 800, 100, 100);

        ob_start();
        imagepng($large);
        $png = (string) ob_get_clean();

        $path = "catalog/products/{$product->public_id}/demo-1.png";
        Storage::disk('public')->put($path, $png);

        ProductMedia::query()->create([
            'product_id' => $product->id,
            'type' => ProductMedia::TYPE_IMAGE,
            'disk' => 'public',
            'path' => $path,
            'mime_type' => 'image/png',
            'size_bytes' => strlen($png),
            'width' => 800,
            'height' => 800,
            'alt_text' => $product->name,
            'position' => 1,
        ]);
    }

    /**
     * @param  int<0, 255>  $red
     * @param  int<0, 255>  $green
     * @param  int<0, 255>  $blue
     */
    protected function ink(GdImage $image, int $red, int $green, int $blue): int
    {
        $colour = imagecolorallocate($image, $red, $green, $blue);

        if ($colour === false) {
            throw new RuntimeException('Could not allocate a colour for the demo photo.');
        }

        return $colour;
    }
}
