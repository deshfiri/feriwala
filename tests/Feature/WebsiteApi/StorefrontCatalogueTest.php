<?php

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\SyncWebsiteCatalogue;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCategory;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A storefront reading what it sells (contract §5.1, §5.2, P5-22).
 *
 * Only this website's published selections, at this website's price, and never
 * a figure that would let the storefront work out what Banij paid.
 */
beforeEach(function () {
    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);

    $this->website = Website::factory()->forAccount($this->account)->active()->create();

    [$this->credential, $this->secret] = storefrontCredential($this->website);
});

/**
 * A selection on the test website.
 *
 * @param  array<string, mixed>  $attributes
 */
function storefrontSelection(Website $website, array $attributes = [], array $productAttributes = []): WebsiteProduct
{
    $selection = WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct($productAttributes)->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
        ...$attributes,
    ]);

    websiteTestOwnsSelection($selection, 100);

    return $selection;
}

describe('products', function () {
    it('lists this website\'s published products and nothing it has not published', function () {
        $published = storefrontSelection($this->website);
        storefrontSelection($this->website, ['status' => WebsiteProductStatus::Selected, 'published_at' => null]);

        $response = storefrontCall($this->credential, $this->secret, 'products');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $published->product->public_id)
            ->assertJsonPath('meta.has_more', false);
    });

    it('sells at the website\'s own price, with a promotion shown against the regular price', function () {
        $selection = storefrontSelection($this->website, [
            'price' => Money::fromDecimal('3000.00', Currency::BDT),
            'promotional_price' => Money::fromDecimal('2700.00', Currency::BDT),
            'promo_title' => 'Eid offer',
        ]);

        storefrontCall($this->credential, $this->secret, 'products/'.$selection->product->public_id)
            ->assertOk()
            // Both the flat-Taka `amount` and the frozen contract's legacy
            // `minor_units` compatibility key are carried (§4.1).
            ->assertJsonPath('variants.0.price.amount', '2700.00')
            ->assertJsonPath('variants.0.price.minor_units', 270000)
            ->assertJsonPath('variants.0.compare_at_price.amount', '3000.00')
            ->assertJsonPath('variants.0.compare_at_price.minor_units', 300000)
            ->assertJsonPath('promo_title', 'Eid offer');
    });

    it('never carries the wholesale price, the cost or the margin', function () {
        $selection = storefrontSelection($this->website);

        $body = storefrontCall($this->credential, $this->secret, 'products/'.$selection->product->public_id)
            ->assertOk()
            ->getContent();

        foreach (['wholesale', 'base_cost', 'margin', 'minimum_selling', 'maximum_selling'] as $forbidden) {
            expect($body)->not->toContain($forbidden);
        }

        // 1,500.00 Taka is the product's wholesale price in the fixture.
        expect($body)->not->toContain('1500.00');
    });

    it('answers only what changed since a moment', function () {
        $old = storefrontSelection($this->website);
        $old->product->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();
        WebsiteProduct::query()->whereKey($old->id)->update(['updated_at' => now()->subDays(3)]);

        $fresh = storefrontSelection($this->website);

        storefrontCall($this->credential, $this->secret, 'products', [
            'updated_since' => now()->subDay()->toIso8601String(),
        ])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $fresh->product->public_id);
    });

    it('pages by cursor within the contract\'s bounds', function () {
        foreach (range(1, 3) as $ignored) {
            storefrontSelection($this->website);
        }

        $first = storefrontCall($this->credential, $this->secret, 'products', ['limit' => 2]);

        $first->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.has_more', true);

        $second = storefrontCall($this->credential, $this->secret, 'products', [
            'limit' => 2,
            'cursor' => $first->json('meta.next_cursor'),
        ]);

        $second->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.has_more', false);
    });

    it('pages by number when asked, saying how many pages there are, sorted or not', function () {
        foreach (range(1, 5) as $ignored) {
            storefrontSelection($this->website);
        }

        $second = storefrontCall($this->credential, $this->secret, 'products', ['limit' => 2, 'page' => '2']);

        $second->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.next_cursor', null);

        // The same pages as the cursor walks, in the same order.
        $byCursor = storefrontCall($this->credential, $this->secret, 'products', ['limit' => 2]);
        $byCursor = storefrontCall($this->credential, $this->secret, 'products', ['limit' => 2, 'cursor' => $byCursor->json('meta.next_cursor')]);
        expect($second->json('data.*.id'))->toBe($byCursor->json('data.*.id'));

        storefrontCall($this->credential, $this->secret, 'products', ['limit' => 2, 'page' => '3', 'sort' => 'name'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.has_more', false);

        storefrontCall($this->credential, $this->secret, 'products', ['limit' => 2, 'page' => '9'])
            ->assertOk()
            ->assertJsonCount(0, 'data');

        foreach (['0', '-1', 'two'] as $bad) {
            storefrontCall($this->credential, $this->secret, 'products', ['page' => $bad])->assertStatus(422);
        }
    });

    it('files a product under its own Banij category, whatever the shop once chose', function () {
        $old = WebsiteCategory::create(['website_id' => $this->website->id, 'name' => 'Eid collection', 'slug' => 'eid-collection', 'position' => 1]);
        $selection = storefrontSelection($this->website, ['website_category_id' => $old->id]);

        storefrontCall($this->credential, $this->secret, 'products/'.$selection->product->public_id)
            ->assertOk()
            ->assertJsonCount(1, 'categories')
            ->assertJsonPath('categories.0.id', $selection->product->category->public_id)
            ->assertJsonPath('categories.0.slug', $selection->product->category->slug);

        // An old link to the shop's own category still finds what was in it.
        storefrontCall($this->credential, $this->secret, 'products', ['category' => 'eid-collection'])
            ->assertOk()
            ->assertJsonCount(1, 'data');
        storefrontCall($this->credential, $this->secret, 'products', ['category' => $selection->product->category->slug])
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });
});

describe('categories', function () {
    beforeEach(function () {
        $make = fn (string $name, int $order, ?Category $parent = null) => Category::create([
            'name' => $name, 'slug' => Str::slug($name), 'sort_order' => $order, 'is_active' => true, 'parent_id' => $parent?->id,
        ]);

        $this->home = $make('Zz Home', 1);
        $this->kitchen = $make('Zz Kitchen', 5, $this->home);
        $this->fashion = $make('Aa Fashion', 2);
        $this->empty = $make('Nothing sold', 0);

        $this->sell = function (Category $category): WebsiteProduct {
            $selection = storefrontSelection($this->website);
            $selection->product->forceFill(['category_id' => $category->id])->save();

            return $selection;
        };
        $this->slugs = fn () => array_column(storefrontCall($this->credential, $this->secret, 'categories')->assertOk()->json('data'), 'slug');
    });

    it('shows the categories of the products on sale, in Banij\'s order, with nobody adding them', function () {
        WebsiteCategory::create(['website_id' => $this->website->id, 'name' => 'Made by the shop', 'slug' => 'made-by-the-shop', 'position' => 1]);

        expect(($this->slugs)())->toBe([]);

        ($this->sell)($this->fashion);
        $inKitchen = ($this->sell)($this->kitchen);
        ($this->sell)($this->kitchen);

        expect(($this->slugs)())->toBe(['zz-kitchen', 'aa-fashion']);

        storefrontCall($this->credential, $this->secret, 'categories/zz-kitchen')
            ->assertOk()
            ->assertJsonPath('id', $this->kitchen->public_id)
            ->assertJsonPath('name', 'Zz Kitchen')
            ->assertJsonPath('position', 1)
            ->assertJsonPath('image_url', null)
            ->assertJsonPath('parent.slug', 'zz-home');
        storefrontCall($this->credential, $this->secret, 'categories/nothing-sold')->assertNotFound();
        storefrontCall($this->credential, $this->secret, 'categories/made-by-the-shop')->assertNotFound();

        // Taken off sale, its category goes with the last product in it.
        WebsiteProduct::query()->where('website_id', $this->website->id)
            ->whereIn('product_id', Product::query()->where('category_id', $this->kitchen->id)->select('id'))
            ->update(['status' => WebsiteProductStatus::Unpublished->value]);

        expect(($this->slugs)())->toBe(['aa-fashion'])
            ->and($inKitchen->refresh()->status)->toBe(WebsiteProductStatus::Unpublished);

        $this->fashion->forceFill(['is_active' => false])->save();
        expect(($this->slugs)())->toBe([]);
    });

    it('pages through them, and lists what is new since a moment', function () {
        ($this->sell)($this->kitchen);
        $later = ($this->sell)($this->fashion);

        $first = storefrontCall($this->credential, $this->secret, 'categories', ['limit' => 1])
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'zz-kitchen')
            ->assertJsonPath('meta.has_more', true);

        storefrontCall($this->credential, $this->secret, 'categories', ['limit' => 1, 'cursor' => $first->json('meta.next_cursor')])
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'aa-fashion')
            ->assertJsonPath('meta.has_more', false);

        Category::query()->toBase()->update(['updated_at' => now()->subMonth()]);
        WebsiteProduct::query()->toBase()->update(['published_at' => now()->subMonth()]);
        WebsiteProduct::query()->whereKey($later->id)->toBase()->update(['published_at' => now()]);

        expect(array_column(storefrontCall($this->credential, $this->secret, 'categories', ['updated_since' => now()->subDay()->toIso8601String()])->json('data'), 'slug'))
            ->toBe(['aa-fashion']);
    });

    it('tells the storefront once when Banij changes a category it shows', function () {
        WebsiteWebhookEndpoint::query()->create(['website_id' => $this->website->id, 'url' => 'https://shop.example/webhooks/banij-api', 'secret' => 'secret-for-tests-123456', 'secret_hint' => '3456', 'is_active' => true]);
        ($this->sell)($this->kitchen);

        Category::query()->toBase()->update(['updated_at' => now()->subMonth()]);
        $this->website->forceFill(['created_at' => now()->subDay()])->save();

        $told = fn () => DB::table('webhook_deliveries')->where('website_id', $this->website->id)->where('event_type', 'category.updated')->count();
        $sweep = fn () => app(SyncWebsiteCatalogue::class)->handle($this->website->refresh());

        $sweep();
        expect($told())->toBe(0);

        $this->kitchen->forceFill(['name' => 'Cooking', 'updated_at' => now()])->save();
        $sweep();
        $this->travel(1)->minutes();
        $sweep();
        expect($told())->toBe(1);

        // The category above it, and one it sells nothing from.
        $this->home->forceFill(['sort_order' => 9, 'updated_at' => now()])->save();
        $sweep();
        expect($told())->toBe(2);

        $this->travel(1)->minutes();
        $this->empty->forceFill(['name' => 'Still nothing'])->save();
        $sweep();
        expect($told())->toBe(2);
    });
});

describe('inventory', function () {
    it('answers for SKUs this website sells, and leaves out the ones it does not', function () {
        $sold = storefrontSelection($this->website);
        $notSold = websiteTestProduct();

        $response = storefrontCall($this->credential, $this->secret, 'inventory', [
            'skus' => [$sold->product->sku, $notSold->sku],
        ]);

        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.sku', $sold->product->sku);

        // Availability only: no warehouse, no reservation.
        expect(array_keys($response->json('data.0')))->toEqualCanonicalizing(['sku', 'in_stock', 'quantity', 'updated_at']);

        storefrontCall($this->credential, $this->secret, 'inventory/'.$notSold->sku)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    });
});

/**
 * The list, the detail and the stock endpoint all agree that `$selection` is
 * not on sale.
 */
function storefrontCatalogueAbsent(mixed $test, WebsiteProduct $selection): void
{
    $product = Product::withTrashed()->findOrFail($selection->product_id);

    storefrontCall($test->credential, $test->secret, 'products')
        ->assertOk()
        ->assertJsonMissing(['id' => $product->public_id]);

    storefrontCall($test->credential, $test->secret, 'products/'.$product->public_id)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'not_found');

    storefrontCall($test->credential, $test->secret, 'inventory/'.$product->sku)->assertNotFound();
}

describe('what is on sale (P2 H9)', function () {
    it('never lists a product that has been trashed', function () {
        $trashed = storefrontSelection($this->website);
        $kept = storefrontSelection($this->website);
        $trashed->product->delete();

        storefrontCatalogueAbsent($this, $trashed);

        storefrontCall($this->credential, $this->secret, 'products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $kept->product->public_id);
    });

    it('never lists a product this website\'s owner may not sell by Partner Selling', function (array $product) {
        $ineligible = storefrontSelection($this->website, productAttributes: $product);

        storefrontCatalogueAbsent($this, $ineligible);
    })->with([
        'Partner Selling switched off' => [['partner_selling_status' => ProductStatus::PartnerSellingDisabled]],
        'not active' => [['status' => ProductStatus::Inactive]],
    ]);

    it('never lists a product whose category has been switched off', function () {
        $selection = storefrontSelection($this->website);
        $selection->product->category->forceFill(['is_active' => false])->save();

        storefrontCatalogueAbsent($this, $selection);
    });

    it('never lists a selection that is not published', function () {
        $selected = storefrontSelection($this->website, ['status' => WebsiteProductStatus::Unpublished, 'published_at' => null]);

        storefrontCatalogueAbsent($this, $selected);
    });

    it('never lists another website\'s products, even ones it publishes', function () {
        $other = Website::factory()->forAccount(websiteTestAccount(extra: [
            PackageFeature::PartnerSellingEnabled->value => '1',
        ]))->active()->create();
        $theirs = storefrontSelection($other);

        storefrontCatalogueAbsent($this, $theirs);
    });

    it('lists nothing for an owner whose package does not include Partner Selling', function () {
        $account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '0']);
        $website = Website::factory()->forAccount($account)->active()->create();
        [$credential, $secret] = storefrontCredential($website);
        storefrontSelection($website);

        storefrontCall($credential, $secret, 'products')->assertOk()->assertJsonCount(0, 'data');
    });
});
