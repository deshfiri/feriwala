<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Models\SearchWordGroup;
use App\Domain\Catalog\Search\ProductSearch;
use App\Domain\Catalog\Search\ProductSearchIndex;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/** D98: one search of products, that forgives how a word is written. */
beforeEach(function () {
    $this->category = Category::create(['name' => 'Things']);
});

/** @param  array<string, mixed>  $more */
function searchProduct(string $name, array $more = []): Product
{
    static $made = 0;

    return Product::create(['name' => $name, 'sku' => 'ZZ'.(++$made).'QX', 'category_id' => test()->category->id, ...$more]);
}

/** @return list<string> */
function searchNames(string $typed): array
{
    return app(ProductSearch::class)->apply(Product::query(), $typed)->orderBy('id')->pluck('name')->all();
}

describe('finding a product', function () {
    beforeEach(function () {
        foreach (['Fitness Smart Watch', 'Leather Shoes', 'Cotton Panjabi Navy', 'Bluetooth Headphones', '20000mAh Power Bank', 'Steel Bottle 750ml', 'Basic T-Shirt', 'Wooden Table Lamp'] as $name) {
            searchProduct($name);
        }
    });

    it('finds it however it is typed', function (string $typed, string $name) {
        expect(searchNames($typed))->toBe([$name]);
    })->with([
        'the start of a word' => ['blue', 'Bluetooth Headphones'],
        'words in another order' => ['navy cotton', 'Cotton Panjabi Navy'],
        'a letter missing' => ['hedphone', 'Bluetooth Headphones'],
        'letters the wrong way round' => ['botlte', 'Steel Bottle 750ml'],
        'more than one, singular' => ['shoe', 'Leather Shoes'],
        'one word for two' => ['powerbank', '20000mAh Power Bank'],
        'two words for one' => ['t shirt', 'Basic T-Shirt'],
        'Bangla in English letters' => ['juta', 'Leather Shoes'],
        'and spelt another way' => ['joota', 'Leather Shoes'],
        'Bangla' => ['ঘড়ি', 'Fitness Smart Watch'],
        'two Bangla words that are one' => ['hat ghori', 'Fitness Smart Watch'],
        'small words beside it' => ['ঘড়ি দাম কত', 'Fitness Smart Watch'],
        'a size' => ['750 ml', 'Steel Bottle 750ml'],
        'a word nobody sells beside others' => ['red cotton panjabi', 'Cotton Panjabi Navy'],
    ]);

    it('finds nothing rather than anything', function (string $typed) {
        expect(searchNames($typed))->toBe([]);
    })->with(['xyzzy', '999', 'xyzzy qwerty lamp', '%']);
});

it('puts the best match first', function () {
    $shoes = Category::create(['name' => 'Shoes']);
    searchProduct('Polish for leather', ['category_id' => $shoes->id]);
    searchProduct('Shoebox');
    searchProduct('Running Shoe');

    expect(searchNames('shoe'))->toBe(['Running Shoe', 'Shoebox', 'Polish for leather']);
});

it('finds by brand, category, variation and code, and not by a variation switched off', function () {
    $brand = Brand::create(['name' => 'Walton']);
    $product = searchProduct('Kettle', ['brand_id' => $brand->id, 'sku' => 'BPC-4471']);
    searchProduct('Something else');
    ProductVariant::create(['product_id' => $product->id, 'sku' => 'KET-RED-9', 'combination_key' => 'ket-red-9', 'is_active' => true]);
    ProductVariant::create(['product_id' => $product->id, 'sku' => 'KET-OLD-7', 'combination_key' => 'ket-old-7', 'is_active' => false]);

    foreach (['walton', 'BPC-4471', 'bpc4471', '4471', 'ket-red-9', 'c-44'] as $typed) {
        expect(searchNames($typed))->toBe(['Kettle'], $typed);
    }

    expect(searchNames('old'))->toBe([]);
});

it('takes both of two words, and every part of a code, as meant', function () {
    searchProduct('Pressure Cooker', ['sku' => 'FW-KEEP']);
    searchProduct('Red Kettle', ['sku' => 'FW-KET']);

    foreach (['steel cooker', 'FW-GONE', 'fw gone'] as $typed) {
        expect(searchNames($typed))->toBe([], $typed);
    }

    expect(searchNames('FW-KEEP'))->toBe(['Pressure Cooker']);
});

it('never finds more than the query it narrows', function () {
    $kept = searchProduct('Blue Cotton Shirt');
    searchProduct('Red Cotton Shirt');

    // No red one here: the best there is among these, not among all.
    expect(app(ProductSearch::class)->apply(Product::query()->whereKey($kept->id), 'red cotton shirt')->pluck('name')->all())->toBe(['Blue Cotton Shirt']);
});

describe('staying in step', function () {
    it('knows a change at the next search, whoever made it', function () {
        $brand = Brand::create(['name' => 'Oldname']);
        $product = searchProduct('Kettle', ['brand_id' => $brand->id]);
        expect(searchNames('kettle'))->toBe(['Kettle']);

        $this->travel(1)->minutes();
        DB::table('products')->where('id', $product->id)->update(['name' => 'Teapot', 'updated_at' => now()]);
        expect(searchNames('kettle'))->toBe([])->and(searchNames('teapot'))->toBe(['Teapot']);

        $this->travel(1)->minutes();
        $brand->update(['name' => 'Newname']);
        expect(searchNames('newname'))->toBe(['Teapot'])->and(searchNames('oldname'))->toBe([]);
    });

    it('knows two changes in the same second', function () {
        $this->freezeTime();
        $product = searchProduct('Kettle');
        expect(searchNames('kettle'))->toBe(['Kettle']);

        $product->update(['name' => 'Teapot']);
        expect(searchNames('teapot'))->toBe(['Teapot']);
    });

    it('makes nothing again when nothing changed', function () {
        searchProduct('Kettle');
        $this->travel(1)->minutes();
        $index = app(ProductSearchIndex::class);

        expect($index->refresh())->toBe(1)->and($index->refresh())->toBe(0)->and($index->rebuild())->toBe(1);
    });
});

describe('Admin → Catalogue → Search words', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->withoutVite();
        config(['inertia.ssr.enabled' => false]);
        $this->manager = testPlatformStaff(PlatformRole::ProductManager);
    });

    it('starts with common words, and finds one of them', function () {
        $this->actingAs($this->manager)->get(route('admin.catalog.search-words.index', ['search' => 'জুতা']))
            ->assertInertia(fn (Assert $page) => $page->component('admin/catalog/search-words')
                ->has('groups.data', 1)
                ->where('groups.data.0.words', fn ($words) => collect($words)->contains('juta')));
    });

    it('adds, changes and deletes words, each used by the next search and audited', function () {
        searchProduct('Air Fryer');
        expect(searchNames('telchara'))->toBe([]);

        $this->actingAs($this->manager)->post(route('admin.catalog.search-words.store'), ['words' => "air fryer, telchara\nTelchara , "])->assertSessionHasNoErrors();
        $group = SearchWordGroup::query()->latest('id')->firstOrFail();
        expect($group->words)->toBe(['air fryer', 'telchara'])->and(searchNames('telchara'))->toBe(['Air Fryer']);

        $this->patch(route('admin.catalog.search-words.update', $group->public_id), ['words' => 'air fryer, bhaja'])->assertSessionHasNoErrors();
        expect(searchNames('telchara'))->toBe([])->and(searchNames('bhaja'))->toBe(['Air Fryer']);

        $this->delete(route('admin.catalog.search-words.destroy', $group->public_id))->assertSessionHasNoErrors();
        expect(searchNames('bhaja'))->toBe([])
            ->and(AuditLog::query()->where('action', 'like', 'catalog.search_words_%')->pluck('action')->all())
            ->toBe(['catalog.search_words_added', 'catalog.search_words_changed', 'catalog.search_words_deleted']);
    });

    it('refuses one word alone, too many and one too long', function (string $words) {
        $this->actingAs($this->manager)->post(route('admin.catalog.search-words.store'), ['words' => $words])->assertSessionHasErrors('words');
    })->with(['shoe', 'Shoe, shoes', fn () => implode(',', range(100, 121)), fn () => 'shoe, '.str_repeat('a', 41)]);

    it('is staff\'s who keep the catalogue', function () {
        $group = SearchWordGroup::query()->firstOrFail();

        foreach ([User::factory()->create(), testPlatformStaff(PlatformRole::KycManager)] as $other) {
            $this->actingAs($other);
            $this->get(route('admin.catalog.search-words.index'))->assertForbidden();
            $this->post(route('admin.catalog.search-words.store'), ['words' => 'a1, b1'])->assertForbidden();
            $this->patch(route('admin.catalog.search-words.update', $group->public_id), ['words' => 'a1, b1'])->assertForbidden();
            $this->delete(route('admin.catalog.search-words.destroy', $group->public_id))->assertForbidden();
        }
    });
});
