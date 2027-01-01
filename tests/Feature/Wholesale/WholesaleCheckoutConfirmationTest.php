<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\UserAddress;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockLedger;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\Models\TaxRule;
use App\Domain\Wholesale\Actions\OpenCart;
use App\Domain\Wholesale\Actions\SaveCheckoutAddress;
use App\Domain\Wholesale\Models\Cart;
use App\Domain\Wholesale\Queries\PriceCheckout;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Payment method, order summary and checkout confirmation (P4-8, §14, §26.3).
 *
 * A person confirms the summary they were shown with a gateway that can take the
 * payment. The server prices the checkout again under a lock and records the
 * confirmation only when that summary is still the one priced now; it holds only
 * while that stays true. No payment, order or reservation is made here, and the
 * wallet is not a way to pay for goods.
 */

beforeEach(function () {
    // Wholesale coupons need the profit rule for all products (D124).
    testWholesaleProfitRule();
    $this->seed(RolesAndPermissionsSeeder::class);

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    $this->package = wholesaleConfirmPackage();
    $this->karim = wholesaleConfirmAccount($this->package);

    $category = Category::create(['name' => 'Kitchen']);
    $warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);

    // Ten kettles at 2,000 taka: 20,000 taka.
    $this->kettle = Product::create([
        'name' => 'Electric kettle',
        'sku' => 'FW-KT',
        'category_id' => $category->id,
        'base_cost' => Money::fromDecimal('500.00', Currency::BDT),
        'wholesale_price' => Money::fromDecimal('2000.00', Currency::BDT),
        'min_order_quantity' => 1,
        'status' => ProductStatus::Active,
        'wholesale_status' => ProductStatus::WholesaleEnabled,
        'package_scope' => PackageScope::AllPackages,
    ]);

    $this->stock = StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->kettle->id]);
    app(StockLedger::class)->move($this->stock, null, StockBucket::Available, 50, StockMovementType::Adjustment);

    $this->actingAs($this->karim->owner)
        ->post(route('wholesale.cart.items.store'), ['product' => $this->kettle->slug, 'quantity' => 10])
        ->assertSessionHasNoErrors();

    wholesaleTestDelivery();
    app(SaveCheckoutAddress::class)->handle($this->karim->owner, AddressType::Billing, wholesaleConfirmAddress());
    app(SaveCheckoutAddress::class)->handle($this->karim->owner, AddressType::Shipping, wholesaleConfirmAddress());
});

function wholesaleConfirmPackage(): Package
{
    return Package::create([
        'slug' => 'confirm-'.Str::lower(Str::random(8)),
        'name' => 'Confirm package',
        'fee' => Money::fromDecimal('5000.00', Currency::BDT),
        'currency_code' => 'BDT',
        'is_active' => true,
        'is_public' => true,
    ]);
}

function wholesaleConfirmAccount(Package $package): BusinessAccount
{
    $account = testBusinessAccount(AccountStatus::Active);

    $subscription = UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => UserPackageStatus::Active,
        'started_at' => now()->subDay(),
        'expires_at' => now()->addYear(),
        'paid_fee' => Money::fromDecimal('5000.00', Currency::BDT),
        'currency_code' => 'BDT',
    ]);

    $account->forceFill(['current_user_package_id' => $subscription->id])->save();

    return $account->refresh();
}

/**
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function wholesaleConfirmAddress(array $overrides = []): array
{
    return [
        'contact_name' => 'Karim Uddin',
        'contact_mobile' => '01712345678',
        'line_1' => 'House 12, Road 5',
        'area' => 'Mirpur',
        'city' => 'Dhaka',
        'district' => 'Dhaka',
        'postcode' => '1216',
        ...$overrides,
    ];
}

/**
 * The fingerprint of Karim's checkout as the server prices it right now.
 */
function wholesaleConfirmFingerprint(): string
{
    $account = test()->karim;

    return app(PriceCheckout::class)->quote(app(OpenCart::class)->find($account->owner, $account), $account)->fingerprint();
}

function wholesaleConfirmCart(): Cart
{
    return Cart::query()->where('business_account_id', test()->karim->id)->sole();
}

/**
 * @param  array<string, mixed>  $payload
 */
function wholesaleConfirmPost(array $payload = []): TestResponse
{
    return test()->post(route('wholesale.checkout.confirmation.store'), [
        'payment_method' => 'sslcommerz',
        'fingerprint' => wholesaleConfirmFingerprint(),
        ...$payload,
    ]);
}

describe('payment method and summary', function () {
    it('offers the gateways that can take this payment, and not the wallet', function () {
        $this->get(route('wholesale.checkout.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('wholesale/checkout')
                // The gateway on offer, then the wallet — always shown, and here
                // unusable because this account has no wallet to spend from.
                ->where('checkout.payment_methods', fn ($methods) => collect($methods)->map(fn ($method) => [
                    'name' => $method['name'],
                    'sufficient' => $method['sufficient'],
                    'balance' => $method['balance'],
                ])->all() === [
                    ['name' => 'sslcommerz', 'sufficient' => true, 'balance' => null],
                    ['name' => 'wallet', 'sufficient' => false, 'balance' => null],
                ])
                ->where('checkout.fingerprint', wholesaleConfirmFingerprint())
                ->where('checkout.confirmation', null)
                ->where('checkout.ready_to_confirm', true)
                ->where('checkout.total.amount', '20000.00'));
    });
});

describe('the checkout page', function () {
    it('shows each line with its photo, and lets the person add a delivery address there', function () {
        ProductMedia::create([
            'product_id' => $this->kettle->id,
            'type' => 'image',
            'disk' => 'public',
            'path' => "catalog/products/{$this->kettle->public_id}/1.png",
            'mime_type' => 'image/png',
            'size_bytes' => 100,
            'position' => 1,
        ]);

        $this->get(route('wholesale.checkout.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.lines.0.image', fn (?string $url) => $url !== null && str_contains($url, $this->kettle->public_id.'/1.png'))
                ->where('checkout.new_address.can_create', true)
                ->where('checkout.new_address.types', fn ($types) => count($types) > 0)
                ->has('checkout.new_address.dialling_codes'));
    });

    it('shows a line without a photo as having none', function () {
        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page->where('checkout.lines.0.image', null));
    });
});

describe('confirming', function () {
    it('confirms the summary the person saw, with the payment method they chose', function () {
        $fingerprint = wholesaleConfirmFingerprint();

        wholesaleConfirmPost()->assertSessionHasNoErrors()->assertRedirect();

        $cart = wholesaleConfirmCart();

        expect($cart->payment_method)->toBe('sslcommerz')
            ->and($cart->confirmed_at)->not->toBeNull()
            ->and($cart->confirmed_fingerprint)->toBe($fingerprint)
            ->and($cart->confirmed_total->toDecimal())->toBe('20000.00')
            ->and($cart->currency_code)->toBe('BDT');

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.confirmation.status', 'confirmed')
                ->where('checkout.confirmation.payment_method.label', 'SSLCommerz')
                ->where('checkout.confirmation.total.amount', '20000.00'));
    });

    it('leaves one confirmation when the same summary is confirmed again', function () {
        wholesaleConfirmPost()->assertSessionHasNoErrors();
        $first = wholesaleConfirmCart()->confirmed_at;

        $this->travel(5)->minutes();

        wholesaleConfirmPost()->assertSessionHasNoErrors();

        expect(wholesaleConfirmCart()->confirmed_at?->equalTo($first))->toBeTrue();
    });

    it('refuses a payment method that is not on offer', function (string $method) {
        wholesaleConfirmPost(['payment_method' => $method])
            ->assertSessionHasErrors(['payment_method' => __('wholesale.refused.payment_method_unavailable')]);

        expect(wholesaleConfirmCart()->confirmed_at)->toBeNull();
    })->with([
        'a gateway that is switched off' => ['bkash'],
        'no gateway at all' => ['cash-in-hand'],
    ]);

    it('refuses the wallet when the account has nothing to pay from it', function () {
        wholesaleConfirmPost(['payment_method' => 'wallet'])
            ->assertSessionHasErrors(['payment_method' => __('orders.refused.wallet_insufficient')]);

        expect(wholesaleConfirmCart()->confirmed_at)->toBeNull();
    });

    it('requires a payment method and the summary fingerprint', function () {
        wholesaleConfirmPost(['payment_method' => ''])->assertSessionHasErrors('payment_method');
        wholesaleConfirmPost(['fingerprint' => 'short'])->assertSessionHasErrors('fingerprint');

        expect(wholesaleConfirmCart()->confirmed_at)->toBeNull();
    });

    it('keeps the server\'s figures whatever the browser sends', function () {
        wholesaleConfirmPost([
            'total' => 1,
            'confirmed_total' => '0.01',
            'confirmed_at' => '2020-01-01 00:00:00',
            'currency_code' => 'USD',
            'discount' => '19999.99',
        ])->assertSessionHasNoErrors();

        $cart = wholesaleConfirmCart();

        expect($cart->confirmed_total->toDecimal())->toBe('20000.00')
            ->and($cart->currency_code)->toBe('BDT')
            ->and($cart->confirmed_at?->isAfter(now()->subMinute()))->toBeTrue();
    });

    it('withdraws a confirmation so the order can change', function () {
        wholesaleConfirmPost()->assertSessionHasNoErrors();

        $this->delete(route('wholesale.checkout.confirmation.destroy'))->assertRedirect();

        $cart = wholesaleConfirmCart();

        expect($cart->confirmed_at)->toBeNull()
            ->and($cart->payment_method)->toBeNull()
            ->and($cart->confirmed_fingerprint)->toBeNull();
    });
});

describe('a stale summary', function () {
    it('refuses a summary that changed while the page was open, and confirms nothing', function (Closure $change) {
        $seen = wholesaleConfirmFingerprint();

        $change();

        wholesaleConfirmPost(['fingerprint' => $seen])
            ->assertSessionHasErrors(['fingerprint' => __('wholesale.refused.checkout_changed')]);

        expect(wholesaleConfirmCart()->confirmed_at)->toBeNull();
    })->with([
        'a delivery charge' => [function () {
            FeeRule::query()->update(['is_active' => false]);
            wholesaleTestDelivery('100.00');
        }],
        'a tax rule' => [function () {
            TaxRate::factory()->create();
            TaxRule::factory()->create();
        }],
        'the shipping address' => [fn () => app(SaveCheckoutAddress::class)
            ->handle(test()->karim->owner, AddressType::Shipping, wholesaleConfirmAddress(['city' => 'Gazipur']))],
        'the quantity' => [fn () => test()->post(route('wholesale.cart.items.store'), ['product' => test()->kettle->slug, 'quantity' => 12])],
        'a coupon' => [function () {
            $coupon = Coupon::create([
                'code' => 'BULK'.Str::upper(Str::random(6)),
                'name' => 'Bulk buyer',
                'discount_type' => DiscountType::Fixed,
                'value' => 0,
                'amount' => Money::fromDecimal('500.00'),
                'currency_code' => 'BDT',
                'applies_to' => CouponScope::WholesaleOrder,
                'per_account_limit' => 1,
                'effective_from' => now()->subDay(),
                'is_active' => true,
            ]);

            test()->put(route('wholesale.checkout.coupon.apply'), ['code' => $coupon->code])->assertSessionHasNoErrors();
        }],
    ]);

    it('shows a confirmation that no longer stands, and takes a new one', function () {
        wholesaleConfirmPost()->assertSessionHasNoErrors();

        $this->post(route('wholesale.cart.items.store'), ['product' => $this->kettle->slug, 'quantity' => 12])
            ->assertSessionHasNoErrors();

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.confirmation.status', 'stale')
                ->where('checkout.confirmation.total.amount', '20000.00')
                ->where('checkout.total.amount', '24000.00'));

        wholesaleConfirmPost()->assertSessionHasNoErrors();

        expect(wholesaleConfirmCart()->confirmed_total->toDecimal())->toBe('24000.00');

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page->where('checkout.confirmation.status', 'confirmed'));
    });

    it('sends a changed price back to the cart before anything can be confirmed again', function () {
        wholesaleConfirmPost()->assertSessionHasNoErrors();

        Product::query()->whereKey($this->kettle->id)->update(['wholesale_price' => '2100.00']);

        $this->get(route('wholesale.checkout.show'))->assertRedirect(route('wholesale.cart.show'));

        wholesaleConfirmPost()->assertSessionHasErrors(['cart' => __('wholesale.refused.cart_not_ready')]);

        $this->post(route('wholesale.cart.prices.accept'))->assertSessionHasNoErrors();

        $this->get(route('wholesale.checkout.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.confirmation.status', 'stale')
                ->where('checkout.total.amount', '21000.00'));
    });

    it('will not confirm without both addresses', function () {
        UserAddress::query()->where('type', AddressType::Shipping->value)->delete();

        wholesaleConfirmPost()->assertSessionHasErrors(['addresses' => __('wholesale.refused.addresses_missing')]);

        expect(wholesaleConfirmCart()->confirmed_at)->toBeNull();
    });

    it('will not confirm while delivery has no price: no charge for the zone, or no area known (D160)', function () {
        FeeRule::query()->update(['is_active' => false]);

        wholesaleConfirmPost()->assertSessionHasErrors(['addresses' => __('wholesale.refused.delivery_not_configured')]);

        wholesaleTestDelivery();
        app(SaveCheckoutAddress::class)->handle($this->karim->owner, AddressType::Shipping, wholesaleConfirmAddress(['area' => 'Nowhere', 'city' => 'Nowhere', 'district' => '']));

        wholesaleConfirmPost()->assertSessionHasErrors(['addresses' => __('wholesale.refused.delivery_address_required')]);

        expect(wholesaleConfirmCart()->confirmed_at)->toBeNull();
    });

    it('will not confirm an online payment without a complete billing address', function () {
        app(SaveCheckoutAddress::class)->handle($this->karim->owner, AddressType::Billing, wholesaleConfirmAddress(['postcode' => '']));

        wholesaleConfirmPost()->assertSessionHasErrors(['addresses' => __('wholesale.refused.billing_address_incomplete')]);

        expect(wholesaleConfirmCart()->confirmed_at)->toBeNull();
    });

    it('will not confirm when stock no longer covers the order', function () {
        app(StockLedger::class)->move($this->stock, StockBucket::Available, null, 45, StockMovementType::Adjustment);

        wholesaleConfirmPost()->assertSessionHasErrors(['cart' => __('wholesale.refused.cart_not_ready')]);

        expect(wholesaleConfirmCart()->confirmed_at)->toBeNull();
    });
});

describe('who can confirm', function () {
    it('only ever confirms the requester\'s own cart', function () {
        $fingerprint = wholesaleConfirmFingerprint();
        $rahim = wholesaleConfirmAccount($this->package);

        $this->actingAs($rahim->owner)
            ->post(route('wholesale.checkout.confirmation.store'), ['payment_method' => 'sslcommerz', 'fingerprint' => $fingerprint])
            ->assertSessionHasErrors('cart');

        $this->delete(route('wholesale.checkout.confirmation.destroy'))->assertRedirect();

        expect(wholesaleConfirmCart()->confirmed_at)->toBeNull()
            ->and(Cart::query()->where('business_account_id', $rahim->id)->exists())->toBeFalse();
    });

    it('refuses an account whose package does not include wholesale purchasing', function () {
        $closedPackage = wholesaleConfirmPackage();
        $closedPackage->features()->create(['feature' => PackageFeature::WholesaleEnabled->value, 'value' => '0']);
        $closed = wholesaleConfirmAccount($closedPackage);

        $this->actingAs($closed->owner)
            ->post(route('wholesale.checkout.confirmation.store'), ['payment_method' => 'sslcommerz', 'fingerprint' => str_repeat('a', 64)])
            ->assertForbidden();
    });
});

describe('the schema', function () {
    it('refuses a confirmation that is only half recorded', function () {
        expect(fn () => DB::table('carts')->where('business_account_id', $this->karim->id)->update(['confirmed_at' => now()]))
            ->toThrow(QueryException::class);
    });
});
