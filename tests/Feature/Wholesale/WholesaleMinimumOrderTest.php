<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockLedger;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Wholesale\Data\WholesaleMinimumRules;
use App\Domain\Wholesale\Data\WholesaleRequirementsCheck;
use App\Domain\Wholesale\Models\Cart;
use App\Domain\Wholesale\Queries\PriceCart;
use App\Domain\Wholesale\WholesaleMinimums;
use App\Domain\Wholesale\WholesaleOrderRequirements;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * The wholesale minimum order rules (D116): every product at least its
 * minimum, and the order at least the minimum amount or quantity, as Admin →
 * Settings → Wholesale order settings says.
 */

beforeEach(function () {
    // These tests are about the rules, so they run with them on, as Banij does.
    config()->set('wholesale.minimum_order_enabled_by_default', true);
});

/**
 * One line per [pieces, unit price] pair, each its own product unless a key is
 * given; a fourth value is the line's subtotal outright.
 *
 * @param  list<array{0: int, 1: string, 2?: string|null, 3?: string}>  $lines
 */
function minOrderCheck(array $lines, ?WholesaleMinimumRules $rules = null): WholesaleRequirementsCheck
{
    $rules ??= app(WholesaleMinimums::class)->current();

    return app(WholesaleOrderRequirements::class)->check($rules, array_map(fn (array $line, int $index) => [
        'key' => $line[2] ?? 'product-'.$index,
        'quantity' => $line[0],
        'subtotal' => isset($line[3])
            ? Money::fromDecimal($line[3], Currency::BDT)
            : Money::fromDecimal($line[1], Currency::BDT)->multipliedBy($line[0]),
        'minimum' => $rules->enabled ? ($rules->perProduct ?? 1) : 1,
    ], $lines, array_keys($lines)));
}

/** @param  array<string, mixed>  $values */
function minOrderSave(array $values): void
{
    app(WholesaleMinimums::class)->save([...WholesaleMinimums::DEFAULTS, ...$values], testPlatformStaff(PlatformRole::SuperAdmin));
}

describe('the rules (default: 3 per product, and ৳500 OR 6 pieces)', function () {
    beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

    it('allows or refuses each example from the owner\'s brief', function (array $lines, bool $allowed) {
        expect(minOrderCheck($lines)->met())->toBe($allowed);
    })->with([
        '3 × ৳200 = ৳600' => [[[3, '200.00']], true],
        '3 × ৳100 = ৳300' => [[[3, '100.00']], false],
        '6 × ৳50 = ৳300' => [[[6, '50.00']], true],
        '2 × ৳500 = ৳1,000' => [[[2, '500.00']], false],
        'A 3 + B 3' => [[[3, '50.00'], [3, '50.00']], true],
        'A 4 + B 2' => [[[4, '100.00'], [2, '100.00']], false],
        'A 3 + B 1, ৳1,000' => [[[3, '300.00'], [1, '100.00']], false],
        '3 for exactly ৳500' => [[[3, '0.00', null, '500.00']], true],
    ]);

    it('counts the same product on two lines as one product', function () {
        // 2 + 1 of one product is 3 of it.
        expect(minOrderCheck([[2, '200.00', 'kettle'], [1, '200.00', 'kettle']])->met())->toBeTrue();
    });

    it('says what is still missing, and when everything is met', function () {
        expect(minOrderCheck([[3, '100.00']])->messages())->toBe(['Add ৳200.00 more or 3 more items to complete your wholesale order.'])
            ->and(minOrderCheck([[2, '500.00']])->messages())->toBe(['Minimum 3 pieces required per product.'])
            ->and(minOrderCheck([[3, '200.00']])->messages())->toBe(['Wholesale order requirements met.']);
    });

    it('asks for both with AND', function () {
        minOrderSave(['logic' => 'and']);

        expect(minOrderCheck([[3, '200.00']])->met())->toBeFalse()   // ৳600 but 3 pieces
            ->and(minOrderCheck([[6, '50.00']])->met())->toBeFalse() // 6 pieces but ৳300
            ->and(minOrderCheck([[6, '100.00']])->met())->toBeTrue()
            ->and(minOrderCheck([[3, '100.00']])->messages())->toBe(['Add ৳200.00 more and 3 more items to complete your wholesale order.']);
    });

    it('leaves out a rule that is switched off', function () {
        minOrderSave(['order_amount_enabled' => false]);
        expect(minOrderCheck([[3, '1000.00']])->met())->toBeFalse(); // only the 6 pieces counts now

        minOrderSave(['order_amount_enabled' => false, 'order_quantity_enabled' => false]);
        expect(minOrderCheck([[3, '10.00']])->met())->toBeTrue();

        minOrderSave(['per_product_enabled' => false]);
        expect(minOrderCheck([[1, '600.00']])->met())->toBeTrue();
    });

    it('asks only one piece of each product when the restrictions are off', function () {
        minOrderSave(['enabled' => false]);

        expect(minOrderCheck([[1, '10.00']])->met())->toBeTrue()
            ->and(minOrderCheck([[1, '10.00']])->toArray()['per_product'])->toBeNull()
            ->and(app(WholesaleMinimums::class)->current()->minimumFor(new Product(['min_order_quantity' => 1])))->toBe(1);
    });

    it('never asks fewer than a product\'s own minimum', function () {
        $rules = app(WholesaleMinimums::class)->current();

        expect($rules->minimumFor(new Product(['min_order_quantity' => 10])))->toBe(10)
            ->and($rules->minimumFor(new Product(['min_order_quantity' => 1])))->toBe(3);
    });
});

describe('the cart', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->account = testAccountWithPackageFeatures([PackageFeature::WholesaleEnabled->value => '1']);
        $this->category = Category::create(['name' => 'Kitchen']);
        $this->warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    });

    function minOrderProduct(string $sku, string $price, int $stock): Product
    {
        $product = Product::create([
            'name' => 'Product '.$sku,
            'sku' => $sku,
            'category_id' => test()->category->id,
            'currency_code' => 'BDT',
            'base_cost' => Money::fromDecimal('10.00', Currency::BDT),
            'wholesale_price' => Money::fromDecimal($price, Currency::BDT),
            'status' => ProductStatus::Active,
            'wholesale_status' => ProductStatus::WholesaleEnabled,
            'package_scope' => PackageScope::AllPackages,
        ]);

        $item = StockItem::create(['warehouse_id' => test()->warehouse->id, 'product_id' => $product->id]);
        app(StockLedger::class)->move($item, null, StockBucket::Available, $stock, StockMovementType::Adjustment);

        return $product;
    }

    function minOrderAdd(BusinessAccount $account, Product $product, int $quantity): TestResponse
    {
        return test()->actingAs($account->owner)->post(route('wholesale.cart.items.store'), ['product' => $product->slug, 'quantity' => $quantity]);
    }

    it('refuses fewer than the minimum, and anything that is not a whole number above zero', function () {
        $kettle = minOrderProduct('MO-KT', '200.00', 50);

        minOrderAdd($this->account, $kettle, 2)->assertSessionHasErrors(['quantity' => 'Order at least 3 units of this product.']);

        foreach ([0, -1, '1.5', 'many'] as $quantity) {
            test()->actingAs($this->account->owner)
                ->post(route('wholesale.cart.items.store'), ['product' => $kettle->slug, 'quantity' => $quantity])
                ->assertSessionHasErrors('quantity');
        }

        minOrderAdd($this->account, $kettle, 3)->assertSessionHasNoErrors();
    });

    it('cannot order a product with fewer in stock than the minimum, and says so', function () {
        $scarce = minOrderProduct('MO-SC', '200.00', 2);

        minOrderAdd($this->account, $scarce, 3)->assertSessionHasErrors(['quantity' => 'Only 2 in stock, fewer than the minimum of 3, so this product cannot be ordered now.']);
    });

    it('shows each requirement met or not, and opens checkout only when the order meets them', function () {
        $cheap = minOrderProduct('MO-CH', '100.00', 50);
        minOrderAdd($this->account, $cheap, 3)->assertSessionHasNoErrors();

        // 3 × ৳100 = ৳300 and 3 pieces: neither ৳500 nor 6 pieces.
        $this->actingAs($this->account->owner)
            ->get(route('wholesale.cart.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cart.ready_for_checkout', false)
                ->where('cart.requirements.met', false)
                ->where('cart.requirements.per_product.met', true)
                ->where('cart.requirements.order_amount.current.amount', '300.00')
                ->where('cart.requirements.order_amount.percent', 60)
                ->where('cart.requirements.order_quantity.current', 3)
                ->where('cart.requirements.messages.0', 'Add ৳200.00 more or 3 more items to complete your wholesale order.')
                ->where('cart.lines.0.min_order_quantity', 3));

        minOrderAdd($this->account, $cheap, 6)->assertSessionHasNoErrors();

        $this->actingAs($this->account->owner)
            ->get(route('wholesale.cart.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cart.ready_for_checkout', true)
                ->where('cart.requirements.met', true)
                ->where('cart.requirements.messages.0', 'Wholesale order requirements met.'));
    });

    it('counts products below their minimum in the subtotal, so it matches the minimum order amount (D127)', function () {
        $mug = minOrderProduct('MO-MG', '340.00', 50);
        $wallet = minOrderProduct('MO-WL', '520.00', 50);
        minOrderAdd($this->account, $mug, 3)->assertSessionHasNoErrors();
        minOrderAdd($this->account, $wallet, 3)->assertSessionHasNoErrors();
        minOrderSave(['per_product' => 4]);

        // Both lines now fall short of 4 pieces: 3 × ৳340 + 3 × ৳520 = ৳2,580.
        $this->actingAs($this->account->owner)
            ->get(route('wholesale.cart.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cart.has_problems', true)
                ->where('cart.subtotal.amount', '2580.00')
                ->where('cart.requirements.order_amount.current.amount', '2580.00')
                ->where('cart.lines.0.line_total.amount', '1020.00')
                ->where('cart.ready_for_checkout', false));

        $this->actingAs($this->account->owner)
            ->get(route('wholesale.checkout.show'))
            ->assertRedirect(route('wholesale.cart.show'));

        Sanctum::actingAs($this->account->owner);

        $this->getJson(route('mobile.v1.wholesale.cart.show'))
            ->assertOk()
            ->assertJsonPath('data.subtotal.amount', '2580.00')
            ->assertJsonPath('data.ready_for_checkout', false);
    });

    it('holds an open cart to the settings as they are now', function () {
        $cheap = minOrderProduct('MO-NW', '100.00', 50);
        minOrderAdd($this->account, $cheap, 3);
        $cart = Cart::query()->where('business_account_id', $this->account->id)->sole();

        expect(app(PriceCart::class)->quote($cart, $this->account)->isReadyForCheckout())->toBeFalse();

        minOrderSave(['order_amount' => '300.00']);

        expect(app(PriceCart::class)->quote($cart, $this->account)->isReadyForCheckout())->toBeTrue();
    });

    it('tells the app the same', function () {
        $cheap = minOrderProduct('MO-AP', '100.00', 50);
        minOrderAdd($this->account, $cheap, 3);
        Sanctum::actingAs($this->account->owner);

        $this->getJson(route('mobile.v1.wholesale.cart.show'))
            ->assertOk()
            ->assertJsonPath('data.ready_for_checkout', false)
            ->assertJsonPath('data.requirements.met', false)
            ->assertJsonPath('data.lines.0.min_order_quantity', 3);
    });
});

describe('Admin → Settings → Wholesale order settings', function () {
    beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

    /** @return array<string, mixed> */
    function minOrderForm(array $overrides = []): array
    {
        return [
            'enabled' => '1', 'per_product_enabled' => '1', 'per_product' => 4,
            'order_amount_enabled' => '1', 'order_amount' => '750.50',
            'order_quantity_enabled' => '0', 'order_quantity' => 8, 'logic' => 'and',
            ...$overrides,
        ];
    }

    it('shows the defaults, and saves new values for every cart and new order', function () {
        $admin = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($admin)
            ->get(route('admin.wholesale-order-settings.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/wholesale-order-settings')
                ->where('settings.per_product', 3)
                ->where('settings.order_amount.amount', '500.00')
                ->where('settings.order_quantity', 6)
                ->where('settings.logic', 'or')
                ->where('can.manage', true));

        $this->actingAs($admin)->put(route('admin.wholesale-order-settings.update'), minOrderForm())->assertSessionHasNoErrors();

        $rules = app(WholesaleMinimums::class)->current();

        expect($rules->perProduct)->toBe(4)
            ->and($rules->orderAmount?->toDecimal())->toBe('750.50')
            ->and($rules->orderQuantity)->toBeNull()
            ->and($rules->logic)->toBe('and');
    });

    it('refuses values that are not positive whole pieces or a positive amount', function (array $bad, string $field) {
        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->put(route('admin.wholesale-order-settings.update'), minOrderForm($bad))
            ->assertSessionHasErrors($field);
    })->with([
        'zero pieces' => [['per_product' => 0], 'per_product'],
        'part of a piece' => [['order_quantity' => '2.5'], 'order_quantity'],
        'no amount' => [['order_amount' => '0'], 'order_amount'],
        'a negative amount' => [['order_amount' => '-5'], 'order_amount'],
        'not a logic' => [['logic' => 'xor'], 'logic'],
    ]);

    it('lets only those who may edit wholesale change it', function () {
        $viewer = testPlatformStaff(PlatformRole::ReportViewer);

        $this->actingAs($viewer)->put(route('admin.wholesale-order-settings.update'), minOrderForm())->assertForbidden();

        expect(app(WholesaleMinimums::class)->current()->perProduct)->toBe(3);
    });
});
