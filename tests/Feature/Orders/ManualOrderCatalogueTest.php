<?php

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockLedger;
use App\Domain\Order\Data\WebsiteCouponClaim;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\PriceWebsiteOrder;
use App\Domain\Order\Queries\StorefrontProductOptions;
use App\Domain\Order\WebsiteOrderLanding;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Tax\Enums\TaxMode;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\Models\TaxRule;
use App\Domain\Website\Actions\UpdateWebsiteProduct;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * Manual orders (D144): with or without a storefront, from the whole eligible
 * catalogue, and never discounted past the Partner's own profit.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    websiteTestFee(FeeType::WebsiteDelivery, 6000);

    $this->chain = addressTestLocationChain();
    $this->account = manualOrderTestAccount();
    $this->partner = $this->account->owner;
});

function manualOrderTestAccount(bool $sells = true): BusinessAccount
{
    $account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => $sells ? '1' : '0',
        PackageFeature::WholesaleEnabled->value => '1',
        // Nothing may be published at all: a manual order takes none of it.
        PackageFeature::ProductPublishLimit->value => '0',
    ]);
    websiteTestWallet($account, '100000.00');

    return $account;
}

function manualOrderTestStorefront(): Website
{
    return Website::factory()->forAccount(test()->account)->active()->create(['name' => 'Alpha shop']);
}

/**
 * A product Banij has in stock. Wholesale ৳1500, suggested ৳2500, minimum ৳2000.
 *
 * @param  array<string, mixed>  $attributes
 */
function manualOrderTestProduct(array $attributes = [], int $stock = 50): Product
{
    $product = websiteTestProduct($attributes);
    $item = StockItem::create(['warehouse_id' => Warehouse::query()->sole()->id, 'product_id' => $product->id]);
    app(StockLedger::class)->move($item, null, StockBucket::Available, $stock, StockMovementType::Adjustment);

    return $product;
}

function manualOrderTestListing(Website $website, Product $product, string $price, WebsiteProductStatus $status = WebsiteProductStatus::Published): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => $product->id,
        'status' => $status,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal($price, Currency::BDT),
        'published_at' => $status === WebsiteProductStatus::Published ? now() : null,
    ]);
}

/**
 * @param  array<string, int>  $items  quantity by SKU
 * @param  array<string, mixed>  $overrides
 */
function manualOrderTestPlace(string $storefront, array $items, array $overrides = []): TestResponse
{
    return test()->actingAs(test()->partner)->post(route('store-orders.store'), [
        'storefront' => $storefront,
        'token' => (string) Str::uuid(),
        'customer_name' => 'Ayesha Rahman',
        'customer_phone' => '01712-345678',
        'division_id' => test()->chain['division']->id,
        'district_id' => test()->chain['district']->id,
        'upazila_id' => test()->chain['upazila']->id,
        'union_id' => test()->chain['union']->id,
        'line1' => 'House 12, Road 3',
        'items' => manualOrderTestItems($items),
        ...$overrides,
    ]);
}

/**
 * @param  array<string, int>  $items
 * @param  array<string, mixed>  $overrides
 */
function manualOrderTestQuote(string $storefront, array $items, array $overrides = []): TestResponse
{
    return test()->actingAs(test()->partner)->postJson(route('store-orders.quote'), [
        'storefront' => $storefront,
        'items' => manualOrderTestItems($items),
        ...$overrides,
    ]);
}

/**
 * @param  array<string, int>  $items
 * @return list<array{sku: string, quantity: int}>
 */
function manualOrderTestItems(array $items): array
{
    return array_map(fn (string $sku) => ['sku' => $sku, 'quantity' => $items[$sku]], array_keys($items));
}

/** @return Builder<Order> */
function manualOrderTestOrders(): Builder
{
    return Order::query()->where('source', OrderSource::Website);
}

/**
 * @param  array<string, mixed>  $change
 */
function manualOrderTestEdit(Order $order, array $change): TestResponse
{
    return test()->actingAs(test()->partner)->post(route('store-orders.lines', $order->public_id), [
        'reason' => 'The customer changed their mind.',
        'base_revision' => $order->revision_number,
        'idempotency_key' => (string) Str::uuid(),
        ...$change,
    ]);
}

describe('without a storefront', function () {
    it('offers the business itself, and places the order under its registered name', function () {
        $product = manualOrderTestProduct();

        $this->actingAs($this->partner)->get(route('store-orders.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('storefronts', 1)
                ->where('storefronts.0.value', 'business')
                ->where('storefronts.0.label', $this->account->name)
                ->where('storefronts.0.payment_methods', fn ($methods) => in_array('cod', $methods->all(), true)));

        // Looking and pricing writes nothing.
        manualOrderTestQuote('business', [$product->sku => 2])->assertOk()->assertJsonPath('data.subtotal.amount', '5000.00');
        expect(Website::query()->withManualChannel()->count())->toBe(0);

        manualOrderTestPlace('business', [$product->sku => 2])->assertSessionHasNoErrors();

        $order = manualOrderTestOrders()->sole();

        expect($order->placed_manually)->toBeTrue()
            ->and($order->website?->name)->toBe($this->account->name)
            ->and($order->subtotal->toDecimal())->toBe('5000.00')
            ->and($order->total->toDecimal())->toBe('5060.00')
            ->and($order->items()->sole()->website_product_id)->toBeNull();

        $this->actingAs($this->partner)->get(route('store-orders.show', $order->public_id))->assertOk();
    });

    it('is no website: in no list or count of them, and with nothing to manage', function () {
        manualOrderTestPlace('business', [manualOrderTestProduct()->sku => 1])->assertSessionHasNoErrors();

        $channel = manualOrderTestOrders()->sole()->website;

        expect(Website::query()->count())->toBe(0)
            ->and(Website::accountHasOpen($this->account->id))->toBeFalse()
            ->and(WebsiteProduct::query()->count())->toBe(0);

        $this->actingAs($this->partner)->get('/websites/'.$channel->public_id)->assertNotFound();
    });

    it('keeps one record for all its orders, under the name the business has now', function () {
        $product = manualOrderTestProduct();

        manualOrderTestPlace('business', [$product->sku => 1])->assertSessionHasNoErrors();
        $this->account->forceFill(['name' => 'Renamed Traders'])->save();
        $this->partner = $this->partner->fresh();
        manualOrderTestPlace('business', [$product->sku => 2])->assertSessionHasNoErrors();

        expect(manualOrderTestOrders()->count())->toBe(2)
            ->and(Website::query()->withManualChannel()->sole()->name)->toBe('Renamed Traders');
    });

    it('finds the business\'s own earlier customers', function () {
        manualOrderTestPlace('business', [manualOrderTestProduct()->sku => 1])->assertSessionHasNoErrors();

        $this->actingAs($this->partner)->getJson(route('store-orders.customers', ['storefront' => 'business', 'search' => 'Ayesha']))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Ayesha Rahman');
    });

    it('is only for a business with no live storefront', function () {
        manualOrderTestStorefront();

        manualOrderTestPlace('business', [manualOrderTestProduct()->sku => 1])->assertNotFound();

        expect(manualOrderTestOrders()->count())->toBe(0);
    });

    it('is not offered on a package without Partner Selling', function () {
        $this->account = manualOrderTestAccount(sells: false);
        $this->partner = $this->account->owner;

        $this->actingAs($this->partner)->get(route('store-orders.create'))
            ->assertInertia(fn (Assert $page) => $page->has('storefronts', 0));

        manualOrderTestPlace('business', [manualOrderTestProduct()->sku => 1])->assertNotFound();
    });
});

describe('paid online without a storefront', function () {
    beforeEach(function () {
        $settings = app(SettingsRepository::class);
        $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
        $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
        $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

        manualOrderTestPlace('business', [manualOrderTestProduct()->sku => 1], [
            'payment_method' => 'online',
            'payment_window_minutes' => 1440,
            'customer_email' => 'ayesha@example.com',
            'send_email' => true,
        ])->assertSessionHasNoErrors();
        $this->order = manualOrderTestOrders()->sole();
        auth()->logout();
    });

    it('tells the customer how the payment went, never sending them to Banij\'s sign-in page', function (PaymentStatus $status, string $title) {
        $this->order->payment->forceFill(['status' => $status])->saveQuietly();

        $page = $this->post(route('website-orders.payment.return', $this->order->public_id))->assertStatus(303)->headers->get('Location');

        $this->get($page)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee($title)
            ->assertSee($this->account->name);
        $this->get($page, ['Accept-Language' => 'bn'])->assertOk()->assertDontSee($title);
    })->with([
        'confirming' => [PaymentStatus::Pending, 'Checking your payment'],
        'paid' => [PaymentStatus::Paid, 'Payment received'],
        'not finished' => [PaymentStatus::Initiated, 'Payment not completed'],
    ]);

    it('says the money goes back when it came in for an order that is over', function () {
        $page = app(WebsiteOrderLanding::class)->for($this->order, 'return');
        $this->order->payment->forceFill(['status' => PaymentStatus::Paid])->saveQuietly();
        $this->order->forceFill(['status' => OrderStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => 'Not paid in time.'])->saveQuietly();

        $this->get($page)->assertOk()->assertSee('Your payment will be sent back')->assertDontSee('Payment received');
    });

    it('opens only from its own signed address', function () {
        $this->get(route('payments.result', ['order' => $this->order->public_id, 'payment' => 'return']))->assertForbidden();
    });
});

describe('the whole catalogue', function () {
    beforeEach(function () {
        $this->website = manualOrderTestStorefront();
    });

    it('sells a product the storefront does not publish, without publishing it there', function () {
        $product = manualOrderTestProduct(['name' => 'Silk saree']);

        $this->actingAs($this->partner)->getJson(route('store-orders.products', ['storefront' => $this->website->public_id, 'search' => 'Silk']))
            ->assertOk()
            ->assertJsonPath('data.0.sku', $product->sku)
            ->assertJsonPath('data.0.price.amount', '2500.00')
            ->assertJsonPath('data.0.stock', 50);

        manualOrderTestPlace($this->website->public_id, [$product->sku => 1])->assertSessionHasNoErrors();

        expect(manualOrderTestOrders()->sole()->website_id)->toBe($this->website->id)
            ->and(WebsiteProduct::query()->count())->toBe(0);

        // The storefront's own customers still cannot buy it.
        expect(fn () => app(PriceWebsiteOrder::class)->quote($this->website, [['sku' => $product->sku, 'quantity' => 1]]))
            ->toThrow(WebsiteOrderRefused::class, 'not on sale on this website');
    });

    it('charges the storefront\'s own price where it publishes the product, and the Partner\'s price where it only selected it', function () {
        $published = manualOrderTestProduct();
        $selected = manualOrderTestProduct();
        manualOrderTestListing($this->website, $published, '2700.00');
        manualOrderTestListing($this->website, $selected, '2900.00', WebsiteProductStatus::Selected);

        manualOrderTestQuote($this->website->public_id, [$published->sku => 1, $selected->sku => 1])
            ->assertOk()
            ->assertJsonPath('data.lines.0.unit_price.amount', '2700.00')
            ->assertJsonPath('data.lines.1.unit_price.amount', '2900.00');
    });

    it('never prices a product under its wholesale price for want of a better one', function () {
        $product = manualOrderTestProduct(['suggested_selling_price' => null, 'minimum_selling_price' => null]);

        manualOrderTestQuote($this->website->public_id, [$product->sku => 1])
            ->assertOk()
            ->assertJsonPath('data.lines.0.unit_price.amount', '1500.00');
    });

    it('counts the tax inside a price as nobody\'s profit, in the price offered and in a promotion', function () {
        TaxRate::factory()->percent(15)->create();
        TaxRule::factory()->create(['mode' => TaxMode::Inclusive]);
        $product = manualOrderTestProduct(['suggested_selling_price' => Money::fromDecimal('1600.00'), 'minimum_selling_price' => null]);

        // 1500 + 15% is the least that leaves the wholesale price.
        manualOrderTestQuote($this->website->public_id, [$product->sku => 1])
            ->assertOk()
            ->assertJsonPath('data.lines.0.unit_price.amount', '1725.00');
        manualOrderTestPlace($this->website->public_id, [$product->sku => 7])->assertSessionHasNoErrors();

        $listing = manualOrderTestListing($this->website, $product, '2500.00');
        $promote = fn (string $price) => app(UpdateWebsiteProduct::class)->handle($listing, $this->partner, ['promotional_price' => $price]);

        expect(fn () => $promote('1724.99'))->toThrow(WebsiteRefused::class, '1,725.00')
            ->and($promote('1725.00')->promotional_price?->toDecimal())->toBe('1725.00');
    });

    it('offers the mobile app what the storefront publishes first, and the rest by searching', function () {
        $listed = manualOrderTestProduct(['name' => 'Zari shawl']);
        manualOrderTestListing($this->website, $listed, '2600.00');
        manualOrderTestPlace($this->website->public_id, [$listed->sku => 1])->assertSessionHasNoErrors();
        $order = manualOrderTestOrders()->sole();

        foreach (range(1, 41) as $number) {
            websiteTestProduct(['name' => 'Cotton saree '.$number]);
        }

        Sanctum::actingAs($this->partner);

        $this->getJson(route('mobile.v1.cases.create', $order->public_id))
            ->assertOk()
            ->assertJsonCount(42, 'replacements')
            ->assertJsonPath('replacements.0.sku', $listed->sku);
        $this->getJson(route('mobile.v1.cases.replacement-products', ['order' => $order->public_id, 'search' => 'saree 41']))
            ->assertOk()
            ->assertJsonPath('data.0.label', 'Cotton saree 41');

        Sanctum::actingAs(manualOrderTestAccount()->owner);
        $this->getJson(route('mobile.v1.cases.replacement-products', $order->public_id))->assertNotFound();
    });

    it('leaves out what the business may not sell', function (array $attributes) {
        $product = manualOrderTestProduct(['name' => 'Silk saree', ...$attributes]);

        $this->actingAs($this->partner)->getJson(route('store-orders.products', ['storefront' => $this->website->public_id, 'search' => 'Silk']))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        manualOrderTestPlace($this->website->public_id, [$product->sku => 1])->assertSessionHasErrors('items');

        expect(manualOrderTestOrders()->count())->toBe(0);
    })->with([
        'not active' => [['status' => ProductStatus::Inactive]],
        'not for Partner Selling' => [['partner_selling_status' => ProductStatus::PartnerSellingDisabled]],
    ]);

    it('takes any eligible product when the order is edited, but only for an order taken by hand', function () {
        $listed = manualOrderTestProduct();
        $unlisted = manualOrderTestProduct(['name' => 'Silk saree']);
        manualOrderTestListing($this->website, $listed, '2600.00');
        manualOrderTestPlace($this->website->public_id, [$listed->sku => 1])->assertSessionHasNoErrors();
        $order = manualOrderTestOrders()->sole();

        $this->actingAs($this->partner)->getJson(route('store-orders.products', ['order' => $order->public_id, 'search' => 'Silk']))
            ->assertJsonPath('data.0.sku', $unlisted->sku);

        manualOrderTestEdit($order, ['lines' => [
            ['id' => $order->items()->sole()->public_id, 'quantity' => 1],
            ['sku' => $unlisted->sku, 'quantity' => 2],
        ]])->assertSessionHasNoErrors();

        // And again, with the product no storefront lists now on the order.
        manualOrderTestEdit($order->refresh(), ['lines' => [
            ['id' => $order->items()->where('sku', $unlisted->sku)->sole()->public_id, 'quantity' => 3],
        ]])->assertSessionHasNoErrors();

        expect($order->refresh()->subtotal->toDecimal())->toBe('7500.00');

        $byCustomer = $order->replicate(['public_id', 'reference', 'payment_id'])->forceFill(['placed_manually' => false]);
        $byCustomer->business_account_id = $order->business_account_id;

        expect(app(StorefrontProductOptions::class)->forOrder($byCustomer, $this->website, 'Silk'))->toBe([]);
    });

    it('never opens another business\'s order products', function () {
        manualOrderTestPlace($this->website->public_id, [manualOrderTestProduct()->sku => 1])->assertSessionHasNoErrors();
        $order = manualOrderTestOrders()->sole();

        $this->actingAs(manualOrderTestAccount()->owner)
            ->getJson(route('store-orders.products', ['order' => $order->public_id]))
            ->assertNotFound();
    });
});

describe('a discount', function () {
    beforeEach(function () {
        $this->website = manualOrderTestStorefront();
        // No minimum selling price: the wholesale price is the only floor.
        $this->product = manualOrderTestProduct(['minimum_selling_price' => null]);
    });

    it('is taken up to exactly the figure the Partner is told, and not a paisa more', function () {
        $other = manualOrderTestProduct(['minimum_selling_price' => null, 'wholesale_price' => Money::fromDecimal('333.33'), 'suggested_selling_price' => Money::fromDecimal('777.77'), 'maximum_selling_price' => null]);
        $items = [$this->product->sku => 2, $other->sku => 3];

        $message = manualOrderTestQuote($this->website->public_id, $items, ['discount' => '7000.00'])
            ->assertUnprocessable()
            ->json('errors.discount.0');

        preg_match('/([\d,]+\.\d{2})/', (string) $message, $figure);
        $limit = str_replace(',', '', $figure[1]);

        manualOrderTestQuote($this->website->public_id, $items, ['discount' => bcadd($limit, '0.02', 2)])
            ->assertUnprocessable()->assertJsonValidationErrors('discount');
        manualOrderTestPlace($this->website->public_id, $items, ['discount' => bcadd($limit, '0.02', 2)])
            ->assertSessionHasErrors('discount');

        expect(manualOrderTestOrders()->count())->toBe(0);

        manualOrderTestPlace($this->website->public_id, $items, ['discount' => $limit])->assertSessionHasNoErrors();

        $order = manualOrderTestOrders()->sole();

        foreach ($order->items as $item) {
            expect($item->line_subtotal->minus($item->discount)->lessThan($item->product_cost))->toBeFalse();
        }
    });

    it('never takes one product under its wholesale price because another has profit to spare', function () {
        $thin = manualOrderTestProduct(['minimum_selling_price' => null, 'wholesale_price' => Money::fromDecimal('2450.00')]);

        // ৳1050 of profit in all, but only ৳50 of it on the second product.
        manualOrderTestQuote($this->website->public_id, [$this->product->sku => 1, $thin->sku => 1], ['discount' => '300.00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['discount' => '100.00']);
    });

    it('is refused outright where there is no profit', function () {
        $none = manualOrderTestProduct(['minimum_selling_price' => null, 'suggested_selling_price' => Money::fromDecimal('1500.00')]);

        manualOrderTestQuote($this->website->public_id, [$none->sku => 1], ['discount' => '1.00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['discount' => __('store_orders.create.discount_no_profit')]);
    });

    it('of a coupon is held to the same floor, product by product, without saying what the goods cost', function () {
        $thin = manualOrderTestProduct(['minimum_selling_price' => null, 'wholesale_price' => Money::fromDecimal('2450.00')]);
        manualOrderTestListing($this->website, $this->product, '2500.00');
        manualOrderTestListing($this->website, $thin, '2500.00');
        WebsiteCoupon::query()->create(['website_id' => $this->website->id, 'code' => 'EID10', 'type' => 'percent', 'currency_code' => 'BDT', 'percent_off' => '10']);

        $quote = fn (array $items) => app(PriceWebsiteOrder::class)->quote($this->website, manualOrderTestItems($items), coupon: WebsiteCouponClaim::from('EID10', 'cod'));

        expect($quote([$this->product->sku => 1])->discount->toDecimal())->toBe('250.00');

        try {
            $quote([$this->product->sku => 1, $thin->sku => 1]);
            $this->fail('The coupon took a product under its wholesale price.');
        } catch (WebsiteOrderRefused $refused) {
            expect($refused->details)->toBe(['coupon_code' => 'EID10', 'reason' => 'too_large']);
        }

        manualOrderTestPlace($this->website->public_id, [$this->product->sku => 1, $thin->sku => 1], ['coupon_code' => 'EID10'])
            ->assertSessionHasErrors('coupon_code');
    });

    it('cannot be left on fewer products than it was given for', function () {
        manualOrderTestPlace($this->website->public_id, [$this->product->sku => 5], ['discount' => '3000.00'])->assertSessionHasNoErrors();
        $order = manualOrderTestOrders()->sole();
        $line = $order->items()->sole();

        manualOrderTestEdit($order, ['lines' => [['id' => $line->public_id, 'quantity' => 2]]])->assertSessionHasErrors('lines');
        manualOrderTestEdit($order, ['lines' => [['id' => $line->public_id, 'quantity' => 2]], 'discount' => '2500.00'])->assertSessionHasErrors('discount');

        expect($order->refresh()->revision_number)->toBe(0);

        manualOrderTestEdit($order, ['lines' => [['id' => $line->public_id, 'quantity' => 2]], 'discount' => '500.00'])->assertSessionHasNoErrors();

        expect($order->refresh()->discount->toDecimal())->toBe('500.00');
    });

    it('of a promotional price stops at the wholesale price', function () {
        $listing = manualOrderTestListing($this->website, $this->product, '2500.00');
        $promote = fn (string $price) => app(UpdateWebsiteProduct::class)->handle($listing, $this->partner, ['promotional_price' => $price]);

        expect(fn () => $promote('1499.99'))->toThrow(WebsiteRefused::class, '1,500.00');
        expect($promote('1500.00')->promotional_price?->toDecimal())->toBe('1500.00');
    });
});

describe('a price under the wholesale price', function () {
    beforeEach(function () {
        $this->website = manualOrderTestStorefront();
        $this->product = manualOrderTestProduct(['minimum_selling_price' => null]);
        manualOrderTestListing($this->website, $this->product, '1400.00');
    });

    it('is refused on goods Banij supplies', function () {
        manualOrderTestQuote($this->website->public_id, [$this->product->sku => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items' => 'below its wholesale price']);
        manualOrderTestPlace($this->website->public_id, [$this->product->sku => 1])->assertSessionHasErrors('items');

        expect(manualOrderTestOrders()->count())->toBe(0);
    });

    it('stays the Partner\'s to set on units they already bought', function () {
        websiteTestOwns($this->account, $this->product, 5);

        manualOrderTestPlace($this->website->public_id, [$this->product->sku => 5])->assertSessionHasNoErrors();

        expect(manualOrderTestOrders()->sole()->items()->sole()->unit_price->toDecimal())->toBe('1400.00');
    });

    it('answers the same order sent again, though it now holds the units it was judged by', function () {
        websiteTestOwns($this->account, $this->product, 5);
        $token = ['token' => (string) Str::uuid()];

        manualOrderTestPlace($this->website->public_id, [$this->product->sku => 5], $token)->assertSessionHasNoErrors();
        manualOrderTestPlace($this->website->public_id, [$this->product->sku => 5], $token)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('store-orders.show', manualOrderTestOrders()->sole()->public_id));
    });
});

it('lets an order filled from the Partner\'s own units be edited by the rule it was placed under', function () {
    $website = manualOrderTestStorefront();
    $product = manualOrderTestProduct();
    websiteTestOwns($this->account, $product, 5);

    // ৳1900 each after the discount: under Banij's minimum of ৳2000, which is not held on the Partner's own units.
    manualOrderTestPlace($website->public_id, [$product->sku => 5], ['discount' => '3000.00'])->assertSessionHasNoErrors();
    $order = manualOrderTestOrders()->sole();

    manualOrderTestEdit($order, ['lines' => [['id' => $order->items()->sole()->public_id, 'quantity' => 4]]])->assertSessionHasNoErrors();

    expect($order->refresh()->revision_number)->toBe(1);
});
