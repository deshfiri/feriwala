<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/*
 * A partner's coupons for their own website, from the app (D44): the same rules
 * and actions as the web panel, and only ever for the signed-in person's website.
 */

beforeEach(function () {
    Http::fake();

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->website = Website::factory()->forAccount($this->account)->active()->create();

    Sanctum::actingAs($this->account->owner);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mobileCouponInput(array $overrides = []): array
{
    return ['code' => 'EID10', 'type' => 'percent', 'value' => '10', 'applies_to' => 'all', ...$overrides];
}

/**
 * @param  array<string, mixed>  $attributes
 */
function mobileCoupon(Website $website, array $attributes = []): WebsiteCoupon
{
    return WebsiteCoupon::query()->create([
        'website_id' => $website->id,
        'code' => 'EID10',
        'type' => 'percent',
        'percent_off' => '10',
        'currency_code' => 'BDT',
        ...$attributes,
    ])->refresh();
}

/** Puts a product on sale on the website, so a coupon can be limited to it. */
function mobileCouponSells(Website $website, Brand $brand): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct(['name' => 'Rice cooker', 'brand_id' => $brand->id])->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);
}

it('creates a coupon with every setting and returns it', function () {
    $this->travelTo('2026-12-01 12:00:00');

    $this->postJson(route('mobile.v1.websites.coupons.store', $this->website->public_id), mobileCouponInput([
        'code' => ' eid10 ',
        'description' => 'Eid campaign',
        'value' => '12.5',
        'min_order_amount' => '1000',
        'max_discount_amount' => '300.50',
        'usage_limit' => 100,
        'usage_limit_per_customer' => 2,
        'starts_at' => '2026-12-10T09:00',
        'expires_at' => '2026-12-20T23:59',
    ]))
        ->assertCreated()
        ->assertJsonPath('data.code', 'EID10')
        ->assertJsonPath('data.description', 'Eid campaign')
        ->assertJsonPath('data.type_label', 'Percentage')
        ->assertJsonPath('data.percent_off', '12.5')
        ->assertJsonPath('data.amount_off', null)
        ->assertJsonPath('data.min_order_amount', ['amount' => '1000.00', 'currency' => 'BDT', 'formatted' => '৳1,000.00'])
        ->assertJsonPath('data.max_discount_amount.amount', '300.50')
        ->assertJsonPath('data.applies_to_label', 'Entire cart')
        ->assertJsonPath('data.usage_limit', 100)
        ->assertJsonPath('data.usage_limit_per_customer', 2)
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.starts_at', '2026-12-10T09:00:00+06:00')
        ->assertJsonPath('data.expires_at', '2026-12-20T23:59:00+06:00')
        ->assertJsonPath('data.state', 'scheduled')
        ->assertJsonPath('data.state_label', 'Not started')
        ->assertJsonPath('data.uses', 0)
        ->assertJsonPath('data.discount_given.amount', '0.00')
        ->assertJsonPath('data.id', $this->website->coupons()->sole()->public_id);

    $this->assertDatabaseHas('audit_logs', ['action' => 'website.coupon_created', 'actor_id' => $this->account->owner->id]);
});

it('keeps a fixed amount in flat Taka', function () {
    $this->postJson(route('mobile.v1.websites.coupons.store', $this->website->public_id), mobileCouponInput(['type' => 'fixed', 'value' => '100.50']))
        ->assertCreated()
        ->assertJsonPath('data.amount_off.amount', '100.50')
        ->assertJsonPath('data.percent_off', null);

    $this->assertDatabaseHas('website_coupons', ['website_id' => $this->website->id, 'amount_off' => '100.50']);
});

it('keeps the moment a phone sent, whatever its timezone', function (string $sent) {
    $this->postJson(route('mobile.v1.websites.coupons.store', $this->website->public_id), mobileCouponInput(['starts_at' => $sent]))
        ->assertCreated()
        ->assertJsonPath('data.starts_at', '2026-12-10T09:00:00+06:00');

    $this->assertDatabaseHas('website_coupons', ['website_id' => $this->website->id, 'starts_at' => '2026-12-10 09:00:00']);
})->with([
    'UTC' => '2026-12-10T03:00:00Z',
    'UTC with milliseconds' => '2026-12-10T03:00:00.000Z',
    'Dhaka' => '2026-12-10T09:00:00+06:00',
    'no offset' => '2026-12-10T09:00',
]);

it('lists the website\'s own coupons, newest first, and nothing beside them', function () {
    mobileCoupon($this->website, ['code' => 'FIRST']);
    mobileCoupon($this->website, ['code' => 'SECOND']);
    mobileCoupon(Website::factory()->forAccount(testBusinessAccount(AccountStatus::Active))->active()->create(), ['code' => 'THEIRS']);

    $response = $this->getJson(route('mobile.v1.websites.coupons.index', $this->website->public_id))
        ->assertOk()
        ->assertJsonPath('data.*.code', ['SECOND', 'FIRST']);

    expect(array_keys($response->json()))->toBe(['data']);
});

it('narrows the list by what was typed and by state', function (array $filters, array $codes) {
    mobileCoupon($this->website, ['code' => 'EID10', 'description' => 'Festival offer']);
    mobileCoupon($this->website, ['code' => 'WINTER5', 'is_active' => false]);

    $this->getJson(route('mobile.v1.websites.coupons.index', [$this->website->public_id, ...$filters]))
        ->assertOk()
        ->assertJsonPath('data.*.code', $codes);
})->with([
    'by code' => [['search' => 'winter'], ['WINTER5']],
    'by description' => [['search' => 'festival'], ['EID10']],
    'by state' => [['state' => 'off'], ['WINTER5']],
    'nothing matches' => [['search' => 'winter', 'state' => 'on'], []],
]);

it('refuses a state the list does not have', function () {
    $this->getJson(route('mobile.v1.websites.coupons.index', [$this->website->public_id, 'state' => 'sideways']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('state');
});

it('shows one coupon', function () {
    mobileCoupon($this->website, ['code' => 'OTHER']);
    $coupon = mobileCoupon($this->website, ['code' => 'EID10']);

    $this->getJson(route('mobile.v1.websites.coupons.show', [$this->website->public_id, $coupon->public_id]))
        ->assertOk()
        ->assertJsonPath('data.id', $coupon->public_id)
        ->assertJsonPath('data.code', 'EID10')
        ->assertJsonPath('data.state', 'on');
});

it('updates a coupon, replacing what it was limited to', function () {
    $brand = Brand::query()->create(['name' => 'Walton', 'slug' => 'walton', 'is_active' => true]);
    $product = mobileCouponSells($this->website, $brand)->product;
    $coupon = mobileCoupon($this->website, ['usage_limit' => 5]);
    $url = route('mobile.v1.websites.coupons.update', [$this->website->public_id, $coupon->public_id]);

    $this->putJson($url, mobileCouponInput(['applies_to' => 'products', 'products' => [$product->public_id], 'eligible_quantity' => 3]))
        ->assertOk()
        ->assertJsonPath('data.id', $coupon->public_id)
        ->assertJsonPath('data.products.*.id', [$product->public_id])
        ->assertJsonPath('data.eligible_quantity', 3)
        ->assertJsonPath('data.usage_limit', null);

    $this->putJson($url, mobileCouponInput(['code' => 'EID15', 'value' => '15', 'applies_to' => 'brands', 'brands' => [$brand->public_id], 'is_active' => false]))
        ->assertOk()
        ->assertJsonPath('data.code', 'EID15')
        ->assertJsonPath('data.percent_off', '15')
        ->assertJsonPath('data.products', [])
        ->assertJsonPath('data.brands.*.id', [$brand->public_id])
        ->assertJsonPath('data.state', 'off');

    $this->assertDatabaseHas('website_coupons', ['id' => $coupon->id, 'code' => 'EID15', 'applies_to' => 'brands', 'is_active' => false]);
});

it('deletes a coupon, and says which one', function () {
    $coupon = mobileCoupon($this->website);

    $this->deleteJson(route('mobile.v1.websites.coupons.destroy', [$this->website->public_id, $coupon->public_id]))
        ->assertOk()
        ->assertExactJson(['message' => 'Coupon deleted.', 'data' => ['id' => $coupon->public_id]]);

    $this->assertModelMissing($coupon);
    $this->assertDatabaseHas('audit_logs', ['action' => 'website.coupon_removed']);
});

it('refuses a coupon that makes no sense, on create and on update', function (array $input, string $field) {
    $coupon = mobileCoupon($this->website, ['code' => 'KEEP', 'percent_off' => '5']);

    $this->postJson(route('mobile.v1.websites.coupons.store', $this->website->public_id), mobileCouponInput($input))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->putJson(route('mobile.v1.websites.coupons.update', [$this->website->public_id, $coupon->public_id]), mobileCouponInput($input))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($this->website->coupons()->sole())->code->toBe('KEEP')->percent_off->toBe('5.00');
})->with([
    'no code' => [['code' => ''], 'code'],
    'more than 100 percent' => [['value' => '100.01'], 'value'],
    'more than two decimals' => [['type' => 'fixed', 'value' => '10.005'], 'value'],
    'a start that is not a time' => [['starts_at' => 'not a time'], 'starts_at'],
    'a start that is not text' => [['starts_at' => ['x']], 'starts_at'],
    'an end before the start in another timezone' => [['starts_at' => '2026-12-10T09:00:00+06:00', 'expires_at' => '2026-12-10T02:59:00Z'], 'expires_at'],
    'no product chosen' => [['applies_to' => 'products'], 'products'],
]);

it('refuses a product the website does not sell', function () {
    $foreign = websiteTestProduct(['name' => 'Not sold here']);

    $this->postJson(route('mobile.v1.websites.coupons.store', $this->website->public_id), mobileCouponInput(['applies_to' => 'products', 'products' => [$foreign->public_id]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('products');

    $this->assertDatabaseEmpty('website_coupons');
});

it('refuses a code the website already uses', function () {
    mobileCoupon($this->website, ['code' => 'EID10']);

    $this->postJson(route('mobile.v1.websites.coupons.store', $this->website->public_id), mobileCouponInput(['code' => 'eid10']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code' => 'This website already has a coupon with that code.']);

    $this->assertDatabaseCount('website_coupons', 1);
});

it('answers 404 for a closed website, and changes nothing on it', function () {
    $coupon = mobileCoupon($this->website);
    $this->website->forceFill(['status' => WebsiteStatus::Closed, 'closed_at' => now()])->save();
    $one = [$this->website->public_id, $coupon->public_id];

    $this->postJson(route('mobile.v1.websites.coupons.store', $this->website->public_id), mobileCouponInput(['code' => 'NEW']))->assertNotFound();
    $this->putJson(route('mobile.v1.websites.coupons.update', $one), mobileCouponInput(['code' => 'NEW']))->assertNotFound();
    $this->deleteJson(route('mobile.v1.websites.coupons.destroy', $one))->assertNotFound();

    expect($this->website->coupons()->sole()->code)->toBe('EID10');
});

it('answers 404 for another account\'s website, and for its coupon under one\'s own', function () {
    $other = Website::factory()->forAccount(testBusinessAccount(AccountStatus::Active))->active()->create();
    $theirs = mobileCoupon($other, ['code' => 'THEIRS']);

    $this->getJson(route('mobile.v1.websites.coupons.index', $other->public_id))->assertNotFound();
    $this->postJson(route('mobile.v1.websites.coupons.store', $other->public_id), mobileCouponInput())->assertNotFound();

    foreach ([$other->public_id, $this->website->public_id] as $website) {
        $this->getJson(route('mobile.v1.websites.coupons.show', [$website, $theirs->public_id]))->assertNotFound();
        $this->putJson(route('mobile.v1.websites.coupons.update', [$website, $theirs->public_id]), mobileCouponInput())->assertNotFound();
        $this->deleteJson(route('mobile.v1.websites.coupons.destroy', [$website, $theirs->public_id]))->assertNotFound();
    }

    expect(WebsiteCoupon::query()->sole()->code)->toBe('THEIRS');
});

it('is closed to staff who do not run the business', function () {
    $coupon = mobileCoupon($this->website);
    $staff = User::factory()->create();
    $this->account->memberships()->create(['user_id' => $staff->id, 'role' => AccountRole::Staff]);
    $one = [$this->website->public_id, $coupon->public_id];

    Sanctum::actingAs($staff);

    $this->getJson(route('mobile.v1.websites.coupons.index', $this->website->public_id))->assertForbidden();
    $this->postJson(route('mobile.v1.websites.coupons.store', $this->website->public_id), mobileCouponInput(['code' => 'NEW']))->assertForbidden();
    $this->getJson(route('mobile.v1.websites.coupons.show', $one))->assertForbidden();
    $this->putJson(route('mobile.v1.websites.coupons.update', $one), mobileCouponInput(['code' => 'NEW']))->assertForbidden();
    $this->deleteJson(route('mobile.v1.websites.coupons.destroy', $one))->assertForbidden();

    expect($this->website->coupons()->sole()->code)->toBe('EID10');
});

it('is closed until the business is activated', function () {
    $account = testBusinessAccount(AccountStatus::PaymentPending);
    $website = Website::factory()->forAccount($account)->active()->create();

    Sanctum::actingAs($account->owner);

    $this->getJson(route('mobile.v1.websites.coupons.index', $website->public_id))
        ->assertForbidden()
        ->assertJsonPath('code', 'account_not_activated');
});

it('needs a token', function () {
    $this->app['auth']->forgetGuards();

    $this->getJson(route('mobile.v1.websites.coupons.index', $this->website->public_id))->assertUnauthorized();
});
