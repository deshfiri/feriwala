<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\UserAddress;
use App\Domain\Billing\Actions\ManageDeliveryCharges;
use App\Domain\Billing\Actions\SetDeliveryWeightSettings;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockLedger;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Tax\Data\TaxCharge;
use App\Domain\Tax\Models\TaxExemption;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\Models\TaxRule;
use App\Domain\Wholesale\Actions\OpenCart;
use App\Domain\Wholesale\Actions\SaveCheckoutAddress;
use App\Domain\Wholesale\Data\CheckoutQuote;
use App\Domain\Wholesale\Queries\PriceCheckout;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Addresses, delivery charge and tax at ERP wholesale checkout (P4-7, §14, D19).
 *
 * Delivery is priced by the address's zone and the order's weight, as a customer
 * order is (D160), tax by the one tax engine — per line on what the line sells for after its share of the discount,
 * and on delivery — and none of it is taken from the browser. Addresses are the
 * person's own, kept one of each kind, and never reached by identifier.
 */

beforeEach(function () {
    // Wholesale coupons need the profit rule for all products (D124).
    testWholesaleProfitRule();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->package = wholesaleChargesPackage();
    $this->otherPackage = wholesaleChargesPackage();
    $this->karim = wholesaleChargesAccount($this->package);

    $this->kitchen = Category::create(['name' => 'Kitchen']);
    $this->kettles = Category::create(['name' => 'Kettles', 'parent_id' => $this->kitchen->id]);
    $apparel = Category::create(['name' => 'Apparel']);
    $this->warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);

    // Ten kettles at 2,000 taka and ten shirts at 1,000: 30,000 taka of goods.
    $this->kettle = wholesaleChargesProduct('FW-KT', 'Electric kettle', $this->kettles, '2000.00');
    $this->shirt = wholesaleChargesProduct('FW-SH', 'Polo shirt', $apparel, '1000.00');

    $this->actingAs($this->karim->owner);

    foreach ([$this->kettle, $this->shirt] as $product) {
        $this->post(route('wholesale.cart.items.store'), ['product' => $product->slug, 'quantity' => 10])
            ->assertSessionHasNoErrors();
    }
});

function wholesaleChargesPackage(): Package
{
    return Package::create([
        'slug' => 'charges-'.Str::lower(Str::random(8)),
        'name' => 'Charges package',
        'currency_code' => 'BDT',
        'fee' => Money::fromDecimal('5000.00', Currency::BDT),
        'is_active' => true,
        'is_public' => true,
    ]);
}

function wholesaleChargesAccount(Package $package): BusinessAccount
{
    $account = testBusinessAccount(AccountStatus::Active);

    $subscription = UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => UserPackageStatus::Active,
        'started_at' => now()->subDay(),
        'expires_at' => now()->addYear(),
        'currency_code' => 'BDT',
        'paid_fee' => Money::fromDecimal('5000.00', Currency::BDT),
    ]);

    $account->forceFill(['current_user_package_id' => $subscription->id])->save();

    return $account->refresh();
}

function wholesaleChargesProduct(string $sku, string $name, Category $category, string $price): Product
{
    $product = Product::create([
        'name' => $name,
        'sku' => $sku,
        'category_id' => $category->id,
        'currency_code' => 'BDT',
        'base_cost' => Money::fromDecimal('500.00', Currency::BDT),
        'wholesale_price' => Money::fromDecimal($price, Currency::BDT),
        'min_order_quantity' => 1,
        'status' => ProductStatus::Active,
        'wholesale_status' => ProductStatus::WholesaleEnabled,
        'package_scope' => PackageScope::AllPackages,
    ]);

    $stock = StockItem::create(['warehouse_id' => test()->warehouse->id, 'product_id' => $product->id]);
    app(StockLedger::class)->move($stock, null, StockBucket::Available, 50, StockMovementType::Adjustment);

    return $product;
}

/**
 * Three areas of one district, each in a zone of its own: ৳60 in Mirpur, ৳100 in
 * Savar and ৳120 in Dohar.
 *
 * @return array<string, AddressArea>
 */
function wholesaleChargesZones(): array
{
    deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '60.00');
    deliveryTestRate(FeeType::CustomerDeliverySubDhaka, '100.00');
    deliveryTestRate(FeeType::WebsiteDelivery, '120.00');

    return collect(['Mirpur' => null, 'Savar' => DeliveryArea::SubDhaka, 'Dohar' => DeliveryArea::OutsideDhaka])
        ->map(fn (?DeliveryArea $zone, string $name) => tap(testBillingArea($name))->update(['zone' => $zone]))
        ->all();
}

/**
 * Deliver Karim's order here.
 *
 * @param  array<string, string>  $overrides
 */
function wholesaleChargesShipTo(array $overrides = []): void
{
    app(SaveCheckoutAddress::class)->handle(test()->karim->owner, AddressType::Shipping, wholesaleChargesAddress($overrides));
}

function wholesaleChargesQuote(): CheckoutQuote
{
    $account = test()->karim;

    return app(PriceCheckout::class)->quote(app(OpenCart::class)->find($account->owner, $account), $account);
}

/**
 * The tax charged at each rate, keyed by code.
 *
 * @return array<string, array{net: string, tax: string, mode: string}>
 */
function wholesaleChargesTaxByCode(CheckoutQuote $quote): array
{
    return collect($quote->tax->charges)
        ->mapWithKeys(fn (TaxCharge $charge) => [$charge->code => [
            'net' => $charge->net->toDecimal(),
            'tax' => $charge->tax->toDecimal(),
            'mode' => $charge->mode->value,
        ]])
        ->all();
}

/**
 * A fixed wholesale coupon worth `$amount`, flat Taka (D118).
 */
function wholesaleChargesApplyCoupon(string $amount, CouponScope $scope = CouponScope::WholesaleOrder): void
{
    $coupon = Coupon::create([
        'code' => 'BULK'.Str::upper(Str::random(6)),
        'name' => 'Bulk buyer',
        'discount_type' => DiscountType::Fixed,
        'value' => 0,
        'amount' => Money::fromDecimal($amount),
        'currency_code' => 'BDT',
        'applies_to' => $scope,
        'per_account_limit' => 1,
        'effective_from' => now()->subDay(),
        'is_active' => true,
    ]);

    test()->put(route('wholesale.checkout.coupon.apply'), ['code' => $coupon->code])->assertSessionHasNoErrors();
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function wholesaleChargesAddress(array $overrides = []): array
{
    return [
        'contact_name' => 'Karim Uddin',
        'contact_mobile' => '01712345678',
        'line_1' => 'House 12, Road 5',
        'line_2' => 'Block C',
        'area' => 'Mirpur',
        'city' => 'Dhaka',
        'district' => 'Dhaka',
        'postcode' => '1216',
        ...$overrides,
    ];
}

describe('delivery charge (D160)', function () {
    it('charges the rate of the zone the delivery address is in, with the whole order\'s weight over the free kilogram', function (string $area, string $charge, string $zone, string $rate, string $weight) {
        wholesaleChargesZones();
        // Ten kettles at 450 g, and ten shirts with no weight of their own, taken as 100 g: 5.5 kg.
        $this->kettle->forceFill(['shipping_weight_grams' => 450])->save();
        app(SetDeliveryWeightSettings::class)->handle(User::factory()->create(), 1000, 100, [
            'inside_dhaka' => Money::fromDecimal('10.00'),
            'sub_dhaka' => Money::fromDecimal('0.00'),
            'outside_dhaka' => Money::fromDecimal('20.00'),
        ]);
        wholesaleChargesShipTo(['area' => $area]);

        $quote = wholesaleChargesQuote();

        expect($quote->delivery->toDecimal())->toBe($charge)
            ->and($quote->total->toDecimal())->toBe(bcadd('30000', $charge, 2))
            ->and($quote->deliveryCharge?->area->value)->toBe($zone)
            ->and($quote->deliveryCharge?->base->toDecimal())->toBe($rate)
            ->and($quote->deliveryCharge?->weight?->weightGrams)->toBe(5500)
            ->and($quote->deliveryCharge?->weight?->amount->toDecimal())->toBe($weight);
    })->with([
        // 4.5 kg over: five kilograms started.
        'Inside Dhaka' => ['Mirpur', '110.00', 'inside_dhaka', '60.00', '50.00'],
        'Sub-Dhaka, with no extra per kg' => ['Savar', '100.00', 'sub_dhaka', '100.00', '0.00'],
        'Outside Dhaka' => ['Dohar', '220.00', 'outside_dhaka', '120.00', '100.00'],
    ]);

    it('charges wholesale its own rates where it has them, and the normal ones everywhere else (D166)', function () {
        $areas = wholesaleChargesZones();
        $staff = User::factory()->create();
        // Ten kettles at 450 g: 4.5 kg.
        $this->kettle->forceFill(['shipping_weight_grams' => 450])->save();
        $weigh = fn (?int $included, array $perKg) => app(SetDeliveryWeightSettings::class)->handle($staff, 1000, 0, [
            'inside_dhaka' => Money::fromDecimal('10.00'),
            'sub_dhaka' => Money::fromDecimal('15.00'),
            'outside_dhaka' => Money::fromDecimal('20.00'),
        ], $included, $perKg);
        $set = fn (DeliveryArea $zone, string $normal, ?string $wholesale) => app(ManageDeliveryCharges::class)
            ->setZone($staff, $zone, Money::fromDecimal($normal), $wholesale === null ? null : Money::fromDecimal($wholesale));
        $to = function (string $area): string {
            wholesaleChargesShipTo(['area' => $area]);

            return wholesaleChargesQuote()->delivery->toDecimal();
        };
        $weigh(null, []);

        // Nothing of its own: 4 kg past the first.
        expect($to('Mirpur'))->toBe('100.00');

        $set(DeliveryArea::InsideDhaka, '60.00', '45.00');
        expect($to('Mirpur'))->toBe('85.00')
            ->and($to('Savar'))->toBe('160.00');

        // Its own free weight everywhere, its own rate per kg in one zone; zero is no extra.
        $weigh(3000, ['inside_dhaka' => Money::fromDecimal('5.00'), 'sub_dhaka' => Money::fromDecimal('0.00')]);
        expect($to('Mirpur'))->toBe('55.00')
            ->and($to('Savar'))->toBe('100.00')
            ->and($to('Dohar'))->toBe('160.00')
            // A customer's order in the same place pays as before.
            ->and(app(OrderDeliveryCharges::class)->forLocation($areas['Mirpur'], Currency::BDT, weightGrams: 4500)->amount->toDecimal())->toBe('100.00');

        // Zero is free delivery, and taking it away goes back to the normal charge.
        $weigh(null, []);
        $set(DeliveryArea::SubDhaka, '100.00', '0.00');
        $set(DeliveryArea::InsideDhaka, '60.00', null);
        expect($to('Savar'))->toBe('60.00')
            ->and($to('Mirpur'))->toBe('100.00');
    });

    it('shows the zone, and takes an address by its area whatever its words say', function () {
        $areas = wholesaleChargesZones();
        wholesaleChargesShipTo(['area' => 'Mirpur', 'area_id' => $areas['Dohar']->area_key]);

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.delivery.amount', '120.00')
                ->where('checkout.delivery_priced', true)
                ->where('checkout.delivery_area', DeliveryArea::OutsideDhaka->label())
                ->where('checkout.delivery_free', false)
                ->where('checkout.delivery_weight', null)
                ->where('checkout.delivery_problem', null));
    });

    it('is free where the zone\'s charge is zero, and when the goods are kept at Banij Warehouse', function () {
        wholesaleTestDelivery('0.00');
        wholesaleChargesShipTo();

        expect(wholesaleChargesQuote())
            ->delivery->isZero()->toBeTrue()
            ->isDeliveryPriced()->toBeTrue()
            ->deliverySummary()->toMatchArray(['delivery_free' => true, 'delivery_problem' => null]);
    });

    it('is never free by accident: a zone with no charge, or an address in no known area, cannot be confirmed', function (Closure $arrange, string $problem) {
        $arrange();

        $quote = wholesaleChargesQuote();

        expect($quote->deliveryCharge)->toBeNull()
            ->and($quote->isDeliveryPriced())->toBeFalse()
            ->and($quote->isReadyToConfirm())->toBeFalse()
            ->and($quote->deliveryProblemMessage())->toBe(__($problem));

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.delivery_priced', false)
                ->where('checkout.delivery_problem', __($problem))
                ->where('checkout.ready_to_confirm', false));
    })->with([
        'no charge for the zone' => [function () {
            testBillingArea('Mirpur');
            wholesaleChargesShipTo();
        }, 'wholesale.refused.delivery_not_configured'],
        'only the old flat wholesale charge' => [function () {
            testBillingArea('Mirpur');
            websiteTestFee(FeeType::WholesaleDelivery, 10000);
            wholesaleChargesShipTo();
        }, 'wholesale.refused.delivery_not_configured'],
        'a place Banij does not know' => [function () {
            wholesaleTestDelivery('60.00');
            wholesaleChargesShipTo(['area' => 'Nowhere', 'city' => 'Nowhere', 'district' => '']);
        }, 'wholesale.refused.delivery_address_required'],
        'an area no longer on the list' => [function () {
            wholesaleTestDelivery('60.00');
            wholesaleChargesShipTo(['area_id' => 'gone']);
        }, 'wholesale.refused.delivery_address_required'],
    ]);

    it('charges no delivery on a cart with nothing to buy', function () {
        wholesaleTestDelivery('120.00');

        expect(app(PriceCheckout::class)->quote(null, $this->karim)->delivery->isZero())->toBeTrue();
    });

    it('takes a delivery coupon off the zone\'s charge', function () {
        wholesaleTestDelivery('60.00');
        wholesaleChargesShipTo();
        wholesaleChargesApplyCoupon('45.00', CouponScope::WholesaleDelivery);

        $quote = wholesaleChargesQuote();

        expect($quote->delivery->toDecimal())->toBe('15.00')
            ->and($quote->deliveryDiscount?->toDecimal())->toBe('45.00')
            ->and($quote->total->toDecimal())->toBe('30015.00');
    });
});

describe('tax', function () {
    it('charges no tax when nothing is configured', function () {
        $quote = wholesaleChargesQuote();

        expect($quote->tax->isEmpty())->toBeTrue()
            ->and($quote->total->toDecimal())->toBe('30000.00');
    });

    it('taxes goods after the discount and the delivery charge, and adds it to the total', function () {
        TaxRate::factory()->create();
        TaxRule::factory()->create();
        wholesaleTestDelivery('100.00');
        wholesaleChargesShipTo();
        wholesaleChargesApplyCoupon('3000.00');

        // Goods 30,000 − 3,000 discount = 27,000 at 15% is 4,050; delivery 100 at 15% is 15.
        $this->get(route('wholesale.checkout.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('wholesale/checkout')
                ->where('checkout.subtotal.amount', '30000.00')
                ->where('checkout.discount.amount', '3000.00')
                ->where('checkout.delivery.amount', '100.00')
                ->has('checkout.tax', 1)
                ->where('checkout.tax.0.code', 'vat-standard')
                ->where('checkout.tax.0.net.amount', '27100.00')
                ->where('checkout.tax.0.tax.amount', '4065.00')
                ->where('checkout.tax_added.amount', '4065.00')
                ->where('checkout.total.amount', '31165.00'));
    });

    it('resolves tax on goods by product, then category, then the category above it, then everything', function () {
        TaxRate::factory()->create();
        TaxRate::factory()->code('vat-reduced')->percent(5)->create();
        TaxRate::factory()->code('vat-kettles')->percent(10)->create();
        TaxRate::factory()->zeroRated()->create();
        TaxRule::factory()->create();

        // A rule on the parent category reaches a product in its subcategory.
        TaxRule::factory()->forCategory($this->kitchen->slug)->usingCode('vat-reduced')->create();

        expect(wholesaleChargesTaxByCode(wholesaleChargesQuote()))
            ->toMatchArray([
                'vat-reduced' => ['net' => '20000.00', 'tax' => '1000.00', 'mode' => 'exclusive'],
                'vat-standard' => ['net' => '10000.00', 'tax' => '1500.00', 'mode' => 'exclusive'],
            ]);

        // The product's own category wins over the one above it.
        TaxRule::factory()->forCategory($this->kettles->slug)->usingCode('vat-kettles')->create();

        expect(wholesaleChargesTaxByCode(wholesaleChargesQuote()))
            ->toHaveKey('vat-kettles', ['net' => '20000.00', 'tax' => '2000.00', 'mode' => 'exclusive'])
            ->not->toHaveKey('vat-reduced');

        // And the product itself wins over both, matched whatever the case.
        TaxRule::factory()->forProduct('fw-kt')->usingCode('vat-zero')->create();

        expect(wholesaleChargesTaxByCode(wholesaleChargesQuote()))
            ->toBe(['vat-standard' => ['net' => '10000.00', 'tax' => '1500.00', 'mode' => 'exclusive']]);
    });

    it('shares the discount across lines in proportion, without losing a poisha', function () {
        TaxRate::factory()->create();
        TaxRate::factory()->code('vat-reduced')->percent(5)->create();
        TaxRule::factory()->create();
        TaxRule::factory()->forCategory($this->kitchen->slug)->usingCode('vat-reduced')->create();

        // 1,000.01 taka off 20,000 of kettles and 10,000 of shirts: 666.68 and 333.33.
        wholesaleChargesApplyCoupon('1000.01');

        $quote = wholesaleChargesQuote();

        expect(wholesaleChargesTaxByCode($quote))->toMatchArray([
            'vat-reduced' => ['net' => '19333.32', 'tax' => '966.67', 'mode' => 'exclusive'],
            'vat-standard' => ['net' => '9666.67', 'tax' => '1450.00', 'mode' => 'exclusive'],
        ])
            ->and($quote->tax->taxableTotal()->toDecimal())->toBe('28999.99')
            ->and($quote->total->toDecimal())->toBe('31416.66');
    });

    it('charges no tax to an exempt account', function () {
        TaxRate::factory()->create();
        TaxRule::factory()->create();
        wholesaleTestDelivery('100.00');
        wholesaleChargesShipTo();

        TaxExemption::create([
            'business_account_id' => $this->karim->id,
            'reason' => 'Export processing zone',
            'effective_from' => now()->subDay(),
        ]);

        $quote = wholesaleChargesQuote();

        expect($quote->tax->isEmpty())->toBeTrue()
            ->and($quote->total->toDecimal())->toBe('30100.00');
    });

    it('shows tax already inside the price without adding it again', function () {
        TaxRate::factory()->create();
        TaxRule::factory()->inclusive()->create();

        $quote = wholesaleChargesQuote();

        // 20,000 ÷ 1.15 leaves 2,608.70 of tax; 10,000 ÷ 1.15 leaves 1,304.35.
        expect(wholesaleChargesTaxByCode($quote))
            ->toBe(['vat-standard' => ['net' => '26086.95', 'tax' => '3913.05', 'mode' => 'inclusive']])
            ->and($quote->tax->addedTotal()->isZero())->toBeTrue()
            ->and($quote->total->toDecimal())->toBe('30000.00');
    });
});

describe('addresses', function () {
    it('keeps the billing and shipping address, and is ready to confirm only with both', function () {
        wholesaleTestDelivery();

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.addresses.billing', null)
                ->where('checkout.addresses.shipping', null)
                ->where('checkout.ready_to_confirm', false));

        $this->put(route('wholesale.checkout.addresses.update', 'billing'), wholesaleChargesAddress())
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.addresses.billing.city', 'Dhaka')
                ->where('checkout.addresses.billing.contact_mobile', '01712345678')
                ->where('checkout.addresses.shipping', null)
                ->where('checkout.ready_to_confirm', false));

        $this->put(route('wholesale.checkout.addresses.update', 'shipping'), wholesaleChargesAddress([
            'contact_name' => 'Warehouse desk',
            'line_1' => 'Plot 7, BSCIC',
            'line_2' => '',
            'city' => 'Gazipur',
        ]))->assertSessionHasNoErrors();

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.addresses.shipping.city', 'Gazipur')
                ->where('checkout.addresses.shipping.line_2', null)
                ->where('checkout.addresses.shipping.country', 'BD')
                ->where('checkout.ready_to_confirm', true));
    });

    it('delivers to the billing address when asked', function () {
        $this->put(route('wholesale.checkout.addresses.update', 'billing'), wholesaleChargesAddress())->assertSessionHasNoErrors();
        $this->put(route('wholesale.checkout.addresses.update', 'shipping'), ['same_as_billing' => '1'])->assertSessionHasNoErrors();

        $shipping = UserAddress::query()->currentFor($this->karim->owner->id, AddressType::Shipping)->sole();
        $billing = UserAddress::query()->currentFor($this->karim->owner->id, AddressType::Billing)->sole();

        expect($shipping->toSnapshot())->toBe($billing->toSnapshot());
    });

    it('will not copy a billing address that does not exist', function () {
        $this->put(route('wholesale.checkout.addresses.update', 'shipping'), ['same_as_billing' => '1'])
            ->assertSessionHasErrorsIn('shipping', ['same_as_billing' => __('wholesale.checkout.address.billing_first')]);

        expect(UserAddress::query()->count())->toBe(0);
    });

    it('validates each address in its own error bag and saves nothing it refuses', function (array $overrides, string $field) {
        $this->put(route('wholesale.checkout.addresses.update', 'billing'), wholesaleChargesAddress($overrides))
            ->assertSessionHasErrorsIn('billing', [$field]);

        expect(UserAddress::query()->count())->toBe(0);
    })->with([
        'no contact name' => [['contact_name' => ''], 'contact_name'],
        'no mobile number' => [['contact_mobile' => ''], 'contact_mobile'],
        'a mobile number in words' => [['contact_mobile' => 'call me'], 'contact_mobile'],
        'a mobile number too long' => [['contact_mobile' => str_repeat('1', 21)], 'contact_mobile'],
        'no address' => [['line_1' => ''], 'line_1'],
        'no city' => [['city' => ''], 'city'],
        'a postcode too long' => [['postcode' => str_repeat('1', 17)], 'postcode'],
    ]);

    it('edits the address in place rather than keeping copies', function () {
        $this->put(route('wholesale.checkout.addresses.update', 'billing'), wholesaleChargesAddress())->assertSessionHasNoErrors();
        $this->put(route('wholesale.checkout.addresses.update', 'billing'), wholesaleChargesAddress(['city' => 'Chattogram']))->assertSessionHasNoErrors();

        expect(UserAddress::query()->where('type', AddressType::Billing->value)->pluck('city')->all())->toBe(['Chattogram']);
    });

    it('keeps only what the address form asks for, and prices nothing from it', function () {
        $rahim = wholesaleChargesAccount($this->package);

        $this->put(route('wholesale.checkout.addresses.update', 'billing'), wholesaleChargesAddress([
            'user_id' => $rahim->owner->id,
            'type' => 'permanent',
            'country' => 'US',
            'is_default' => false,
            'delivery' => 0,
            'tax' => 0,
            'total' => 1,
        ]))->assertSessionHasNoErrors();

        $address = UserAddress::query()->sole();

        expect($address->user_id)->toBe($this->karim->owner->id)
            ->and($address->type)->toBe(AddressType::Billing)
            ->and($address->country)->toBe('BD')
            ->and($address->is_default)->toBeTrue();

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page->where('checkout.total.amount', '30000.00'));
    });

    it('never shows or changes another person\'s address', function () {
        $rahim = wholesaleChargesAccount($this->package);

        $this->actingAs($rahim->owner)
            ->put(route('wholesale.checkout.addresses.update', 'billing'), wholesaleChargesAddress(['city' => 'Sylhet']))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->karim->owner)
            ->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page->where('checkout.addresses.billing', null));

        $this->put(route('wholesale.checkout.addresses.update', 'billing'), wholesaleChargesAddress())->assertSessionHasNoErrors();

        expect(UserAddress::query()->where('user_id', $rahim->owner->id)->sole()->city)->toBe('Sylhet');
    });

    it('keeps billing and shipping addresses only', function () {
        $this->put('/wholesale/checkout/addresses/permanent', wholesaleChargesAddress())->assertNotFound();

        expect(UserAddress::query()->count())->toBe(0);
    });

    it('refuses an account whose package does not include wholesale purchasing', function () {
        $this->otherPackage->features()->create(['feature' => PackageFeature::WholesaleEnabled->value, 'value' => '0']);
        $closed = wholesaleChargesAccount($this->otherPackage);

        $this->actingAs($closed->owner)
            ->put(route('wholesale.checkout.addresses.update', 'billing'), wholesaleChargesAddress())
            ->assertForbidden();

        expect(UserAddress::query()->count())->toBe(0);
    });
});
