<?php

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\StockReservations;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Buying a product puts units in the owner's own stock (D34); the owner then
 * chooses, storefront by storefront, what to put on sale. Nothing reaches a
 * storefront because it was bought, and every account type, Conditional
 * included, may put on sale what it has not bought: it is sold from central
 * stock.
 */
beforeEach(function () {
    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);

    $this->first = Website::factory()->forAccount($this->account)->active()->create(['name' => 'First shop']);
    $this->second = Website::factory()->forAccount($this->account)->active()->create(['name' => 'Second shop']);

    $this->scopes = [CredentialScope::CatalogRead, CredentialScope::InventoryRead];
    $this->firstApi = storefrontCredential($this->first, $this->scopes);
    $this->secondApi = storefrontCredential($this->second, $this->scopes);

    $this->product = websiteTestProduct();
});

/**
 * @param  array{0: mixed, 1: string}  $credential
 */
function myProductsListing(array $credential): TestResponse
{
    return storefrontCall($credential[0], $credential[1], 'products');
}

function myProductsPublish(Website $website, $product, bool $published, $actingAs = null): TestResponse
{
    return test()->actingAs($actingAs ?? test()->account->owner)
        ->put(route('catalog.mine.websites.update', [$product->slug, $website->public_id]), ['published' => $published]);
}

describe('what a purchase does and does not do', function () {
    it('keeps a bought but unselected product off every storefront', function () {
        websiteTestPurchase($this->account, $this->product, quantity: 20);

        myProductsListing($this->firstApi)->assertOk()->assertJsonCount(0, 'data');
        myProductsListing($this->secondApi)->assertOk()->assertJsonCount(0, 'data');
        // Not even its stock is told: the storefront does not know the product exists.
        storefrontCall($this->firstApi[0], $this->firstApi[1], 'inventory/'.$this->product->sku)->assertNotFound();
        storefrontCall($this->firstApi[0], $this->firstApi[1], 'products/'.$this->product->public_id)->assertNotFound();
    });

    it('puts it on the storefront the owner chose, and only that one, with the units left', function () {
        websiteTestPurchase($this->account, $this->product, quantity: 20);

        myProductsPublish($this->first, $this->product, true)->assertRedirect();

        myProductsListing($this->firstApi)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->product->public_id)
            ->assertJsonPath('data.0.variants.0.availability.quantity', 20);
        myProductsListing($this->secondApi)->assertOk()->assertJsonCount(0, 'data');
        storefrontCall($this->secondApi[0], $this->secondApi[1], 'products/'.$this->product->public_id)->assertNotFound();
    });

    it('takes it off again without losing the selection, the purchase or the stock', function () {
        websiteTestPurchase($this->account, $this->product, quantity: 20);
        myProductsPublish($this->first, $this->product, true);

        myProductsPublish($this->first, $this->product, false)->assertRedirect();

        $selection = WebsiteProduct::query()->where('website_id', $this->first->id)->sole();

        expect($selection->status)->toBe(WebsiteProductStatus::Unpublished)
            ->and($selection->price)->not->toBeNull();
        myProductsListing($this->firstApi)->assertOk()->assertJsonCount(0, 'data');

        // And back on, as one click.
        myProductsPublish($this->first, $this->product, true)->assertRedirect();
        myProductsListing($this->firstApi)->assertOk()->assertJsonCount(1, 'data');
        expect(WebsiteProduct::query()->where('website_id', $this->first->id)->count())->toBe(1);
    });

    it('keeps it on the storefront, sold from central stock, when what was bought no longer counts', function () {
        $order = websiteTestPurchase($this->account, $this->product, quantity: 5);
        myProductsPublish($this->first, $this->product, true);
        myProductsListing($this->firstApi)->assertJsonCount(1, 'data');

        // The purchase is taken back in full: its units leave the owner's stock.
        app(PartnerStock::class)->reverse($this->account, $this->product->id, null, 5);

        myProductsListing($this->firstApi)->assertOk()->assertJsonCount(1, 'data');
        expect(WebsiteProduct::query()->where('website_id', $this->first->id)->count())->toBe(1)
            ->and($order->refresh()->items()->count())->toBe(1);
    });
});

function myProductsPublishAtPrice(Website $website, $product, string $price, bool $published = true): TestResponse
{
    return test()->actingAs(test()->account->owner)
        ->put(route('catalog.mine.websites.update', [$product->slug, $website->public_id]), ['published' => $published, 'price' => $price]);
}

describe('the price the owner charges', function () {
    // The product's own range: minimum 2000, maximum 4000, suggested 2500.
    beforeEach(function () {
        websiteTestPurchase($this->account, $this->product, quantity: 20);
    });

    it('puts it on sale at the price the owner typed, inside the range', function () {
        myProductsPublishAtPrice($this->first, $this->product, '3150.50')->assertSessionHasNoErrors();

        $selection = WebsiteProduct::query()->where('website_id', $this->first->id)->sole();

        expect($selection->status)->toBe(WebsiteProductStatus::Published)
            ->and($selection->price?->toDecimal())->toBe('3150.50');
    });

    it('accepts the limits themselves', function (string $price) {
        myProductsPublishAtPrice($this->first, $this->product, $price)->assertSessionHasNoErrors();

        expect(WebsiteProduct::query()->where('website_id', $this->first->id)->sole()->price?->toDecimal())->toBe($price);
    })->with(['2000.00', '4000.00']);

    it('starts from the suggested price when none is typed', function () {
        myProductsPublish($this->first, $this->product, true)->assertSessionHasNoErrors();

        expect(WebsiteProduct::query()->where('website_id', $this->first->id)->sole()->price?->toDecimal())->toBe('2500.00');
    });

    it('refuses a price below the minimum or above the maximum and puts nothing on sale', function (string $price) {
        myProductsPublishAtPrice($this->first, $this->product, $price)->assertSessionHasErrors('website');

        expect(WebsiteProduct::query()->where('status', WebsiteProductStatus::Published)->count())->toBe(0);
        myProductsListing($this->firstApi)->assertOk()->assertJsonCount(0, 'data');
    })->with(['1999.99', '4000.01', '0.00', '1']);

    it('refuses a malformed price before anything happens', function (string $price) {
        myProductsPublishAtPrice($this->first, $this->product, $price)->assertSessionHasErrors('price');

        expect(WebsiteProduct::query()->count())->toBe(0);
    })->with(['abc', '-5', '2500.555', '2,500']);

    it('prices each storefront on its own', function () {
        myProductsPublishAtPrice($this->first, $this->product, '2200.00')->assertSessionHasNoErrors();
        myProductsPublishAtPrice($this->second, $this->product, '3900.00')->assertSessionHasNoErrors();

        expect(WebsiteProduct::query()->where('website_id', $this->first->id)->sole()->price?->toDecimal())->toBe('2200.00')
            ->and(WebsiteProduct::query()->where('website_id', $this->second->id)->sole()->price?->toDecimal())->toBe('3900.00');
    });

    it('changes the price of a product already on sale, keeping it on sale, and still holds the range', function () {
        myProductsPublishAtPrice($this->first, $this->product, '2200.00')->assertSessionHasNoErrors();

        myProductsPublishAtPrice($this->first, $this->product, '2800.00')->assertSessionHasNoErrors();
        expect(WebsiteProduct::query()->sole()->price?->toDecimal())->toBe('2800.00')
            ->and(WebsiteProduct::query()->sole()->status)->toBe(WebsiteProductStatus::Published);

        myProductsPublishAtPrice($this->first, $this->product, '9000.00')->assertSessionHasErrors('website');
        expect(WebsiteProduct::query()->sole()->price?->toDecimal())->toBe('2800.00');
    });

    it('checks the range as it is now, not as the page last showed it', function () {
        $this->product->forceFill([
            'minimum_selling_price' => Money::fromDecimal('3000.00', Currency::BDT),
            'suggested_selling_price' => Money::fromDecimal('3200.00', Currency::BDT),
        ])->save();

        myProductsPublishAtPrice($this->first, $this->product, '2500.00')->assertSessionHasErrors('website');

        expect(WebsiteProduct::query()->where('status', WebsiteProductStatus::Published)->count())->toBe(0);
    });

    it('sends the page each storefront’s own price and the allowed range', function () {
        myProductsPublishAtPrice($this->first, $this->product, '2200.00');

        $this->actingAs($this->account->owner)
            ->get(route('catalog.mine'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.data.0.storefronts.0.price.amount', '2200.00')
                ->where('products.data.0.storefronts.0.terms.minimum.amount', '2000.00')
                ->where('products.data.0.storefronts.0.terms.maximum.amount', '4000.00')
                ->where('products.data.0.storefronts.0.terms.suggested.amount', '2500.00')
                ->where('products.data.0.storefronts.1.price', null));
    });

    it('does not let another partner price on these storefronts', function () {
        $stranger = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);

        $this->actingAs($stranger->owner)
            ->put(route('catalog.mine.websites.update', [$this->product->slug, $this->first->public_id]), ['published' => true, 'price' => '2500.00'])
            ->assertNotFound();

        expect(WebsiteProduct::query()->count())->toBe(0);
    });
});

describe('what the owner may and may not publish', function () {
    it('puts a product that was never bought on sale from central stock, as a Non-Conditional account does', function () {
        $warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
        StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->product->id, 'available' => 50]);

        myProductsPublish($this->first, $this->product, true)->assertSessionHasNoErrors();

        expect(WebsiteProduct::query()->where('status', WebsiteProductStatus::Published)->count())->toBe(1);
        myProductsListing($this->firstApi)->assertOk()->assertJsonCount(1, 'data');
    });

    it('refuses to publish when no unit is left to sell', function () {
        websiteTestPurchase($this->account, $this->product, quantity: 3);
        $held = app(StockReservations::class)->reserveFromPartner($this->account, $this->product, null, 3, ReservationKind::OnlinePayment, 'MP-1-L1');
        app(StockReservations::class)->commit($held);

        myProductsPublish($this->first, $this->product, true)
            ->assertSessionHasErrors(['website' => 'First shop: '.__('website.refused.nothing_to_sell')]);

        expect(WebsiteProduct::query()->where('status', WebsiteProductStatus::Published)->count())->toBe(0);
    });

    it('is the owner\'s alone: another partner cannot touch these storefronts', function () {
        websiteTestPurchase($this->account, $this->product, quantity: 20);
        $stranger = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);

        myProductsPublish($this->first, $this->product, true, $stranger->owner)->assertNotFound();

        expect(WebsiteProduct::query()->count())->toBe(0);
    });

    it('does not let an owner put a product on sale that another partner bought', function () {
        $stranger = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ProductPublishLimit->value => null]);
        websiteTestPurchase($stranger, $this->product, quantity: 20);

        myProductsPublish($this->first, $this->product, true)->assertSessionHasErrors('website');

        myProductsListing($this->firstApi)->assertOk()->assertJsonCount(0, 'data');
    });
});

describe('what each variation owns', function () {
    it('sells the exact variation that was bought and no other', function () {
        $medium = ProductVariant::create(['product_id' => $this->product->id, 'sku' => 'FW-PJ-M', 'combination_key' => 'm']);
        $large = ProductVariant::create(['product_id' => $this->product->id, 'sku' => 'FW-PJ-L', 'combination_key' => 'l']);

        websiteTestPurchase($this->account, $this->product, quantity: 7, variant: $medium);
        myProductsPublish($this->first, $this->product, true)->assertRedirect();

        $variants = collect(myProductsListing($this->firstApi)->assertOk()->json('data.0.variants'))->keyBy('sku');

        expect($variants['FW-PJ-M']['availability']['quantity'])->toBe(7)
            ->and($variants['FW-PJ-M']['availability']['in_stock'])->toBeTrue()
            ->and($variants['FW-PJ-L']['availability']['quantity'])->toBe(0)
            ->and($variants['FW-PJ-L']['availability']['in_stock'])->toBeFalse()
            ->and($large->id)->not->toBe($medium->id);
    });
});

describe('the My Products screen', function () {
    it('shows what is owned, held, sold and unavailable, and where it is on sale', function () {
        websiteTestPurchase($this->account, $this->product, quantity: 20);
        websiteTestPurchase($this->account, $this->product, quantity: 5);
        $held = app(StockReservations::class)->reserveFromPartner($this->account, $this->product, null, 4, ReservationKind::OnlinePayment, 'MP-2-L1');
        app(StockReservations::class)->reserveFromPartner($this->account, $this->product, null, 3, ReservationKind::OnlinePayment, 'MP-3-L1');
        app(StockReservations::class)->commit($held);
        myProductsPublish($this->first, $this->product, true);

        $this->actingAs($this->account->owner)
            ->get(route('catalog.mine'))
            ->assertInertia(fn ($page) => $page
                ->has('products.data', 1)
                // 4 sent out are on their way, not sold, until they are delivered.
                ->where('products.data.0.totals', [
                    'bought' => 25, 'available' => 18, 'reserved' => 3, 'on_the_way' => 4, 'sold' => 0, 'back' => 0, 'sent_to_you' => 0,
                ])
                ->where('products.data.0.storefronts.0.id', $this->first->public_id)
                ->where('products.data.0.storefronts.0.name', 'First shop')
                ->where('products.data.0.storefronts.0.state', 'published')
                ->where('products.data.0.storefronts.1.id', $this->second->public_id)
                ->where('products.data.0.storefronts.1.name', 'Second shop')
                ->where('products.data.0.storefronts.1.state', 'not_selected'));
    });

    it('shows the average price paid for the units still owned, from their purchases', function () {
        // 1 at ৳1,500, then 2 more at ৳1,500: one average whatever the split.
        websiteTestPurchase($this->account, $this->product, quantity: 1);
        websiteTestPurchase($this->account, $this->product, quantity: 2);

        $this->actingAs($this->account->owner)->get(route('catalog.mine'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('catalog/my-products')
                ->where('products.data.0.price_paid.amount', '1500.00')
                ->where('products.data.0.totals.bought', 3)
                ->where('products.data.0.units.0.bpc', $this->product->sku));
    });

    it('keeps a product the Partner owns on the page after it is switched off, without selling or buying it again', function () {
        websiteTestPurchase($this->account, $this->product, quantity: 2);
        $this->product->forceFill(['status' => ProductStatus::Inactive])->save();

        $this->actingAs($this->account->owner)->get(route('catalog.mine'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.totals.available', 2)
                ->where('products.data.0.can_sell', false)
                ->where('products.data.0.can_buy_more', false));
    });

    it('lists each product\'s history, newest first, in the Partner\'s words and only to its owner', function () {
        websiteTestPurchase($this->account, $this->product, quantity: 5);
        app(StockReservations::class)->reserveFromPartner($this->account, $this->product, null, 2, ReservationKind::OnlinePayment, 'SF-HIST-L1');

        $rows = $this->actingAs($this->account->owner)
            ->getJson(route('catalog.mine.history', $this->product->slug))
            ->assertOk()
            ->json('data');

        expect(array_column($rows, 'event'))->toBe(['held', 'bought'])
            ->and($rows[0]['quantity'])->toBe(2)
            ->and($rows[0]['reference'])->toBe('SF-HIST')
            ->and($rows[1]['unit_price']['amount'])->toBe('1500.00')
            ->and(json_encode($rows))->not->toContain('warehouse');

        // Another account, or a product never owned: not found.
        $other = websiteTestAccount();
        $this->actingAs($other->owner)->getJson(route('catalog.mine.history', $this->product->slug))->assertNotFound();
        $this->actingAs($this->account->owner)->getJson(route('catalog.mine.history', websiteTestProduct()->slug))->assertNotFound();
    });

    it('never shows another partner\'s units or storefronts', function () {
        $other = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1']);
        Website::factory()->forAccount($other)->active()->create(['name' => 'Their shop']);
        websiteTestPurchase($other, $this->product, quantity: 99);
        websiteTestPurchase($this->account, $this->product, quantity: 2);

        $this->actingAs($this->account->owner)
            ->get(route('catalog.mine'))
            ->assertInertia(fn ($page) => $page
                ->where('products.data.0.totals.bought', 2)
                ->where('products.data.0.storefronts', fn ($shops) => collect($shops)->pluck('name')->sort()->values()->all() === ['First shop', 'Second shop']));
    });
});
