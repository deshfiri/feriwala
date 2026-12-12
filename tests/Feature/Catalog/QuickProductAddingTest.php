<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Catalog\Actions\GenerateVariants;
use App\Domain\Catalog\Actions\ManageProductMedia;
use App\Domain\Catalog\Actions\SetPriceTiers;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductAttribute;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\Models\ProductPriceTier;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * D66: adding a product in one go — its photos and variations on the first
 * save, "Save and add another", several photos at once on a saved product,
 * and a draft copied from an existing product.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('public');

    $this->manager = testPlatformStaff(PlatformRole::ProductManager);
    $this->category = Category::create(['name' => 'Clothing']);
    $this->brand = Brand::create(['name' => 'Aarong']);

    $this->size = quickAddAttribute('Size', ['M', 'L', 'XL']);
    $this->colour = quickAddAttribute('Colour', ['Navy', 'Red']);
});

function quickAddAttribute(string $name, array $values): ProductAttribute
{
    $attribute = ProductAttribute::create(['name' => $name]);

    foreach ($values as $position => $value) {
        ProductAttributeValue::create(['product_attribute_id' => $attribute->id, 'value' => $value, 'sort_order' => $position]);
    }

    return $attribute;
}

/**
 * @param  list<string>  $values
 * @return list<string>
 */
function quickAddValues(ProductAttribute $attribute, array $values): array
{
    return $attribute->values()->whereIn('value', $values)->pluck('public_id')->all();
}

/**
 * @return array<string, mixed>
 */
function quickAddPayload(array $overrides = []): array
{
    return [
        'name' => 'Cotton Panjabi',
        // Blank, as the form sends them: the BPC and barcode are generated.
        'sku' => '',
        'barcode' => '',
        'category_id' => Category::query()->value('public_id'),
        'brand_id' => Brand::query()->value('public_id'),
        'base_cost' => '1500.00',
        'wholesale_price' => '2490.00',
        ...$overrides,
    ];
}

describe('a new product with its photos and variations on the first save', function () {
    it('builds every variation ticked and keeps the photos in the order picked, the first as the main photo', function () {
        $response = $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload([
            'variant_values' => [...quickAddValues($this->size, ['M', 'L']), ...quickAddValues($this->colour, ['Navy', 'Red'])],
            'media' => [
                UploadedFile::fake()->image('front.jpg', 400, 400),
                UploadedFile::fake()->image('back.png', 400, 400),
            ],
        ]));

        $product = Product::query()->where('name', 'Cotton Panjabi')->firstOrFail();

        $response->assertRedirect(route('admin.catalog.products.edit', $product->public_id))
            ->assertSessionHasNoErrors();

        $media = $product->media()->orderBy('position')->get();

        expect($product->variants()->count())->toBe(4)
            ->and($media)->toHaveCount(2)
            ->and($media[0]->position)->toBe(1)
            ->and($media[0]->mime_type)->toBe('image/jpeg')
            ->and($media[1]->mime_type)->toBe('image/png');
        Storage::disk('public')->assertExists($media[0]->path);
    });

    it('still saves a product with neither photos nor variations', function () {
        $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload())
            ->assertSessionHasNoErrors();

        $product = Product::query()->where('name', 'Cotton Panjabi')->firstOrFail();

        expect($product->variants()->count())->toBe(0)
            ->and($product->media()->count())->toBe(0);
    });

    it('refuses the whole save, product and all, when the ticks would build too many variations', function () {
        $many = quickAddAttribute('Pattern', array_map(fn (int $i) => "P{$i}", range(1, 40)));

        $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload([
            'variant_values' => [
                ...$this->size->values()->pluck('public_id')->all(),
                ...$many->values()->pluck('public_id')->all(),
            ],
        ]))->assertSessionHasErrors('variant_values');

        expect(Product::query()->where('name', 'Cotton Panjabi')->exists())->toBeFalse()
            ->and(3 * 40)->toBeGreaterThan(GenerateVariants::MAX_COMBINATIONS);
    });

    it('refuses a file that is not a photo or video, before anything is saved', function () {
        $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload([
            'media' => [UploadedFile::fake()->create('price-list.pdf', 20, 'application/pdf')],
        ]))->assertSessionHasErrors('media.0');

        expect(Product::query()->where('name', 'Cotton Panjabi')->exists())->toBeFalse();
    });

    it('saves quantity pricing with the product, exactly as typed', function () {
        $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload([
            'tiers' => [
                ['min_quantity' => '50', 'unit_price' => '2100.50'],
                ['min_quantity' => '10', 'unit_price' => '2300'],
            ],
        ]))->assertSessionHasNoErrors();

        $product = Product::query()->where('name', 'Cotton Panjabi')->firstOrFail();
        $tiers = ProductPriceTier::query()->where('product_id', $product->id)->orderBy('min_quantity')->get();

        expect($tiers->map(fn (ProductPriceTier $tier) => [$tier->product_variant_id, $tier->min_quantity, $tier->unit_price->toDecimal()])->all())
            ->toBe([[null, 10, '2300.00'], [null, 50, '2100.50']]);
    });

    it('refuses the whole save when a quantity price is above the price before it', function () {
        $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload([
            'tiers' => [['min_quantity' => '10', 'unit_price' => '2600.00']],
        ]))->assertSessionHasErrors('tiers');

        expect(Product::query()->where('name', 'Cotton Panjabi')->exists())->toBeFalse()
            ->and(ProductPriceTier::query()->count())->toBe(0);
    });

    it('refuses a quantity band below two units or without a price', function () {
        $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload([
            'tiers' => [['min_quantity' => '1', 'unit_price' => '']],
        ]))->assertSessionHasErrors(['tiers.0.min_quantity', 'tiers.0.unit_price']);

        expect(Product::query()->where('name', 'Cotton Panjabi')->exists())->toBeFalse();
    });

    it('offers the attributes on the new product screen', function () {
        $this->actingAs($this->manager)->get(route('admin.catalog.products.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/catalog/products/form')
                ->has('attributes', 2)
                ->where('attributes.0.name', 'Colour')
                ->where('attributes.0.values.0.value', 'Navy')
                ->where('prefill_category', null));
    });

    it('keeps photos and variations to the first save: an edit refuses them', function () {
        $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload())->assertSessionHasNoErrors();
        $product = Product::query()->where('name', 'Cotton Panjabi')->firstOrFail();

        $this->actingAs($this->manager)->patch(route('admin.catalog.products.update', $product->public_id), quickAddPayload([
            'media' => [UploadedFile::fake()->image('sneaky.jpg')],
        ]))->assertSessionHasErrors('media');

        expect($product->media()->count())->toBe(0);
    });
});

describe('save and add another', function () {
    it('opens a fresh form with the same category straight after saving', function () {
        $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload([
            'after_save' => 'another',
        ]))->assertRedirect(route('admin.catalog.products.create', ['category' => $this->category->public_id]));

        $this->actingAs($this->manager)->get(route('admin.catalog.products.create', ['category' => $this->category->public_id]))
            ->assertInertia(fn (Assert $page) => $page->where('prefill_category', $this->category->public_id));
    });

    it('ignores a category in the address that does not exist', function () {
        $this->actingAs($this->manager)->get(route('admin.catalog.products.create', ['category' => 'not-a-category']))
            ->assertInertia(fn (Assert $page) => $page->where('prefill_category', null));
    });
});

describe('several photos at once on a saved product', function () {
    it('adds every file chosen, in order', function () {
        $product = Product::create([
            'name' => 'Linen Shirt', 'sku' => 'FW-LS-1', 'category_id' => $this->category->id,
            'base_cost' => Money::fromDecimal('900.00', Currency::BDT),
            'wholesale_price' => Money::fromDecimal('1400.00', Currency::BDT),
        ]);

        $this->actingAs($this->manager)->post(route('admin.catalog.products.media.store', $product->public_id), [
            'files' => [
                UploadedFile::fake()->image('one.jpg'),
                UploadedFile::fake()->image('two.jpg'),
                UploadedFile::fake()->image('three.webp'),
            ],
        ])->assertSessionHasNoErrors();

        expect($product->media()->orderBy('position')->pluck('mime_type')->all())
            ->toBe(['image/jpeg', 'image/jpeg', 'image/webp']);
    });
});

describe('duplicating a product', function () {
    beforeEach(function () {
        $this->actingAs($this->manager)->post(route('admin.catalog.products.store'), quickAddPayload([
            'short_description' => 'Hand-stitched.',
            'meta_title' => 'Cotton Panjabi for Eid',
            'net_weight_grams' => '350',
            'variant_values' => [...quickAddValues($this->size, ['M', 'L'])],
            'media' => [UploadedFile::fake()->image('front.jpg', 300, 300), UploadedFile::fake()->image('side.jpg', 300, 300)],
        ]))->assertSessionHasNoErrors();

        $this->source = Product::query()->where('name', 'Cotton Panjabi')->firstOrFail();
    });

    it('makes a draft copy with its own BPC and barcode, the same details, variations and photos, and opens it', function () {
        $response = $this->actingAs($this->manager)->post(route('admin.catalog.products.duplicate', $this->source->public_id));

        $copy = Product::query()->where('name', 'Cotton Panjabi (copy)')->firstOrFail();
        $response->assertRedirect(route('admin.catalog.products.edit', $copy->public_id));

        $sourceMedia = $this->source->media()->orderBy('position')->get();
        $copyMedia = $copy->media()->orderBy('position')->get();

        expect($copy->status)->toBe(ProductStatus::Draft)
            ->and($copy->sku)->not->toBe($this->source->sku)
            ->and($copy->barcode)->not->toBe($this->source->barcode)
            ->and($copy->slug)->not->toBe($this->source->slug)
            ->and($copy->category_id)->toBe($this->source->category_id)
            ->and($copy->brand_id)->toBe($this->source->brand_id)
            ->and($copy->short_description)->toBe('Hand-stitched.')
            ->and($copy->meta_title)->toBe('Cotton Panjabi for Eid')
            ->and($copy->net_weight_grams)->toBe(350)
            ->and($copy->base_cost->toDecimal())->toBe('1500.00')
            ->and($copy->wholesale_price->toDecimal())->toBe('2490.00')
            ->and($copy->variants()->pluck('combination_key')->sort()->values()->all())
            ->toBe($this->source->variants()->pluck('combination_key')->sort()->values()->all())
            ->and($copy->variants()->pluck('sku')->intersect($this->source->variants()->pluck('sku'))->all())->toBe([])
            ->and($copyMedia)->toHaveCount(2)
            // Files of its own, with the same pictures in them.
            ->and($copyMedia[0]->path)->not->toBe($sourceMedia[0]->path)
            ->and(Storage::disk('public')->get($copyMedia[0]->path))->toBe(Storage::disk('public')->get($sourceMedia[0]->path));
    });

    it('copies the quantity pricing of the product and of each variation', function () {
        $medium = $this->source->variants()->orderBy('sort_order')->firstOrFail();

        app(SetPriceTiers::class)->handle($this->manager, $this->source, null, [['min_quantity' => 10, 'unit_price' => '2300.00']]);
        app(SetPriceTiers::class)->handle($this->manager, $this->source, $medium, [['min_quantity' => 20, 'unit_price' => '2250.00']]);

        $this->actingAs($this->manager)->post(route('admin.catalog.products.duplicate', $this->source->public_id));
        $copy = Product::query()->where('name', 'Cotton Panjabi (copy)')->firstOrFail();

        $copyTiers = ProductPriceTier::query()->where('product_id', $copy->id)->with('variant')->orderBy('min_quantity')->get();

        expect($copyTiers->map(fn (ProductPriceTier $tier) => [$tier->variant?->combination_key, $tier->min_quantity, $tier->unit_price->toDecimal()])->all())
            ->toBe([[null, 10, '2300.00'], [$medium->combination_key, 20, '2250.00']]);
    });

    it('leaves the original exactly as it was, and deleting a copy photo keeps the original one', function () {
        $this->actingAs($this->manager)->post(route('admin.catalog.products.duplicate', $this->source->public_id));
        $copy = Product::query()->where('name', 'Cotton Panjabi (copy)')->firstOrFail();

        app(ManageProductMedia::class)->remove($this->manager, $copy->media()->orderBy('position')->firstOrFail());

        $original = $this->source->media()->orderBy('position')->firstOrFail();

        expect($this->source->fresh()->name)->toBe('Cotton Panjabi')
            ->and($this->source->media()->count())->toBe(2);
        Storage::disk('public')->assertExists($original->path);
    });

    it('is refused to anyone who may not add products', function () {
        $owner = testBusinessAccount(AccountStatus::Active)->owner;

        $this->actingAs($owner)->post(route('admin.catalog.products.duplicate', $this->source->public_id))->assertForbidden();

        expect(Product::query()->count())->toBe(1)
            ->and(ProductMedia::query()->count())->toBe(2);
    });
});
