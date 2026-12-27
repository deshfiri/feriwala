<?php

use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Models\WebsiteCouponUse;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * A partner's coupons at their website's checkout (D44): what they take off,
 * who may use them, and what they may never do — lose money, or sell under a
 * product's minimum price.
 *
 * The product here sells at 2,600 and costs 1,500 wholesale; delivery is 60.
 */
beforeEach(function () {
    Http::fake();
    Notification::fake();

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    // A Conditional account takes cash on delivery only with wallet cover.
    websiteTestWallet($this->account, '100000.00');
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['domain' => 'shop.test']);
    [$this->credential, $this->secret] = storefrontCredential($this->website, [
        CredentialScope::CatalogRead, CredentialScope::OrdersWrite, CredentialScope::OrdersRead, CredentialScope::CustomersWrite,
    ]);
    websiteTestFee(FeeType::WebsiteDelivery, 6000);

    $this->selection = shopCouponSelection($this->website);
});

function shopCouponSelection(Website $website, array $product = [], string $price = '2600.00', int $units = 50): WebsiteProduct
{
    $selection = WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct($product)->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal($price, Currency::BDT),
        'published_at' => now(),
    ]);

    websiteTestOwnsSelection($selection, $units);

    return $selection;
}

function shopCouponCoupon(array $attributes = [], ?Website $website = null): WebsiteCoupon
{
    foreach (['amount_off', 'min_order_amount', 'max_discount_amount'] as $money) {
        if (is_string($attributes[$money] ?? null)) {
            $attributes[$money] = Money::fromDecimal($attributes[$money], Currency::BDT);
        }
    }

    return WebsiteCoupon::query()->create([
        'website_id' => ($website ?? test()->website)->id,
        'code' => 'EID10',
        'type' => 'percent',
        'currency_code' => 'BDT',
        'percent_off' => isset($attributes['amount_off']) ? null : '10',
        ...(isset($attributes['amount_off']) ? ['type' => 'fixed'] : []),
        ...$attributes,
    ])->refresh();
}

/**
 * @param  array<string, mixed>  $body
 */
function shopCouponQuote(array $body = []): TestResponse
{
    return storefrontCall(test()->credential, test()->secret, 'checkout/quote', method: 'POST', body: (string) json_encode([
        'items' => [['sku' => test()->selection->product->sku, 'quantity' => 2]],
        'payment_method' => 'cod',
        'delivery' => ['area_id' => deliveryTestAreaId()],
        'coupon_code' => 'eid10 ',
        ...$body,
    ]), overrides: ['headers' => ['Content-Type' => 'application/json']]);
}

/**
 * Place the order a quote describes.
 *
 * @param  array<string, mixed>  $overrides
 */
function shopCouponOrder(TestResponse $quote, array $overrides = [], string $phone = '01712345678'): TestResponse
{
    $data = $quote->json('data');
    $money = fn (array $value) => ['amount' => $value['amount'], 'currency' => $value['currency']];

    return storefrontCall(test()->credential, test()->secret, 'orders', method: 'POST', body: (string) json_encode([
        'storefront_order_reference' => 'SF-'.Str::random(8),
        'placed_at' => now()->toIso8601String(),
        'customer' => ['name' => 'Ayesha Rahman', 'phone' => $phone, 'is_guest' => true],
        'shipping_address' => ['line1' => 'House 12', 'city' => 'Dhaka', 'district' => 'Dhaka', 'country' => 'BD', 'area_id' => deliveryTestAreaId()],
        'items' => array_map(fn (array $line) => ['sku' => $line['sku'], 'quantity' => $line['quantity'], 'unit_price' => $money($line['unit_price'])], $data['items']),
        'totals' => array_map($money, array_intersect_key($data, array_flip(['subtotal', 'discount', 'shipping', 'tax', 'grand_total']))),
        'payment' => ['method' => 'cod'],
        'coupon_code' => 'eid10',
        ...$overrides,
    ]), overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']]);
}

function shopCouponRefused(TestResponse $response, string $reason): void
{
    $response->assertStatus(422)
        ->assertJsonPath('error.code', 'coupon_not_applicable')
        ->assertJsonPath('error.details.reason', $reason);
}

it('takes a percentage off, and the order placed with it keeps the code and discount', function () {
    $coupon = shopCouponCoupon();

    $quote = shopCouponQuote()->assertOk()
        ->assertJsonPath('data.subtotal.amount', '5200.00')
        ->assertJsonPath('data.discount.amount', '520.00')
        ->assertJsonPath('data.coupon.code', 'EID10')
        ->assertJsonPath('data.coupon.discount.amount', '520.00')
        ->assertJsonPath('data.items.0.line_subtotal.amount', '5200.00')
        ->assertJsonPath('data.items.0.line_total.amount', '4680.00')
        ->assertJsonPath('data.grand_total.amount', '4740.00');

    // A quote uses nothing.
    expect(WebsiteCouponUse::query()->count())->toBe(0);

    shopCouponOrder($quote)->assertCreated();

    $order = websiteTestOrders()->sole();

    expect($order->coupon_code)->toBe('EID10')
        ->and($order->discount->toDecimal())->toBe('520.00')
        ->and($order->total->toDecimal())->toBe('4740.00')
        ->and($order->items()->sole()->discount->toDecimal())->toBe('520.00')
        ->and($order->payment->amount->toDecimal())->toBe('4740.00')
        ->and(WebsiteCouponUse::query()->sole()->only(['website_coupon_id', 'order_id']))->toBe(['website_coupon_id' => $coupon->id, 'order_id' => $order->id]);
});

it('takes a fixed amount off, and holds a percentage to its maximum', function () {
    shopCouponCoupon(['amount_off' => '300']);
    shopCouponCoupon(['code' => 'HALF', 'percent_off' => '30', 'max_discount_amount' => '450']);

    shopCouponQuote()->assertOk()->assertJsonPath('data.discount.amount', '300.00');
    shopCouponQuote(['coupon_code' => 'half'])->assertOk()->assertJsonPath('data.discount.amount', '450.00');
});

it('refuses a code with no coupon, one switched off, not started or ended', function () {
    shopCouponRefused(shopCouponQuote(), 'unknown');

    $coupon = shopCouponCoupon();
    $coupon->forceFill(['is_active' => false])->save();
    shopCouponRefused(shopCouponQuote(), 'inactive');

    $coupon->forceFill(['is_active' => true, 'starts_at' => now()->addHour()])->save();
    shopCouponRefused(shopCouponQuote(), 'not_started');

    $coupon->forceFill(['starts_at' => null, 'expires_at' => now()->subMinute()])->save();
    shopCouponRefused(shopCouponQuote(), 'expired');
});

it('never takes another website\'s coupon', function () {
    $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    shopCouponCoupon(website: $other);

    shopCouponRefused(shopCouponQuote(), 'unknown');
});

it('asks for the minimum order first', function () {
    shopCouponCoupon(['min_order_amount' => '6000']);

    $refused = shopCouponQuote();
    shopCouponRefused($refused, 'minimum_order');
    $refused->assertJsonPath('error.details.minimum.amount', '6000.00');

    shopCouponQuote(['items' => [['sku' => $this->selection->product->sku, 'quantity' => 3]]])
        ->assertOk()
        ->assertJsonPath('data.discount.amount', '780.00');
});

it('discounts only the products it is for, and only as many pieces as it says', function () {
    $other = shopCouponSelection($this->website);
    $coupon = shopCouponCoupon(['applies_to' => 'products']);
    $items = ['items' => [
        ['sku' => $this->selection->product->sku, 'quantity' => 2],
        ['sku' => $other->product->sku, 'quantity' => 3],
    ]];

    shopCouponRefused(shopCouponQuote($items), 'no_matching_items');

    $coupon->products()->sync([$other->product_id]);
    $quote = shopCouponQuote($items)->assertOk()->assertJsonPath('data.discount.amount', '780.00');

    shopCouponOrder($quote)->assertCreated();
    $lines = websiteTestOrders()->sole()->items()->orderBy('line_number')->get();

    expect($lines[0]->discount->toDecimal())->toBe('0.00')
        ->and($lines[1]->discount->toDecimal())->toBe('780.00');

    $coupon->forceFill(['eligible_quantity' => 1])->save();
    shopCouponQuote($items)->assertOk()->assertJsonPath('data.discount.amount', '260.00');
});

it('discounts a category with or without the ones below it, and the shop\'s own categories', function () {
    $parent = Category::create(['name' => 'Home', 'slug' => 'home-'.Str::random(5), 'is_active' => true]);
    $child = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen-'.Str::random(5), 'is_active' => true, 'parent_id' => $parent->id]);
    $this->selection->product->forceFill(['category_id' => $child->id])->save();

    $coupon = shopCouponCoupon(['applies_to' => 'categories']);
    $coupon->categories()->sync([$parent->id]);

    shopCouponQuote()->assertOk()->assertJsonPath('data.discount.amount', '520.00');

    $coupon->forceFill(['include_subcategories' => false])->save();
    shopCouponRefused(shopCouponQuote(), 'no_matching_items');
});

it('discounts only the brands it is for', function () {
    $brand = Brand::query()->create(['name' => 'Walton', 'slug' => 'walton-'.Str::random(5), 'is_active' => true]);
    $coupon = shopCouponCoupon(['applies_to' => 'brands']);
    $coupon->brands()->sync([$brand->id]);

    shopCouponRefused(shopCouponQuote(), 'no_matching_items');

    $this->selection->product->forceFill(['brand_id' => $brand->id])->save();
    shopCouponQuote()->assertOk()->assertJsonPath('data.discount.amount', '520.00');
});

it('stops at its total uses, and gives a use back when the order is cancelled', function () {
    shopCouponCoupon(['usage_limit' => 1]);

    $quote = shopCouponQuote()->assertOk();
    shopCouponOrder($quote)->assertCreated();

    shopCouponRefused(shopCouponQuote(), 'used_up');
    shopCouponRefused(shopCouponOrder($quote, phone: '01812345678'), 'used_up');

    expect(websiteTestOrders()->count())->toBe(1);

    Order::query()->whereKey(websiteTestOrders()->sole()->id)->toBase()->update(['status' => OrderStatus::Cancelled->value, 'cancelled_at' => now(), 'cancellation_reason' => 'Test']);

    shopCouponQuote()->assertOk();
});

it('stops one customer at their own limit, by mobile number, and not another', function () {
    shopCouponCoupon(['usage_limit_per_customer' => 1]);

    $quote = shopCouponQuote()->assertOk();
    shopCouponOrder($quote)->assertCreated();

    shopCouponRefused(shopCouponQuote(['customer_mobile' => '+880 1712-345678']), 'customer_limit');
    shopCouponRefused(shopCouponOrder($quote), 'customer_limit');

    shopCouponQuote(['customer_mobile' => '01812345678'])->assertOk();
    shopCouponOrder($quote, phone: '01812345678')->assertCreated();
});

it('answers the same request again with its own order, even when the coupon has run out', function () {
    shopCouponCoupon(['usage_limit' => 1]);
    $quote = shopCouponQuote()->assertOk();
    $data = $quote->json('data');
    $money = fn (array $value) => ['amount' => $value['amount'], 'currency' => $value['currency']];
    $body = (string) json_encode([
        'storefront_order_reference' => 'SF-SAME',
        'customer' => ['name' => 'Ayesha', 'phone' => '01712345678'],
        'shipping_address' => ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD', 'area_id' => deliveryTestAreaId()],
        'items' => array_map(fn (array $line) => ['sku' => $line['sku'], 'quantity' => $line['quantity'], 'unit_price' => $money($line['unit_price'])], $data['items']),
        'totals' => array_map($money, array_intersect_key($data, array_flip(['subtotal', 'discount', 'shipping', 'tax', 'grand_total']))),
        'payment' => ['method' => 'cod'],
        'coupon_code' => 'EID10',
    ]);
    $key = (string) Str::uuid();
    $send = fn () => storefrontCall($this->credential, $this->secret, 'orders', method: 'POST', body: $body, overrides: ['headers' => ['Idempotency-Key' => $key, 'Content-Type' => 'application/json']]);

    $first = $send()->assertCreated();
    $again = $send();

    $again->assertSuccessful();

    expect($again->json('data.id'))->toBe($first->json('data.id'))
        ->and(websiteTestOrders()->count())->toBe(1);
});

it('refuses the order when the coupon\'s discount is claimed differently', function () {
    shopCouponCoupon();
    $quote = shopCouponQuote()->assertOk();

    shopCouponOrder($quote, ['coupon_code' => null])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'price_mismatch');

    expect(websiteTestOrders()->count())->toBe(0);
});

it('refuses, never trims, a coupon that would lose money on the sale', function () {
    // Wholesale 3,000 for two, and a 1% Platform fee on the products: at most 2,169.69 off 5,200.
    $coupon = shopCouponCoupon(['amount_off' => '2150']);
    shopCouponQuote()->assertOk()->assertJsonPath('data.discount.amount', '2150.00');

    $coupon->forceFill(['amount_off' => Money::fromDecimal('2170', Currency::BDT)])->save();
    shopCouponRefused(shopCouponQuote(), 'too_large');

    // Paid online the Platform fee starts at 0%, but the Partner carries the 3% gateway fee by default (D54), so less fits.
    shopCouponQuote(['payment_method' => 'online'])->assertUnprocessable();
    $coupon->forceFill(['amount_off' => Money::fromDecimal('2000', Currency::BDT)])->save();
    shopCouponQuote(['payment_method' => 'online'])->assertOk()->assertJsonPath('data.discount.amount', '2000.00');

    // When the shop has its customers cover the fee, neither charge comes off the Partner, so a little more fits.
    $this->website->forceFill(['payment_config' => [...(array) $this->website->payment_config, 'gateway_fee' => ['customer_pays' => true]]])->save();
    $coupon->forceFill(['amount_off' => Money::fromDecimal('2170', Currency::BDT)])->save();
    shopCouponQuote(['payment_method' => 'online'])->assertOk()->assertJsonPath('data.discount.amount', '2170.00');

    $coupon->forceFill(['amount_off' => Money::fromDecimal('9000', Currency::BDT)])->save();
    shopCouponRefused(shopCouponQuote(), 'too_large');
});

it('counts the Platform fee the order would be placed under when deciding whether a coupon loses money', function () {
    $this->admin = User::factory()->create();

    // 2,170 off two at 2,600 leaves 30 over the 3,000 wholesale: less than 1% of the 3,030 of products.
    $coupon = shopCouponCoupon(['amount_off' => '2170']);
    shopCouponRefused(shopCouponQuote(), 'too_large');

    // No Platform fee: the 30 is enough.
    platformFeeRate(PlatformFeeCategory::PartnerCod, '0');
    shopCouponQuote()->assertOk()->assertJsonPath('data.discount.amount', '2170.00');

    // 2%: 2,150 off leaves 50, less than the 61 on 3,050; 2,100 off leaves 100, more than the 62 on 3,100.
    platformFeeRate(PlatformFeeCategory::PartnerCod, '2');
    $coupon->forceFill(['amount_off' => Money::fromDecimal('2150', Currency::BDT)])->save();
    shopCouponRefused(shopCouponQuote(), 'too_large');
    $coupon->forceFill(['amount_off' => Money::fromDecimal('2100', Currency::BDT)])->save();
    shopCouponQuote()->assertOk()->assertJsonPath('data.discount.amount', '2100.00');
});

it('counts the online rate and the payment gateway fee together on an order paid online, and never the cash on delivery rate', function () {
    $this->admin = User::factory()->create();
    shopCouponCoupon(['amount_off' => '2000']);

    // 2,000 off leaves 200 over the 3,000 wholesale. The gateway fee is 3% of the 3,260 paid: 97.80.
    platformFeeRate(PlatformFeeCategory::PartnerCod, '20');
    shopCouponQuote(['payment_method' => 'online'])->assertOk()->assertJsonPath('data.discount.amount', '2000.00');

    // 3% of the 3,200 of products is 96 more: 193.80 in all still fits.
    platformFeeRate(PlatformFeeCategory::PartnerOnline, '3');
    shopCouponQuote(['payment_method' => 'online'])->assertOk()->assertJsonPath('data.discount.amount', '2000.00');

    // 4% is 128: 225.80 in all does not.
    platformFeeRate(PlatformFeeCategory::PartnerOnline, '4');
    shopCouponRefused(shopCouponQuote(['payment_method' => 'online']), 'too_large');
});

it('refuses a coupon that takes a Non-Conditional shop under the minimum price', function () {
    $this->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    $coupon = shopCouponCoupon(['amount_off' => '1200']);

    // Minimum 2,000 each: 1,200 off two at 2,600 is exactly the minimum.
    shopCouponQuote()->assertOk();

    $coupon->forceFill(['amount_off' => Money::fromDecimal('1201', Currency::BDT)])->save();
    shopCouponRefused(shopCouponQuote(), 'too_large');
});

it('tells the storefront whether to show a coupon box, and never the codes', function () {
    storefrontCall($this->credential, $this->secret, 'site')->assertOk()->assertJsonPath('data.checkout.coupons', false);

    $coupon = shopCouponCoupon();
    $site = storefrontCall($this->credential, $this->secret, 'site')->assertOk()->assertJsonPath('data.checkout.coupons', true);
    expect($site->getContent())->not->toContain('EID10');

    $coupon->forceFill(['expires_at' => now()->subMinute()])->save();
    storefrontCall($this->credential, $this->secret, 'site')->assertOk()->assertJsonPath('data.checkout.coupons', false);
});

it('quotes without a coupon exactly as before', function () {
    shopCouponCoupon();

    shopCouponQuote(['coupon_code' => null])->assertOk()
        ->assertJsonPath('data.discount.amount', '0.00')
        ->assertJsonPath('data.coupon', null)
        ->assertJsonPath('data.grand_total.amount', '5260.00');
});
