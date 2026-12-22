<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Actions\ImportEarlierContent;
use App\Domain\ContentLibrary\Models\ContentLibraryItem;
use App\Domain\Package\Enums\PackageFeature;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;

/*
 * The Partner's Content Library over the mobile API (D90): what the web shows,
 * for the same products and in the same order.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = websiteTestAccount(1, true, [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::WholesaleEnabled->value => '1',
    ]);
    $this->pants = websiteTestProduct(['name' => 'Cotton Pants', 'sku' => 'BPC-PANTS']);
    $this->jacket = websiteTestProduct(['name' => 'Denim Jacket', 'sku' => 'BPC-JACKET']);

    mobileContentRelease('Care guide', 5, $this->pants, $this->jacket);
});

function mobileContentRelease(string $title, int $daysAgo, Product ...$products): void
{
    ContentLibraryItem::create([
        'title' => $title,
        'blocks' => [
            ['type' => 'text', 'text' => "About {$title}"],
            ['type' => 'video', 'url' => 'https://youtu.be/abcdefghijk'],
        ],
        'published_at' => now()->subDays($daysAgo),
    ])->products()->attach(array_map(fn (Product $product) => $product->id, $products));

    // The library reads releases; content of before D92 is copied into them.
    app(ImportEarlierContent::class)->handle();
}

function mobileContentUpdate(Product $product): void
{
    $product->contents()->create(['title' => 'New colours', 'body' => 'Blue is in.', 'published_at' => now()->subDay()]);
    app(ImportEarlierContent::class)->handle();
}

test('lists the products with content, newest release first, and finds one by name or BPC', function () {
    mobileContentUpdate($this->pants);

    Sanctum::actingAs($this->account->owner);

    $this->getJson(route('mobile.v1.content-library.index'))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.sku', 'BPC-PANTS')
        ->assertJsonPath('data.0.latest_release.title', 'New colours')
        ->assertJsonPath('data.0.releases_count', 2)
        ->assertJsonPath('data.1.latest_release.title', 'Care guide')
        ->assertJsonPath('facility_allowed', true)
        ->assertJsonPath('filters.search', null)
        ->assertJsonStructure(['links', 'meta' => ['current_page', 'last_page', 'total']]);

    foreach (['denim', 'bpc-jack'] as $search) {
        $this->getJson(route('mobile.v1.content-library.index', ['search' => $search]))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $this->jacket->slug);
    }
});

test('shows one product\'s releases, newest first, as blocks', function () {
    mobileContentUpdate($this->pants);

    Sanctum::actingAs($this->account->owner);

    $this->getJson(route('mobile.v1.content-library.show', $this->pants->slug))
        ->assertOk()
        ->assertJsonPath('data.product.sku', 'BPC-PANTS')
        ->assertJsonPath('data.releases.0.title', 'New colours')
        ->assertJsonPath('data.releases.0.blocks.0', ['type' => 'text', 'text' => 'Blue is in.'])
        ->assertJsonPath('data.releases.1.title', 'Care guide')
        ->assertJsonPath('data.releases.1.blocks.1.embed_url', 'https://www.youtube-nocookie.com/embed/abcdefghijk');
});

test('hides a product the account may not use, and answers 404 for one without content', function () {
    $this->pants->forceFill(['package_scope' => PackageScope::SelectedPackages])->save();
    $plain = websiteTestProduct(['name' => 'Nothing released']);

    Sanctum::actingAs($this->account->owner);

    $this->getJson(route('mobile.v1.content-library.index'))
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.sku', 'BPC-JACKET');
    $this->getJson(route('mobile.v1.content-library.show', $this->pants->slug))->assertNotFound();
    $this->getJson(route('mobile.v1.content-library.show', $plain->slug))->assertNotFound();
});

test('says when the package lets the account use no products', function () {
    $account = websiteTestAccount(1, true, [
        PackageFeature::PartnerSellingEnabled->value => '0',
        PackageFeature::WholesaleEnabled->value => '0',
    ]);

    Sanctum::actingAs($account->owner);

    $this->getJson(route('mobile.v1.content-library.index'))
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('facility_allowed', false);
});

test('needs a token, an activated business and a search of a sensible length', function () {
    $this->getJson(route('mobile.v1.content-library.index'))->assertUnauthorized();

    Sanctum::actingAs($this->account->owner);
    $this->getJson(route('mobile.v1.content-library.index', ['search' => str_repeat('a', 121)]))->assertUnprocessable();

    Sanctum::actingAs(testBusinessAccount(AccountStatus::KycPending)->owner);
    $this->getJson(route('mobile.v1.content-library.index'))
        ->assertForbidden()
        ->assertJsonPath('code', 'account_not_activated');
});
