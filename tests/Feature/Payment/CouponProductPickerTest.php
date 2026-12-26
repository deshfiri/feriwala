<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponProduct;
use App\Domain\Billing\Queries\CouponProductChoices;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Wholesale\Actions\ManageWholesaleProfitRules;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A wholesale coupon's products are chosen the way a website coupon's are
 * (owner, 2026-12-26): a panel that searches the catalogue a page at a time,
 * each product with its BPC and first photo, and the chosen ones shown the
 * same way when the coupon is opened again.
 */

function couponPickerProduct(string $name, string $sku, bool $photo = false): Product
{
    $product = websiteTestProduct(['name' => $name, 'sku' => $sku]);

    if ($photo) {
        ProductMedia::create([
            'product_id' => $product->id,
            'type' => ProductMedia::TYPE_IMAGE,
            'disk' => 'public',
            'path' => 'catalog/products/'.$product->public_id.'/front.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 120_000,
            'position' => 1,
        ]);
    }

    return $product;
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::PackageManager);
});

it('lists the catalogue a page at a time, with each product\'s BPC and photo', function () {
    couponPickerProduct('Electric Kettle', 'KETTLE-1', photo: true);

    foreach (range(1, CouponProductChoices::PAGE) as $i) {
        couponPickerProduct(sprintf('Water Bottle %02d', $i), sprintf('BOTTLE-%02d', $i));
    }

    $first = $this->actingAs($this->admin)->getJson(route('admin.coupons.products'))
        ->assertOk()
        ->assertJsonCount(CouponProductChoices::PAGE, 'data')
        ->assertJsonPath('has_more', true);

    expect($first->json('data.0'))->toMatchArray(['name' => 'Electric Kettle', 'sku' => 'KETTLE-1'])
        ->and($first->json('data.0.image'))->toContain('catalog/products/')
        ->and($first->json('data.1.image'))->toBeNull();

    $this->actingAs($this->admin)->getJson(route('admin.coupons.products', ['page' => 2]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('has_more', false);

    $this->actingAs($this->admin)->getJson(route('admin.coupons.products', ['q' => 'KETTLE-1']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.sku', 'KETTLE-1');
});

it('is for staff who may see coupons', function () {
    $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
        ->getJson(route('admin.coupons.products'))
        ->assertForbidden();
});

it('shows the products a coupon holds with their BPC and photo', function () {
    $kettle = couponPickerProduct('Electric Kettle', 'KETTLE-1', photo: true);
    $coupon = Coupon::create([
        'code' => 'BULKPICK',
        'name' => 'Bulk',
        'discount_type' => DiscountType::Fixed,
        'value' => 0,
        'amount' => Money::fromDecimal('100.00', Currency::BDT),
        'currency_code' => 'BDT',
        'applies_to' => CouponScope::WholesaleOrder,
        'effective_from' => now()->subDay(),
        'is_active' => true,
    ]);
    CouponProduct::create(['coupon_id' => $coupon->id, 'product_id' => $kettle->id, 'rule' => CouponProduct::INCLUDE]);

    $this->actingAs($this->admin)->get(route('admin.coupons.show', $coupon))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('coupon.included_products.0.value', $kettle->public_id)
            ->where('coupon.included_products.0.label', 'Electric Kettle')
            ->where('coupon.included_products.0.sku', 'KETTLE-1')
            ->where('coupon.included_products.0.image', fn (?string $image) => str_contains((string) $image, 'catalog/products/'))
            ->where('coupon.excluded_products', []));
});

it('shows a product\'s own profit rule with its BPC and photo on the wholesale tab', function () {
    $kettle = couponPickerProduct('Electric Kettle', 'KETTLE-1', photo: true);
    app(ManageWholesaleProfitRules::class)->saveFor(testPlatformStaff(PlatformRole::SuperAdmin), $kettle, Money::fromDecimal('50.00', Currency::BDT), null, null, true);

    $this->actingAs($this->admin)->get(route('admin.coupons.index', ['module' => 'wholesale']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('protection.overrides.0.target', 'product')
            ->where('protection.overrides.0.label', 'Electric Kettle')
            ->where('protection.overrides.0.sku', 'KETTLE-1')
            ->where('protection.overrides.0.image', fn (?string $image) => str_contains((string) $image, 'catalog/products/')));
});
