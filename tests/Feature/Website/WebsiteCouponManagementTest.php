<?php

use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Domain\Website\Queries\WebsiteCouponList;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** A partner making coupons for their own website (D44). */
beforeEach(function () {
    Http::fake();

    $this->account = websiteTestAccount();
    $this->website = Website::factory()->forAccount($this->account)->active()->create();
    $this->brand = Brand::query()->create(['name' => 'Walton', 'slug' => 'walton-'.Str::random(5), 'is_active' => true]);
    $this->product = websiteTestProduct(['name' => 'Rice cooker', 'brand_id' => $this->brand->id]);

    WebsiteProduct::create([
        'website_id' => $this->website->id,
        'business_account_id' => $this->account->id,
        'product_id' => $this->product->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);

    $this->actingAs($this->account->owner);
});

/**
 * @return array<string, mixed>
 */
function couponFormInput(array $overrides = []): array
{
    return ['code' => ' eid10 ', 'type' => 'percent', 'value' => '10', 'applies_to' => 'all', ...$overrides];
}

it('makes a coupon with every setting, and lists it', function () {
    $this->post(route('websites.coupons.store', $this->website->public_id), couponFormInput([
        'description' => 'Eid campaign',
        'value' => '12.5',
        'min_order_amount' => '1000',
        'max_discount_amount' => '300.50',
        'usage_limit' => '100',
        'usage_limit_per_customer' => '2',
        'starts_at' => '2026-12-10T09:00',
        'expires_at' => '2026-12-20T23:59',
        'is_active' => '1',
    ]))->assertSessionHasNoErrors()->assertRedirect();

    $coupon = $this->website->coupons()->sole();

    expect($coupon->code)->toBe('EID10')
        ->and($coupon->percent_off)->toBe('12.50')
        ->and($coupon->amount_off)->toBeNull()
        ->and($coupon->min_order_amount?->toDecimal())->toBe('1000.00')
        ->and($coupon->max_discount_amount?->toDecimal())->toBe('300.50')
        ->and($coupon->usage_limit)->toBe(100)
        ->and($coupon->usage_limit_per_customer)->toBe(2)
        ->and($coupon->starts_at?->format('Y-m-d H:i'))->toBe('2026-12-10 09:00');

    $this->get(route('websites.coupons.index', $this->website->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('websites/coupons', false)
            ->has('coupons', 1)
            ->where('coupons.0.code', 'EID10')
            ->where('coupons.0.percent_off', '12.5')
            ->where('coupons.0.uses', 0)
            ->where('choices.brands.0.id', $this->brand->public_id)
            ->has('choices.categories', 1));

    expect(DB::table('audit_logs')->where('action', 'website.coupon_created')->count())->toBe(1);
});

it('narrows the coupon list by what was typed and by state, keeping the filters', function () {
    $this->post(route('websites.coupons.store', $this->website->public_id), couponFormInput(['code' => 'EID10', 'description' => 'Eid offer']))->assertSessionHasNoErrors();
    $this->post(route('websites.coupons.store', $this->website->public_id), couponFormInput(['code' => 'WINTER5']))->assertSessionHasNoErrors();
    $winter = $this->website->coupons()->where('code', 'WINTER5')->sole();
    $this->patch(route('websites.coupons.toggle', [$this->website->public_id, $winter->public_id]), ['is_active' => false])->assertSessionHasNoErrors();

    $this->get(route('websites.coupons.index', [$this->website->public_id, 'search' => 'eid']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('coupons', 1)
            ->where('coupons.0.code', 'EID10')
            ->where('filters', ['search' => 'eid', 'state' => null])
            ->where('total', 2)
            ->has('states', 5));

    $this->get(route('websites.coupons.index', [$this->website->public_id, 'state' => 'off']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('coupons', 1)
            ->where('coupons.0.code', 'WINTER5'));

    // Nothing matches: an empty list, the filters still there; an unknown state is ignored.
    $this->get(route('websites.coupons.index', [$this->website->public_id, 'search' => 'nothing-like-this', 'state' => 'sideways']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('coupons', 0)
            ->where('filters', ['search' => 'nothing-like-this', 'state' => null]));
});

it('limits a coupon to products, categories or brands the website sells', function () {
    $store = route('websites.coupons.store', $this->website->public_id);
    $foreign = websiteTestProduct(['name' => 'Not sold here']);

    $this->post($store, couponFormInput(['applies_to' => 'products', 'products' => [$foreign->public_id]]))->assertSessionHasErrors('products');
    $this->post($store, couponFormInput(['applies_to' => 'categories']))->assertSessionHasErrors('categories');
    $this->post($store, couponFormInput(['applies_to' => 'brands', 'brands' => []]))->assertSessionHasErrors('brands');
    expect(WebsiteCoupon::query()->count())->toBe(0);

    $this->post($store, couponFormInput(['applies_to' => 'products', 'products' => [$this->product->public_id], 'eligible_quantity' => '3']))->assertSessionHasNoErrors();
    $coupon = $this->website->coupons()->sole();
    expect($coupon->products()->pluck('products.id')->all())->toBe([$this->product->id])
        ->and($coupon->eligible_quantity)->toBe(3);

    $this->put(route('websites.coupons.update', [$this->website->public_id, $coupon->public_id]), couponFormInput([
        'applies_to' => 'categories',
        'categories' => [$this->product->category->public_id],
        'include_subcategories' => '0',
    ]))->assertSessionHasNoErrors();

    $coupon->refresh();
    expect($coupon->products()->count())->toBe(0)
        ->and($coupon->categories()->count())->toBe(1)
        ->and($coupon->include_subcategories)->toBeFalse();

    $this->put(route('websites.coupons.update', [$this->website->public_id, $coupon->public_id]), couponFormInput(['applies_to' => 'brands', 'brands' => [$this->brand->public_id]]))->assertSessionHasNoErrors();
    expect($coupon->brands()->count())->toBe(1)->and($coupon->categories()->count())->toBe(0);
});

it('refuses a form that makes no sense', function (array $input, string $field) {
    $this->post(route('websites.coupons.store', $this->website->public_id), couponFormInput($input))->assertSessionHasErrors($field);
    expect(WebsiteCoupon::query()->count())->toBe(0);
})->with([
    'no code' => [['code' => ''], 'code'],
    'a code with spaces' => [['code' => 'EID 10'], 'code'],
    'a code that is not text' => [['code' => ['x']], 'code'],
    'zero' => [['value' => '0'], 'value'],
    'more than 100 percent' => [['value' => '100.01'], 'value'],
    'not an amount' => [['value' => 'ten'], 'value'],
    'a negative amount' => [['type' => 'fixed', 'value' => '-5'], 'value'],
    'a minimum that is not an amount' => [['min_order_amount' => 'x'], 'min_order_amount'],
    'an end before the start' => [['starts_at' => '2026-12-10T09:00', 'expires_at' => '2026-12-09T09:00'], 'expires_at'],
    'no uses' => [['usage_limit' => '0'], 'usage_limit'],
    'an unknown scope' => [['applies_to' => 'customers'], 'applies_to'],
]);

it('keeps each code once per website, whatever its letters, and lets another website use it too', function () {
    $store = route('websites.coupons.store', $this->website->public_id);

    $this->post($store, couponFormInput())->assertSessionHasNoErrors();
    $this->post($store, couponFormInput(['code' => 'Eid10']))->assertSessionHasErrors('code');

    $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    $this->actingAs($other->businessAccount->owner)
        ->post(route('websites.coupons.store', $other->public_id), couponFormInput())
        ->assertSessionHasNoErrors();

    expect(WebsiteCoupon::query()->count())->toBe(2);
});

it('switches a coupon on and off, deletes it, and tells the storefront each time', function () {
    WebsiteWebhookEndpoint::query()->create(['website_id' => $this->website->id, 'url' => 'https://shop.example/webhooks/banij-api', 'secret' => 'secret-for-tests-123456', 'secret_hint' => '3456', 'is_active' => true]);
    $this->post(route('websites.coupons.store', $this->website->public_id), couponFormInput());
    $coupon = $this->website->coupons()->sole();

    expect(DB::table('webhook_deliveries')->where('website_id', $this->website->id)->where('event_type', 'website.updated')->exists())->toBeTrue();

    $this->patch(route('websites.coupons.toggle', [$this->website->public_id, $coupon->public_id]), ['is_active' => false])->assertSessionHasNoErrors();
    expect($coupon->refresh()->is_active)->toBeFalse();

    $this->delete(route('websites.coupons.destroy', [$this->website->public_id, $coupon->public_id]))->assertRedirect();
    expect(WebsiteCoupon::query()->count())->toBe(0);
});

it('searches only the products this website sells', function () {
    websiteTestProduct(['name' => 'Rice bowl']);

    $this->getJson(route('websites.coupons.products', [$this->website->public_id, 'q' => 'RICE']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->product->public_id);

    // As the catalogue's own search finds it: words in another order, a letter wrong, the brand.
    foreach (['cooker rice', 'cookr', 'walton'] as $typed) {
        $this->getJson(route('websites.coupons.products', [$this->website->public_id, 'q' => $typed]))
            ->assertJsonPath('data.*.id', [$this->product->public_id]);
    }

    $this->getJson(route('websites.coupons.products', [$this->website->public_id, 'q' => '%']))->assertJsonCount(0, 'data');
});

it('lists every product the website sells, a page at a time', function () {
    foreach (range(1, WebsiteCouponList::SEARCH_LIMIT) as $number) {
        WebsiteProduct::query()->firstOrFail()->replicate(['public_id'])
            ->fill(['product_id' => websiteTestProduct(['name' => sprintf('Attar %02d', $number)])->id])
            ->save();
    }

    $page = fn (int $number) => $this->getJson(route('websites.coupons.products', [$this->website->public_id, 'page' => $number]))->assertOk();

    $first = $page(1)->assertJsonCount(WebsiteCouponList::SEARCH_LIMIT, 'data')->assertJsonPath('has_more', true);
    $second = $page(2)->assertJsonCount(1, 'data')->assertJsonPath('has_more', false);

    expect(array_unique([...$first->json('data.*.id'), ...$second->json('data.*.id')]))->toHaveCount(WebsiteCouponList::SEARCH_LIMIT + 1);
});

it('shows each product with its photo in the coupon\'s product search', function () {
    ProductMedia::create([
        'product_id' => $this->product->id,
        'type' => 'image',
        'disk' => 'public',
        'path' => 'catalog/products/coupon-photo.png',
        'mime_type' => 'image/png',
        'size_bytes' => 100,
        'position' => 1,
    ]);

    $this->getJson(route('websites.coupons.products', [$this->website->public_id, 'q' => 'rice']))
        ->assertOk()
        ->assertJsonPath('data.0.id', $this->product->public_id)
        ->assertJsonPath('data.0.image', fn (?string $url) => $url !== null && str_contains($url, 'coupon-photo.png'));
});

it('keeps another account\'s website and coupons out of reach, and a closed shop unchanged', function () {
    $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    $theirs = WebsiteCoupon::query()->create(['website_id' => $other->id, 'code' => 'THEIRS', 'type' => 'percent', 'percent_off' => '5', 'currency_code' => 'BDT']);

    $this->get(route('websites.coupons.index', $other->public_id))->assertNotFound();
    $this->post(route('websites.coupons.store', $other->public_id), couponFormInput())->assertNotFound();
    $this->getJson(route('websites.coupons.products', $other->public_id))->assertNotFound();
    $this->delete(route('websites.coupons.destroy', [$other->public_id, $theirs->public_id]))->assertNotFound();
    $this->delete(route('websites.coupons.destroy', [$this->website->public_id, $theirs->public_id]))->assertNotFound();
    $this->patch(route('websites.coupons.toggle', [$this->website->public_id, $theirs->public_id]), ['is_active' => false])->assertNotFound();
    expect($theirs->fresh())->not->toBeNull()->and($theirs->fresh()->is_active)->toBeTrue();

    $this->website->forceFill(['status' => WebsiteStatus::Closed, 'closed_at' => now()])->save();
    $this->post(route('websites.coupons.store', $this->website->public_id), couponFormInput());
    expect($this->website->coupons()->count())->toBe(0);
});
