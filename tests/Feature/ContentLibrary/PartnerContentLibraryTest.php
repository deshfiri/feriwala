<?php

use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Models\ContentLibraryItem;
use App\Domain\Package\Enums\PackageFeature;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The Partner's Content Library (D90): the Products it may use that have
 * content, the newest release first, and each Product's releases.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = websiteTestAccount(1, true, [
        PackageFeature::DropshippingEnabled->value => '1',
        PackageFeature::WholesaleEnabled->value => '1',
    ]);
    $this->pants = websiteTestProduct(['name' => 'Cotton Pants', 'sku' => 'BPC-PANTS']);
    $this->jacket = websiteTestProduct(['name' => 'Denim Jacket', 'sku' => 'BPC-JACKET']);
    $this->plain = websiteTestProduct(['name' => 'Nothing released', 'sku' => 'BPC-PLAIN']);
});

function partnerContentRelease(string $title, int $daysAgo, Product ...$products): ContentLibraryItem
{
    $item = ContentLibraryItem::create([
        'title' => $title,
        'blocks' => [['type' => 'text', 'text' => "About {$title}"]],
        'published_at' => now()->subDays($daysAgo),
    ]);
    $item->products()->attach(array_map(fn (Product $product) => $product->id, $products));

    return $item;
}

function partnerContentUpdate(Product $product, string $title, int $daysAgo): void
{
    $product->contents()->create([
        'title' => $title,
        'body' => 'New colours are in.',
        'published_at' => now()->subDays($daysAgo),
    ]);
}

it('lists the products with content, the most recently released first', function () {
    partnerContentRelease('Care guide', 5, $this->pants, $this->jacket);
    partnerContentUpdate($this->pants, 'New colours', 1);

    $this->actingAs($this->account->owner)->get(route('content-library.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('content-library/index')
            ->has('products.data', 2)
            ->where('products.data.0.bpc', 'BPC-PANTS')
            ->where('products.data.0.latest_title', 'New colours')
            ->where('products.data.0.releases_count', 2)
            ->where('products.data.1.bpc', 'BPC-JACKET')
            ->where('products.data.1.latest_title', 'Care guide')
            ->where('products.data.1.releases_count', 1));
});

it('finds a product by its name or its BPC', function (string $search) {
    partnerContentRelease('Care guide', 5, $this->pants, $this->jacket);

    $this->actingAs($this->account->owner)->get(route('content-library.index', ['search' => $search]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('products.data', 1)
            ->where('products.data.0.bpc', 'BPC-JACKET'));
})->with(['denim', 'bpc-jack']);

it('opens a product on everything released for it, newest first', function () {
    partnerContentRelease('Care guide', 5, $this->pants);
    partnerContentUpdate($this->pants, 'New colours', 3);
    partnerContentRelease('Eid pictures', 1, $this->pants);
    partnerContentRelease('Someone else’s', 0, $this->jacket);

    $this->actingAs($this->account->owner)->get(route('content-library.show', $this->pants->slug))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('content-library/show')
            ->where('product.bpc', 'BPC-PANTS')
            ->where('releases', fn ($releases) => collect($releases)->pluck('title')->all() === ['Eid pictures', 'New colours', 'Care guide'])
            ->where('releases.1.blocks.0', ['type' => 'text', 'text' => 'New colours are in.']));
});

it('drops content that was taken down, and a product left with none', function () {
    partnerContentRelease('Care guide', 5, $this->pants)->delete();

    $this->actingAs($this->account->owner)->get(route('content-library.index'))
        ->assertInertia(fn (Assert $page) => $page->has('products.data', 0));
    $this->get(route('content-library.show', $this->pants->slug))->assertNotFound();
    $this->get(route('content-library.show', $this->plain->slug))->assertNotFound();
});

it('never shows content of a product the account may not use', function (array $change) {
    partnerContentRelease('Care guide', 5, $this->pants);
    $this->pants->forceFill($change)->save();

    $this->actingAs($this->account->owner)->get(route('content-library.index'))
        ->assertInertia(fn (Assert $page) => $page->has('products.data', 0));
    $this->get(route('content-library.show', $this->pants->slug))->assertNotFound();
})->with([
    'another package\'s' => [['package_scope' => PackageScope::SelectedPackages]],
    'on no channel' => [[
        'dropshipping_status' => ProductStatus::DropshippingDisabled,
        'wholesale_status' => ProductStatus::WholesaleDisabled,
    ]],
]);

it('shows nothing to an account whose package includes no way to use products', function () {
    partnerContentRelease('Care guide', 5, $this->pants);

    $account = websiteTestAccount(1, true, [
        PackageFeature::DropshippingEnabled->value => '0',
        PackageFeature::WholesaleEnabled->value => '0',
    ]);

    $this->actingAs($account->owner)->get(route('content-library.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('products.data', 0));
});

it('asks for a sign-in', function () {
    $this->get(route('content-library.index'))->assertRedirect(route('login'));
});
