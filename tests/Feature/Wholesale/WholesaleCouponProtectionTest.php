<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\CouponValidator;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\WholesaleLine;
use App\Domain\Billing\Data\WholesalePurchase;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponCategory;
use App\Domain\Billing\Models\CouponEvent;
use App\Domain\Billing\Models\CouponProduct;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Wholesale\Models\WholesaleProfitRule;
use App\Domain\Wholesale\WholesaleDiscountAllocation;
use App\Domain\Wholesale\WholesaleProfitProtection;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Wholesale coupons, profit-protected (D124). Every line keeps its own profit:
 * a discount comes off only lines that can carry it, each within its room;
 * one line's room is never lent to another. A delivery coupon comes off
 * delivery alone. An order's coupon is worked out again when the order changes.
 */

require_once __DIR__.'/../Orders/WholesaleOpsFixtures.php';

function whCouponProduct(string $price, string $cost, ?Category $category = null): Product
{
    $category ??= Category::create(['name' => 'Kitchen '.Str::random(4)]);

    return Product::create([
        'name' => 'Product '.Str::random(5),
        'sku' => 'WH-'.Str::upper(Str::random(6)),
        'category_id' => $category->id,
        'base_cost' => Money::fromDecimal($cost, Currency::BDT),
        'wholesale_price' => Money::fromDecimal($price, Currency::BDT),
    ]);
}

function whCouponLine(Product $product, int $quantity, ?string $price = null): WholesaleLine
{
    $unit = $price === null ? $product->wholesale_price : Money::fromDecimal($price, Currency::BDT);

    return new WholesaleLine('p:'.$product->id, $product->load('category'), null, $quantity, $unit, $unit->multipliedBy($quantity));
}

/** @param  list<WholesaleLine>  $lines */
function whCouponPurchase(array $lines, string $delivery = '0.00'): WholesalePurchase
{
    return new WholesalePurchase($lines, Money::fromDecimal($delivery, Currency::BDT), Currency::BDT);
}

function whCouponCode(array $overrides = []): Coupon
{
    return Coupon::create([
        'code' => 'WH'.Str::upper(Str::random(6)),
        'name' => 'Wholesale promotion',
        'discount_type' => DiscountType::Percentage,
        'value' => 1000,
        'currency_code' => 'BDT',
        'applies_to' => CouponScope::WholesaleOrder,
        'per_account_limit' => null,
        'effective_from' => now()->subDay(),
        'is_active' => true,
        ...$overrides,
    ]);
}

function whCouponCheck(Coupon $coupon, BusinessAccount $account, WholesalePurchase $purchase): CouponOutcome
{
    return app(CouponValidator::class)->validateForWholesale($coupon->code, $account, $purchase);
}

beforeEach(function () {
    $this->account = websiteTestAccount(extra: [PackageFeature::WholesaleEnabled->value => '1']);
});

describe('profit protection', function () {
    it('lets no wholesale coupon work until the general rule is set', function () {
        $coupon = whCouponCode();
        $line = whCouponLine(whCouponProduct('1000.00', '500.00'), 10);

        expect(whCouponCheck($coupon, $this->account, whCouponPurchase([$line]))->reason)->toBe('billing.coupons.refused.not_on_order');

        testWholesaleProfitRule();

        expect(whCouponCheck($coupon, $this->account, whCouponPurchase([$line]))->discount?->toDecimal())->toBe('1000.00');
    });

    it('takes nothing off a product with no cost entered, and never lends its room to another', function () {
        testWholesaleProfitRule();
        $costed = whCouponProduct('1000.00', '950.00');
        $uncosted = whCouponProduct('1000.00', '0.00');
        $coupon = whCouponCode(['discount_type' => DiscountType::Fixed, 'value' => 0, 'amount' => Money::fromDecimal('2000.00', Currency::BDT)]);

        $outcome = whCouponCheck($coupon, $this->account, whCouponPurchase([whCouponLine($costed, 10), whCouponLine($uncosted, 10)]));

        // The costed line can carry 50 × 10 = 500; the other carries nothing.
        expect($outcome->isAccepted)->toBeTrue()
            ->and($outcome->discount?->toDecimal())->toBe('500.00')
            ->and($outcome->allocation['p:'.$costed->id]->toDecimal())->toBe('500.00')
            ->and($outcome->allocation['p:'.$uncosted->id]->toDecimal())->toBe('0.00');
    });

    it('holds each unit to its running cost and least profit, the larger of amount and share', function () {
        testWholesaleProfitRule('20.00', '30.00', basisPoints: 500);
        $product = whCouponProduct('1000.00', '800.00');
        $line = whCouponLine($product, 4);

        // 1000 − 800 − 30 running − max(20, 5% of 1000 = 50) = 120 a unit.
        expect(app(WholesaleProfitProtection::class)->room($line)->toDecimal())->toBe('480.00');
    });

    it('lets a product rule come before its category, and the category before the general', function () {
        testWholesaleProfitRule('100.00', '0.00');
        $category = Category::create(['name' => 'Fans']);
        $product = whCouponProduct('1000.00', '500.00', $category);
        $protection = app(WholesaleProfitProtection::class);

        WholesaleProfitRule::create(['scope' => 'category', 'category_id' => $category->id, 'minimum_profit' => Money::fromDecimal('200.00')]);
        $protection->forget();
        expect($protection->room(whCouponLine($product, 1))->toDecimal())->toBe('300.00');

        WholesaleProfitRule::create(['scope' => 'product', 'product_id' => $product->id, 'minimum_profit' => Money::fromDecimal('400.00')]);
        $protection->forget();
        expect($protection->room(whCouponLine($product, 1))->toDecimal())->toBe('100.00');

        WholesaleProfitRule::query()->where('product_id', $product->id)->update(['coupons_allowed' => false]);
        $protection->forget();
        expect($protection->room(whCouponLine($product, 1))->toDecimal())->toBe('0.00');
    });

    it('shares a discount exactly, each line within its room', function () {
        $shares = WholesaleDiscountAllocation::share(
            Money::fromDecimal('100.00'),
            ['a' => Money::fromDecimal('600.00'), 'b' => Money::fromDecimal('300.00'), 'c' => Money::fromDecimal('100.00')],
            ['a' => Money::fromDecimal('10.00'), 'b' => Money::fromDecimal('1000.00'), 'c' => Money::fromDecimal('1000.00')],
            Currency::BDT,
        );

        // a is held to 10; the 50 it could not take goes to b and c by their size.
        expect(array_map(fn (Money $share) => $share->toDecimal(), $shares))->toBe(['a' => '10.00', 'b' => '67.50', 'c' => '22.50']);
    });
});

describe('what a wholesale coupon is for', function () {
    beforeEach(fn () => testWholesaleProfitRule());

    it('keeps to its products and categories, and asks for its least pieces of them', function () {
        $kitchen = Category::create(['name' => 'Kitchen']);
        $kettle = whCouponProduct('1000.00', '500.00', $kitchen);
        $fan = whCouponProduct('1000.00', '500.00');
        $coupon = whCouponCode(['minimum_quantity' => 5]);
        CouponCategory::create(['coupon_id' => $coupon->id, 'category_id' => $kitchen->id, 'rule' => 'include']);

        expect(whCouponCheck($coupon, $this->account, whCouponPurchase([whCouponLine($kettle, 4), whCouponLine($fan, 10)]))->reason)
            ->toBe('billing.coupons.refused.minimum_quantity');

        $outcome = whCouponCheck($coupon, $this->account, whCouponPurchase([whCouponLine($kettle, 5), whCouponLine($fan, 10)]));

        // 10% of the kettles alone.
        expect($outcome->discount?->toDecimal())->toBe('500.00')
            ->and(array_keys($outcome->allocation))->toBe(['p:'.$kettle->id]);

        CouponProduct::create(['coupon_id' => $coupon->id, 'product_id' => $kettle->id, 'rule' => 'exclude']);

        expect(whCouponCheck($coupon->refresh(), $this->account, whCouponPurchase([whCouponLine($kettle, 5)]))->reason)
            ->toBe('billing.coupons.refused.not_on_order');
    });

    it('takes a delivery coupon off delivery only, never more than delivery costs', function () {
        $coupon = whCouponCode(['applies_to' => CouponScope::WholesaleDelivery, 'value' => 10000]);

        $outcome = whCouponCheck($coupon, $this->account, whCouponPurchase([whCouponLine(whCouponProduct('1000.00', '500.00'), 2)], '150.00'));

        expect($outcome->deliveryDiscount?->toDecimal())->toBe('150.00')
            ->and($outcome->productDiscount()?->toDecimal())->toBe('0.00')
            ->and($outcome->allocation)->toBe([]);
    });

    it('gives free delivery only as far as the products can pay for it', function () {
        $coupon = whCouponCode(['applies_to' => CouponScope::WholesaleDelivery, 'value' => 10000]);

        // One unit that earns 40 cannot pay for a 150 delivery.
        $outcome = whCouponCheck($coupon, $this->account, whCouponPurchase([whCouponLine(whCouponProduct('1000.00', '960.00'), 1)], '150.00'));

        expect($outcome->deliveryDiscount?->toDecimal())->toBe('40.00');
    });

    it('keeps package coupons and wholesale coupons apart', function () {
        $package = Coupon::create(['code' => 'PKGONLY', 'name' => 'P', 'discount_type' => DiscountType::Percentage, 'value' => 1000, 'currency_code' => 'BDT', 'applies_to' => CouponScope::Fees, 'effective_from' => now()->subDay(), 'is_active' => true]);

        expect(whCouponCheck($package, $this->account, whCouponPurchase([whCouponLine(whCouponProduct('1000.00', '500.00'), 2)]))->reason)
            ->toBe('billing.coupons.refused.not_for_wholesale');
    });
});

describe('managing wholesale coupons', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    });

    it('shows the wholesale tab with its profit protection, and saves a wholesale coupon', function () {
        $kettle = whCouponProduct('1000.00', '500.00');

        $this->actingAs($this->admin)->get(route('admin.coupons.index', ['module' => 'wholesale']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('module', 'wholesale')
                ->has('modules', 2)
                ->where('protection.configured', false));

        $this->actingAs($this->admin)->put(route('admin.coupons.profit-rules.general'), [
            'minimum_profit' => '25.00', 'operational_cost' => '10.00',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post(route('admin.coupons.store'), [
            'module' => 'wholesale', 'code' => 'FREESHIP', 'type' => 'percent', 'value' => '100', 'applies_to' => 'wholesale_delivery',
            'minimum_quantity' => 10, 'included_products' => [$kettle->public_id],
        ])->assertSessionHasNoErrors();

        $coupon = Coupon::query()->withCode('FREESHIP')->sole();

        expect($coupon->minimum_quantity)->toBe(10)
            ->and($coupon->productRules()->pluck('rule', 'product_id')->all())->toBe([$kettle->id => 'include'])
            ->and(app(WholesaleProfitProtection::class)->isConfigured())->toBeTrue();
    });

    it('lets a category have its own rule, and takes it away again', function () {
        $category = Category::create(['name' => 'Fans']);

        $this->actingAs($this->admin)->post(route('admin.coupons.profit-rules.store'), [
            'target' => 'category', 'id' => $category->public_id, 'minimum_profit_percent' => '12.5', 'coupons_allowed' => true,
        ])->assertSessionHasNoErrors();

        $rule = WholesaleProfitRule::query()->where('category_id', $category->id)->sole();
        expect($rule->minimum_profit_basis_points)->toBe(1250);

        $this->actingAs($this->admin)->delete(route('admin.coupons.profit-rules.destroy', $rule))->assertSessionHasNoErrors();

        expect(WholesaleProfitRule::query()->count())->toBe(0);
    });

    it('is closed to staff without the coupon permissions', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
            ->put(route('admin.coupons.profit-rules.general'), ['minimum_profit' => '0', 'operational_cost' => '0'])
            ->assertForbidden();
    });
});

describe('a changed order', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        Http::preventStrayRequests();
        testWholesaleProfitRule();
        $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
        $this->stock = wholesaleOpsStock(wholesaleOpsWarehouse());
        $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('500.00'), 'base_cost' => Money::fromDecimal('200.00')])->save();
        // Paid with a 10% coupon held against its payment. (An order line is a
        // snapshot that cannot be written to, so the lines carry no share yet.)
        $this->coupon = whCouponCode(['value' => 1000]);
        $this->order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 10, ['coupon_code' => $this->coupon->code]));
        $this->hold = CouponRedemption::create([
            'coupon_id' => $this->coupon->id, 'business_account_id' => $this->account->id, 'payment_id' => $this->order->payment_id,
            'status' => RedemptionStatus::Redeemed, 'amount' => Money::fromDecimal('500.00'), 'currency_code' => 'BDT', 'redeemed_at' => now(),
        ]);
    });

    it('works the coupon out again on the new quantity, keeping its one use', function () {
        $item = $this->order->items()->sole();

        $request = new OrderAmendment(
            details: new OrderDetailsRevision(customer: [], shippingAddress: [], billingAddress: [], customerNote: null, noteGiven: false, reason: 'The business asked for this change.', internalNote: null, baseRevision: $this->order->refresh()->revision_number, idempotencyKey: (string) Str::uuid()),
            lines: [['id' => $item->public_id, 'sku' => null, 'quantity' => 6, 'unit_price' => null]],
            discount: null, delivery: null, passwordConfirmed: true, twoFactorEnabled: true,
        );

        app(AmendWholesaleOrder::class)->handle($this->staff, $this->order->refresh(), $request);

        // 10% of 6 × 500.
        expect($this->order->refresh()->discount->toDecimal())->toBe('300.00')
            ->and($this->hold->refresh()->amount->toDecimal())->toBe('300.00')
            ->and(CouponRedemption::query()->count())->toBe(1)
            ->and(CouponEvent::query()->where('event', CouponEvent::ADJUSTED)->count())->toBe(1);
    });
});
