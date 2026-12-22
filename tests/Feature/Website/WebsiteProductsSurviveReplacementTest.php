<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\CarryOverWebsiteProducts;
use App\Domain\Website\Actions\SetWebsiteProductPublication;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Jobs\CarryOverReplacedWebsiteProducts;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Models\WebsiteProductPriceRule;
use App\Domain\Website\Queries\WebsiteSuccession;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A partner's products outlive the website they were on (D84).
 *
 * A partner closed a website and opened another: the new one started empty,
 * and the 195 products still published on the closed one went on counting
 * towards the limit, so nothing could be published on the new one either.
 */
beforeEach(function () {
    $this->account = survivingTestAccount();
});

/**
 * An account that may publish `$limit` products, across two websites.
 */
function survivingTestAccount(?string $limit = null): BusinessAccount
{
    return websiteTestAccount(limit: 2, extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => $limit,
    ]);
}

/**
 * A website of the account, opened and, where a date is given, closed.
 */
function survivingTestWebsite(BusinessAccount $account, string $opened, ?string $closed = null): Website
{
    return Website::factory()->forAccount($account)->active()->create([
        'created_at' => CarbonImmutable::parse($opened),
        ...($closed === null ? [] : ['status' => WebsiteStatus::Closed, 'closed_at' => CarbonImmutable::parse($closed)]),
    ]);
}

/**
 * A product on the website: on sale unless said otherwise, at the partner's
 * price, with the account owning units of it.
 *
 * @param  array<string, mixed>  $attributes
 */
function survivingTestProduct(Website $website, string $price = '3100.00', array $attributes = [], int $units = 10): WebsiteProduct
{
    $selection = WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => $attributes['product_id'] ?? websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Synced,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal($price, Currency::BDT),
        'published_at' => now(),
        'created_by' => BusinessAccount::query()->findOrFail($website->business_account_id)->owner?->id,
        ...$attributes,
    ]);

    if ($units > 0 && ! isset($attributes['product_id'])) {
        websiteTestOwnsSelection($selection, $units);
    }

    return $selection;
}

/**
 * Everything on a website, as the database has it.
 *
 * @return array<int, array<string, mixed>>
 */
function survivingTestRows(Website $website): array
{
    return WebsiteProduct::withTrashed()->where('website_id', $website->id)->orderBy('id')->get()
        ->map(fn (WebsiteProduct $row): array => $row->getAttributes())->all();
}

describe('the publishing limit', function () {
    it('no longer counts what a closed website had published, and every screen says the same', function () {
        $account = survivingTestAccount(limit: '2');
        $closed = survivingTestWebsite($account, '2026-01-01', '2026-06-01');
        survivingTestProduct($closed);
        survivingTestProduct($closed);

        $open = survivingTestWebsite($account, '2026-06-02');
        $chosen = survivingTestProduct($open, attributes: ['status' => WebsiteProductStatus::Selected, 'published_at' => null]);

        expect(app(SetWebsiteProductPublication::class)->publish($chosen, $account->owner)->status)->toBe(WebsiteProductStatus::Published);

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->get(route('admin.websites.products.index', $open->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('publishing.used', 1)->where('publishing.remaining', 1));
    });

    it('still counts what an open website has published', function () {
        $account = survivingTestAccount(limit: '1');
        survivingTestProduct(survivingTestWebsite($account, '2026-01-01'));
        $chosen = survivingTestProduct(survivingTestWebsite($account, '2026-06-02'), attributes: ['status' => WebsiteProductStatus::Selected, 'published_at' => null]);

        expect(fn () => app(SetWebsiteProductPublication::class)->publish($chosen, $account->owner))->toThrow(WebsiteRefused::class);
    });
});

describe('whose place a website takes', function () {
    it('is the last one closed before it opened', function () {
        $first = survivingTestWebsite($this->account, '2026-01-01', '2026-03-01');
        $second = survivingTestWebsite($this->account, '2026-03-02', '2026-05-01');
        $third = survivingTestWebsite($this->account, '2026-05-02');
        survivingTestProduct($first);
        survivingTestProduct($second);
        $succession = app(WebsiteSuccession::class);

        expect($succession->replacedBy($second)?->is($first))->toBeTrue()
            ->and($succession->replacedBy($third)?->is($second))->toBeTrue()
            ->and($succession->after($first)->pluck('id')->all())->toBe([$second->id, $third->id])
            ->and($succession->now($first)?->is($third))->toBeTrue();
    });

    it('is nobody\'s when another website was opened in between, or has that place already', function () {
        $closed = survivingTestWebsite($this->account, '2026-01-01', '2026-03-01');
        survivingTestProduct($closed);
        $inItsPlace = survivingTestWebsite($this->account, '2026-03-02');
        $secondShop = survivingTestWebsite($this->account, '2026-04-01');
        $succession = app(WebsiteSuccession::class);

        expect($succession->replacedBy($inItsPlace)?->is($closed))->toBeTrue()
            ->and($succession->replacedBy($secondShop))->toBeNull();

        // Two closed, then two opened: the first opened takes the last closed;
        // nobody can say whose place the second one takes.
        $other = survivingTestAccount();
        $one = survivingTestWebsite($other, '2026-01-01', '2026-03-01');
        $two = survivingTestWebsite($other, '2026-01-02', '2026-03-05');
        survivingTestProduct($one);
        survivingTestProduct($two);
        $next = survivingTestWebsite($other, '2026-03-10');
        $after = survivingTestWebsite($other, '2026-03-11');

        expect($succession->replacedBy($next)?->is($two))->toBeTrue()
            ->and($succession->replacedBy($after))->toBeNull()
            ->and($succession->now($one))->toBeNull();
    });

    it('is never a shop that was open all along, and nobody\'s once the one in its place has closed', function () {
        survivingTestWebsite($this->account, '2026-01-01');
        $closed = survivingTestWebsite($this->account, '2026-01-02', '2026-03-01');
        survivingTestProduct($closed);
        $succession = app(WebsiteSuccession::class);

        expect($succession->now($closed))->toBeNull();

        survivingTestWebsite($this->account, '2026-03-02', '2026-04-01');

        expect($succession->after($closed))->toHaveCount(1)
            ->and($succession->now($closed))->toBeNull();
    });

    it('passes over a closed website that never had anything on sale', function () {
        // A shop, and a second website asked for and never stocked; both closed, then a new one.
        $shop = survivingTestWebsite($this->account, '2026-01-01', '2026-03-01');
        survivingTestProduct($shop);
        $neverStocked = survivingTestWebsite($this->account, '2026-02-01', '2026-03-02');
        $next = survivingTestWebsite($this->account, '2026-03-05');
        $succession = app(WebsiteSuccession::class);

        expect($succession->replacedBy($next)?->is($shop))->toBeTrue()
            ->and($succession->now($neverStocked))->toBeNull();
    });

    it('is told from its history where the closing date was never written down', function () {
        $closed = survivingTestWebsite($this->account, '2026-01-01', '2026-03-01');
        survivingTestProduct($closed);
        $closed->forceFill(['closed_at' => null])->save();
        $open = survivingTestWebsite($this->account, '2026-03-02');
        $succession = app(WebsiteSuccession::class);

        expect($succession->now($closed))->toBeNull();

        $closed->statusHistory()->create([
            'previous_status' => WebsiteStatus::Active->value,
            'new_status' => WebsiteStatus::Closed->value,
            'changed_at' => CarbonImmutable::parse('2026-03-01'),
            'source' => 'staff',
        ]);

        expect($succession->now($closed)?->is($open))->toBeTrue();
    });
});

describe('what comes across', function () {
    beforeEach(function () {
        $this->closed = survivingTestWebsite($this->account, '2026-01-01', '2026-06-01');
        $this->open = survivingTestWebsite($this->account, '2026-06-02');
        $this->carry = app(CarryOverWebsiteProducts::class);
        $this->on = fn (WebsiteProduct $old): ?WebsiteProduct => WebsiteProduct::query()->where('website_id', $this->open->id)->where('product_id', $old->product_id)->first();
    });

    it('is what was on sale, at the partner\'s own price and as they showed it, and the closed website is not changed', function () {
        $first = survivingTestProduct($this->closed, '3100.00', [
            'display_order' => 1, 'marketing_description' => 'Hand-stitched.', 'is_featured' => true,
            'promotional_price' => Money::fromDecimal('2900.00', Currency::BDT), 'promotion_ends_at' => now()->addMonth(),
        ]);
        $second = survivingTestProduct($this->closed, '2900.00', [
            'display_order' => 2,
            'promotional_price' => Money::fromDecimal('2800.00', Currency::BDT), 'promotion_ends_at' => now()->subDay(),
        ]);
        survivingTestProduct($this->closed, '2800.00', ['status' => WebsiteProductStatus::Selected, 'published_at' => null]);
        survivingTestProduct($this->closed, '2700.00', ['status' => WebsiteProductStatus::Unpublished]);
        $before = survivingTestRows($this->closed);

        $outcomes = $this->carry->handle($this->closed, $this->open);

        expect(array_column($outcomes, 'outcome'))->toBe([CarryOverWebsiteProducts::PUBLISHED, CarryOverWebsiteProducts::PUBLISHED])
            ->and(WebsiteProduct::query()->where('website_id', $this->open->id)->count())->toBe(2)
            ->and(($this->on)($first)->status)->toBe(WebsiteProductStatus::Published)
            ->and(($this->on)($first)->price?->toDecimal())->toBe('3100.00')
            ->and(($this->on)($first)->promotional_price?->toDecimal())->toBe('2900.00')
            ->and(($this->on)($first)->marketing_description)->toBe('Hand-stitched.')
            ->and(($this->on)($first)->is_featured)->toBeTrue()
            ->and(($this->on)($second)->price?->toDecimal())->toBe('2900.00')
            // A promotion that is over stays over.
            ->and(($this->on)($second)->promotional_price)->toBeNull()
            ->and(survivingTestRows($this->closed))->toEqual($before);
    });

    it('never goes on sale at a price the partner did not set', function () {
        $old = survivingTestProduct($this->closed, '2900.00');

        // Banij's floor has moved above what the partner charged.
        WebsiteProductPriceRule::create([
            'product_id' => $old->product_id,
            'allows_user_pricing' => true,
            'currency_code' => 'BDT',
            'min_price' => Money::fromDecimal('3000.00', Currency::BDT),
            'locked_fields' => [],
            'effective_from' => now()->subDay(),
        ]);

        $outcomes = $this->carry->handle($this->closed, $this->open);

        expect($outcomes[0]['outcome'])->toBe(CarryOverWebsiteProducts::CHOSEN)
            ->and($outcomes[0]['reason'])->toContain('3000.00')
            ->and(($this->on)($old)->status)->toBe(WebsiteProductStatus::Selected)
            ->and(($this->on)($old)->published_at)->toBeNull();

        // Nor when the same part runs again.
        $this->carry->handle($this->closed, $this->open, again: true);
        expect(($this->on)($old)->status)->toBe(WebsiteProductStatus::Selected);

        // What came across and what did not is kept, with the reason.
        $kept = AuditLog::query()->where('action', 'website.products_carried_over')->where('auditable_id', $this->open->id)->oldest('id')->firstOrFail();
        expect($kept->after['chosen'])->toBe(1)
            ->and($kept->after['not_on_sale'][0]['reason'])->toContain('3000.00');
    });

    it('goes on sale at Banij\'s price where the partner may not set one', function () {
        $old = survivingTestProduct($this->closed, '2900.00');

        WebsiteProductPriceRule::create([
            'product_id' => $old->product_id,
            'allows_user_pricing' => false,
            'currency_code' => 'BDT',
            'suggested_price' => Money::fromDecimal('2750.00', Currency::BDT),
            'locked_fields' => [],
            'effective_from' => now()->subDay(),
        ]);

        $this->carry->handle($this->closed, $this->open);

        expect(($this->on)($old)->status)->toBe(WebsiteProductStatus::Published)
            ->and(($this->on)($old)->price?->toDecimal())->toBe('2750.00');
    });

    it('stays off sale, with the reason, once the limit is reached or nothing is left to sell', function () {
        $account = survivingTestAccount(limit: '1');
        $closed = survivingTestWebsite($account, '2026-01-01', '2026-06-01');
        $open = survivingTestWebsite($account, '2026-06-02');
        survivingTestProduct($closed, attributes: ['display_order' => 2]);
        survivingTestProduct($closed, attributes: ['display_order' => 3]);
        websiteTestSellOut(survivingTestProduct($closed, attributes: ['display_order' => 1]));

        $outcomes = $this->carry->handle($closed, $open);

        expect(array_column($outcomes, 'outcome'))->toBe([CarryOverWebsiteProducts::CHOSEN, CarryOverWebsiteProducts::PUBLISHED, CarryOverWebsiteProducts::CHOSEN])
            ->and($outcomes[0]['reason'])->toBe(__('website.refused.nothing_to_sell'))
            ->and($outcomes[2]['reason'])->toBe(__('website.refused.publish_limit', ['limit' => 1]))
            // At the partner's price, ready for them to publish.
            ->and(WebsiteProduct::query()->where('website_id', $open->id)->get()->map(fn (WebsiteProduct $row) => $row->price?->toDecimal())->unique()->all())->toBe(['3100.00']);
    });

    it('is not what Banij no longer offers', function () {
        $old = survivingTestProduct($this->closed);
        $old->product->forceFill(['partner_selling_status' => ProductStatus::PartnerSellingDisabled])->save();

        $outcomes = $this->carry->handle($this->closed, $this->open);

        expect($outcomes[0]['outcome'])->toBe(CarryOverWebsiteProducts::REFUSED)
            ->and(($this->on)($old))->toBeNull();
    });

    it('is nothing any shop since has had, one the partner deleted there included', function () {
        $between = survivingTestWebsite($this->account, '2026-06-02', '2026-07-01');
        $this->open->forceFill(['created_at' => CarbonImmutable::parse('2026-07-02')])->save();

        $never = survivingTestProduct($this->closed);
        $dropped = survivingTestProduct($this->closed);
        $deleted = survivingTestProduct($this->closed);
        $there = survivingTestProduct($this->closed);
        survivingTestProduct($between, attributes: ['product_id' => $dropped->product_id, 'status' => WebsiteProductStatus::Unpublished]);
        survivingTestProduct($this->open, attributes: ['product_id' => $deleted->product_id])->delete();
        $own = survivingTestProduct($this->open, '3900.00', ['product_id' => $there->product_id, 'status' => WebsiteProductStatus::Selected, 'published_at' => null]);

        expect($this->carry->missing($this->closed)->pluck('product_id')->all())->toBe([$never->product_id]);

        $this->carry->handle($this->closed, $this->open);
        $this->carry->handle($this->closed, $this->open, again: true);

        expect(($this->on)($never)->status)->toBe(WebsiteProductStatus::Published)
            ->and(($this->on)($dropped))->toBeNull()
            ->and(($this->on)($deleted))->toBeNull()
            // What the partner chose for themselves is theirs to publish.
            ->and($own->refresh()->status)->toBe(WebsiteProductStatus::Selected)
            ->and($own->price?->toDecimal())->toBe('3900.00');
    });

    it('goes only to the website in the closed one\'s place', function () {
        survivingTestProduct($this->closed);
        $stranger = survivingTestWebsite(survivingTestAccount(), '2026-06-02');
        $secondShop = survivingTestWebsite($this->account, '2026-08-01');

        expect($this->carry->handle($this->closed, $stranger))->toBe([])
            ->and($this->carry->handle($this->closed, $secondShop))->toBe([])
            ->and($this->carry->handle($this->open, $this->closed))->toBe([])
            ->and(WebsiteProduct::query()->where('website_id', '!=', $this->closed->id)->exists())->toBeFalse();
    });

    it('carries on where it was cut short, and one that breaks does not cost the rest', function () {
        $broken = survivingTestProduct($this->closed, attributes: ['display_order' => 1]);
        $fine = survivingTestProduct($this->closed, attributes: ['display_order' => 2]);

        $real = app(SetWebsiteProductPublication::class);
        $this->mock(SetWebsiteProductPublication::class, fn ($mock) => $mock->shouldReceive('publish')
            ->andReturnUsing(fn (WebsiteProduct $row, $actor) => $row->product_id === $broken->product_id
                ? throw new RuntimeException('The worker was stopped.')
                : $real->publish($row, $actor)));

        $outcomes = app(CarryOverWebsiteProducts::class)->handle($this->closed, $this->open);

        expect(array_column($outcomes, 'outcome'))->toBe([CarryOverWebsiteProducts::FAILED, CarryOverWebsiteProducts::PUBLISHED])
            // Chosen at the partner's own price, or not at all.
            ->and(($this->on)($broken)->price?->toDecimal())->toBe('3100.00')
            ->and(($this->on)($broken)->status)->toBe(WebsiteProductStatus::Selected)
            ->and(($this->on)($fine)->status)->toBe(WebsiteProductStatus::Published);

        $this->app->forgetInstance(SetWebsiteProductPublication::class);
        $this->app->instance(SetWebsiteProductPublication::class, $real);

        // The part run again finishes it.
        app(CarryOverWebsiteProducts::class)->handle($this->closed, $this->open, again: true);

        expect(($this->on)($broken)->status)->toBe(WebsiteProductStatus::Published);
    });

    it('does not count what the platform chose on a shop since closed and never put on sale', function () {
        // The shop in its place could publish nothing, and was closed in turn.
        $between = survivingTestWebsite($this->account, '2026-06-02', '2026-07-01');
        $this->open->forceFill(['created_at' => CarbonImmutable::parse('2026-07-02')])->save();
        $old = survivingTestProduct($this->closed);
        survivingTestProduct($between, attributes: ['product_id' => $old->product_id, 'status' => WebsiteProductStatus::Selected, 'published_at' => null, 'created_by' => null]);

        expect($this->carry->missing($this->closed)->pluck('product_id')->all())->toBe([$old->product_id]);

        $this->carry->handle($this->closed, $this->open);

        expect(($this->on)($old)->status)->toBe(WebsiteProductStatus::Published);
    });

    it('comes across from every closed shop behind the new one, when one closed before it could sell', function () {
        // B took A's place but could publish nothing, and was closed; C follows.
        $between = survivingTestWebsite($this->account, '2026-06-02', '2026-07-01');
        $this->open->forceFill(['created_at' => CarbonImmutable::parse('2026-07-02'), 'replaces_website_id' => $between->id])->save();
        $old = survivingTestProduct($this->closed);
        survivingTestProduct($between, attributes: ['product_id' => $old->product_id, 'status' => WebsiteProductStatus::Selected, 'published_at' => null, 'created_by' => null]);

        expect(app(WebsiteSuccession::class)->before($this->open)->pluck('id')->all())->toBe([$between->id, $this->closed->id]);

        CarryOverReplacedWebsiteProducts::dispatchSync($this->open->id);

        expect(($this->on)($old)->status)->toBe(WebsiteProductStatus::Published)
            ->and(($this->on)($old)->price?->toDecimal())->toBe('3100.00');
    });

    it('never comes back once the partner deleted it on a shop since, even one the platform chose', function () {
        $between = survivingTestWebsite($this->account, '2026-06-02', '2026-07-01');
        $this->open->forceFill(['created_at' => CarbonImmutable::parse('2026-07-02')])->save();
        $old = survivingTestProduct($this->closed);
        survivingTestProduct($between, attributes: ['product_id' => $old->product_id, 'status' => WebsiteProductStatus::Selected, 'published_at' => null, 'created_by' => null])->delete();

        expect($this->carry->missing($this->closed))->toHaveCount(0);
    });

    it('reaches back only past shops nobody chose a product for', function () {
        // B took A's place, and the partner stocked it themselves before closing it.
        $between = survivingTestWebsite($this->account, '2026-06-02', '2026-07-01');
        survivingTestProduct($between);
        $this->open->forceFill(['created_at' => CarbonImmutable::parse('2026-07-02'), 'replaces_website_id' => $between->id])->save();
        survivingTestProduct($this->closed);

        Queue::fake();
        (new CarryOverReplacedWebsiteProducts($this->open->id))->handle(app(CarryOverWebsiteProducts::class), app(WebsiteSuccession::class), app(CacheFactory::class));

        Queue::assertPushed(CarryOverReplacedWebsiteProducts::class, 1);
        Queue::assertPushed(CarryOverReplacedWebsiteProducts::class, fn (CarryOverReplacedWebsiteProducts $job) => $job->closedId === $between->id);
    });

    it('queues the rest before a part\'s work, once, so a part that dies loses nothing', function () {
        $this->open->forceFill(['replaces_website_id' => $this->closed->id])->save();
        $rows = range(900001, 900000 + CarryOverReplacedWebsiteProducts::AT_A_TIME + 2);
        $broken = Mockery::mock(CarryOverWebsiteProducts::class);
        $broken->shouldReceive('handle')->andThrow(new RuntimeException('The worker was stopped.'));

        Queue::fake();

        foreach ([1, 2] as $try) {
            $job = (new CarryOverReplacedWebsiteProducts($this->open->id, $this->closed->id, $rows))->withFakeQueueInteractions();
            $job->job->attempts = $try;

            expect(fn () => $job->handle($broken, app(WebsiteSuccession::class), app(CacheFactory::class)))->toThrow(RuntimeException::class);
        }

        Queue::assertPushed(CarryOverReplacedWebsiteProducts::class, 1);
        Queue::assertPushed(CarryOverReplacedWebsiteProducts::class, fn (CarryOverReplacedWebsiteProducts $next) => $next->rows === array_slice($rows, CarryOverReplacedWebsiteProducts::AT_A_TIME));
    });

    it('tries a part again when a product broke, and the try again finishes it', function () {
        $this->open->forceFill(['replaces_website_id' => $this->closed->id])->save();
        $old = survivingTestProduct($this->closed);

        $real = app(SetWebsiteProductPublication::class);
        $this->mock(SetWebsiteProductPublication::class, fn ($mock) => $mock->shouldReceive('publish')->andThrow(new RuntimeException('The worker was stopped.')));

        $first = (new CarryOverReplacedWebsiteProducts($this->open->id, $this->closed->id))->withFakeQueueInteractions();
        $first->handle(app(CarryOverWebsiteProducts::class), app(WebsiteSuccession::class), app(CacheFactory::class));

        $first->assertReleased(CarryOverReplacedWebsiteProducts::RETRY_AFTER_SECONDS);
        expect(($this->on)($old)->status)->toBe(WebsiteProductStatus::Selected);

        $this->app->forgetInstance(SetWebsiteProductPublication::class);
        $this->app->instance(SetWebsiteProductPublication::class, $real);

        $again = (new CarryOverReplacedWebsiteProducts($this->open->id, $this->closed->id))->withFakeQueueInteractions();
        $again->job->attempts = 2;
        $again->handle(app(CarryOverWebsiteProducts::class), app(WebsiteSuccession::class), app(CacheFactory::class));

        $again->assertNotReleased();
        expect(($this->on)($old)->status)->toBe(WebsiteProductStatus::Published);
    });

    it('comes across a large shop in parts, one job after another', function () {
        $this->open->forceFill(['replaces_website_id' => $this->closed->id])->save();
        $first = survivingTestProduct($this->closed);
        $last = survivingTestProduct($this->closed);

        // As many rows as one job takes, the two real ones either side of its end.
        $gone = range(900001, 900000 + CarryOverReplacedWebsiteProducts::AT_A_TIME - 1);
        $rows = [...$gone, $first->id, $last->id];

        Queue::fake();
        (new CarryOverReplacedWebsiteProducts($this->open->id, $this->closed->id, $rows))->handle(app(CarryOverWebsiteProducts::class), app(WebsiteSuccession::class), app(CacheFactory::class));

        expect(($this->on)($first)->status)->toBe(WebsiteProductStatus::Published)
            ->and(($this->on)($last))->toBeNull();

        Queue::assertPushed(CarryOverReplacedWebsiteProducts::class, 1);
        Queue::assertPushed(CarryOverReplacedWebsiteProducts::class, fn (CarryOverReplacedWebsiteProducts $next) => $next->websiteId === $this->open->id && $next->closedId === $this->closed->id && $next->rows === [$last->id]);

        (new CarryOverReplacedWebsiteProducts($this->open->id, $this->closed->id, [$last->id]))->handle(app(CarryOverWebsiteProducts::class), app(WebsiteSuccession::class), app(CacheFactory::class));

        expect(($this->on)($last)->status)->toBe(WebsiteProductStatus::Published);
    });
});

describe('websites:stranded-products', function () {
    beforeEach(function () {
        // Started again: three on sale, one of them put on the new shop since.
        $this->closed = survivingTestWebsite($this->account, '2026-01-01', '2026-06-01');
        $this->open = survivingTestWebsite($this->account, '2026-06-02');
        $this->products = collect([1, 2, 3])->map(fn (int $order) => survivingTestProduct($this->closed, attributes: ['display_order' => $order]));
        survivingTestProduct($this->open, attributes: ['product_id' => $this->products[0]->product_id]);

        // Closed, while another shop went on: that one is not in its place.
        $other = survivingTestAccount();
        $this->openAllAlong = survivingTestWebsite($other, '2026-01-01');
        $this->finishedWith = survivingTestWebsite($other, '2026-01-01', '2026-06-01');
        survivingTestProduct($this->finishedWith);

        $this->repairs = fn () => glob(storage_path('app/repairs/stranded-products-*.json')) ?: [];
        array_map('unlink', ($this->repairs)());
    });

    afterEach(function () {
        array_map('unlink', ($this->repairs)());
    });

    it('reports what was left where and what the shop in its place never had, and changes nothing', function () {
        $this->artisan('websites:stranded-products')
            ->expectsOutputToContain('2 closed website(s) with products left on sale; 1 can be put back. Nothing was changed.')
            ->expectsOutputToContain('--closed='.$this->closed->public_id)
            ->doesntExpectOutputToContain('--closed='.$this->finishedWith->public_id)
            ->assertSuccessful();

        expect(WebsiteProduct::query()->where('website_id', $this->open->id)->count())->toBe(1);
    });

    it('puts back what the closed websites named had, once, and fails when one named could not be done', function () {
        $this->artisan('websites:stranded-products', ['--apply' => true])->assertFailed();

        $this->artisan('websites:stranded-products', ['--apply' => true, '--closed' => [$this->closed->public_id]])
            ->expectsOutputToContain('2 on sale, 0 for the partner to finish, 0 not theirs to sell any more, 0 failed.')
            ->assertSuccessful();

        expect(WebsiteProduct::query()->where('website_id', $this->open->id)->published()->pluck('product_id')->sort()->values()->all())
            ->toBe($this->products->pluck('product_id')->sort()->values()->all())
            ->and(($this->repairs)())->toHaveCount(1);

        $this->artisan('websites:stranded-products', ['--apply' => true, '--closed' => [$this->closed->public_id]])
            ->expectsOutputToContain('0 on sale, 0 for the partner to finish')
            ->assertSuccessful();

        $this->artisan('websites:stranded-products', ['--apply' => true, '--closed' => [$this->finishedWith->public_id]])
            ->expectsOutputToContain('the partner has no open website in its place; name one with --to. Left as it was.')
            ->assertFailed();

        expect(WebsiteProduct::query()->where('website_id', $this->open->id)->count())->toBe(3)
            ->and(WebsiteProduct::query()->where('website_id', $this->openAllAlong->id)->exists())->toBeFalse();
    });

    it('fails the run when a product broke, and finishes it when run again', function () {
        $real = app(SetWebsiteProductPublication::class);
        $this->mock(SetWebsiteProductPublication::class, fn ($mock) => $mock->shouldReceive('publish')->andThrow(new RuntimeException('Boom')));

        $this->artisan('websites:stranded-products', ['--apply' => true, '--closed' => [$this->closed->public_id]])
            ->expectsOutputToContain('0 on sale, 0 for the partner to finish, 0 not theirs to sell any more, 2 failed.')
            ->assertFailed();

        $this->app->forgetInstance(SetWebsiteProductPublication::class);
        $this->app->instance(SetWebsiteProductPublication::class, $real);

        $this->artisan('websites:stranded-products', ['--apply' => true, '--closed' => [$this->closed->public_id]])
            ->expectsOutputToContain('2 on sale, 0 for the partner to finish, 0 not theirs to sell any more, 0 failed.')
            ->assertSuccessful();

        expect(WebsiteProduct::query()->where('website_id', $this->open->id)->published()->count())->toBe(3);
    });

    it('never puts on sale what an earlier carry left for the partner to finish', function () {
        // The new shop was given one of the three, chosen but not on sale (say, the limit).
        survivingTestProduct($this->open, attributes: ['product_id' => $this->products[1]->product_id, 'status' => WebsiteProductStatus::Selected, 'published_at' => null, 'created_by' => null]);

        $this->artisan('websites:stranded-products', ['--apply' => true, '--closed' => [$this->closed->public_id]])
            ->expectsOutputToContain('1 on sale, 0 for the partner to finish')
            ->assertSuccessful();

        expect(WebsiteProduct::query()->where('website_id', $this->open->id)->where('product_id', $this->products[1]->product_id)->sole()->status)
            ->toBe(WebsiteProductStatus::Selected);
    });

    it('takes --to only where time cannot tell, and records that staff chose it', function () {
        $elsewhere = survivingTestWebsite($this->account, '2026-08-01');

        $this->artisan('websites:stranded-products', ['--apply' => true, '--closed' => [$this->closed->public_id], '--to' => $elsewhere->public_id])
            ->expectsOutputToContain('the website in its place is '.$this->open->public_id.'; --to is only for where that is not clear. Left as it was.')
            ->assertFailed();

        expect(WebsiteProduct::query()->where('website_id', $elsewhere->id)->exists())->toBeFalse();
    });

    it('puts them on the website staff name, where time cannot tell', function () {
        $this->artisan('websites:stranded-products')
            ->expectsOutputToContain('not clear: '.$this->openAllAlong->public_id)
            ->assertSuccessful();

        $this->artisan('websites:stranded-products', ['--apply' => true, '--closed' => [$this->finishedWith->public_id], '--to' => $this->open->public_id])
            ->expectsOutputToContain("that website is another account's. Left as it was.")
            ->assertFailed();

        $this->artisan('websites:stranded-products', ['--apply' => true, '--closed' => [$this->finishedWith->public_id], '--to' => $this->openAllAlong->public_id])
            ->expectsOutputToContain('1 on sale, 0 for the partner to finish')
            ->assertSuccessful();

        expect(WebsiteProduct::query()->where('website_id', $this->openAllAlong->id)->published()->count())->toBe(1)
            ->and(AuditLog::query()->where('action', 'website.products_carried_over')->where('auditable_id', $this->openAllAlong->id)->sole()->after['named_by_staff'])->toBeTrue();
    });
});
