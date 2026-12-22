<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Catalog\Models\Category;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\ManageWebsiteLabels;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Home\HomeSections;
use App\Domain\Website\Home\ProductLabels;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteLabel;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A partner arranging their storefront's home page and labelling products
 * (D52), and the storefront reading it from `GET /home`.
 */
beforeEach(function () {
    Http::fake();

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->website = Website::factory()->forAccount($this->account)->active()->create();

    [$this->credential, $this->secret] = storefrontCredential($this->website);
});

/**
 * A published selection on the website, named so a test can read the order.
 *
 * @param  array<string, mixed>  $attributes
 */
function homeSectionSelection(Website $website, string $name, array $attributes = [], ?Category $category = null): WebsiteProduct
{
    $selection = WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct([
            'name' => $name,
            ...($category === null ? [] : ['category_id' => $category->id]),
        ])->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Synced,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
        ...$attributes,
    ]);

    websiteTestOwnsSelection($selection, 10);

    return $selection;
}

/**
 * The home page's sections as a partner would send them, starting from the
 * defaults and changed by `$changes`, keyed by section.
 *
 * @param  array<string, array<string, mixed>>  $changes
 * @param  list<string>|null  $order
 * @return list<array<string, mixed>>
 */
function homeSectionsInput(array $changes = [], ?array $order = null): array
{
    return array_map(fn (string $key) => [
        'key' => $key,
        'enabled' => true,
        'title' => null,
        'limit' => HomeSections::ALL[$key]['limit'],
        'picked' => [],
        ...($changes[$key] ?? []),
    ], $order ?? HomeSections::keys());
}

/**
 * @return array<string, array<string, mixed>>
 */
function homeSectionsFromApi(mixed $test): array
{
    $sections = storefrontCall($test->credential, $test->secret, 'home')->assertOk()->json('data.sections');

    return collect($sections)->keyBy('key')->all();
}

function homeLabel(Website $website, string $key): WebsiteLabel
{
    return app(ManageWebsiteLabels::class)->all($website)->firstWhere('key', $key);
}

it('shows the shop\'s sections with sensible defaults before the partner touches anything', function () {
    $older = homeSectionSelection($this->website, 'Older', ['published_at' => now()->subDay()]);
    $newer = homeSectionSelection($this->website, 'Newer');
    homeSectionSelection($this->website, 'Unpublished', ['status' => WebsiteProductStatus::Selected, 'published_at' => null]);

    $response = storefrontCall($this->credential, $this->secret, 'home')->assertOk();
    $sections = collect($response->json('data.sections'))->keyBy('key');

    // Nothing has sold and nothing is featured or on sale: those sections are left out.
    expect($sections->keys()->all())->toBe(['featured_categories', 'new_arrivals'])
        ->and($sections['new_arrivals']['title'])->toBe('New arrivals')
        ->and($sections['new_arrivals']['browse'])->toBe(['sort' => 'newest'])
        ->and(array_column($sections['new_arrivals']['products'], 'name'))->toBe(['Newer', 'Older'])
        ->and($sections['new_arrivals']['products'][0]['labels'])->toBe([])
        // The same product object GET /products returns, legacy money keys included.
        ->and($sections['new_arrivals']['products'][0]['variants'][0]['price'])->toHaveKey('minor_units')
        ->and($sections['featured_categories']['kind'])->toBe('categories')
        ->and($sections['featured_categories']['categories'][0]['id'])->toBe($newer->product->category->public_id);
});

it('shows the default name for a section whose title was left blank or only spaces', function () {
    homeSectionSelection($this->website, 'Fresh one');
    $this->website->homeSections()->create(['key' => 'new_arrivals', 'title' => '   ', 'is_enabled' => true, 'item_limit' => 12, 'position' => 0]);

    expect(homeSectionsFromApi($this)['new_arrivals']['title'])->toBe('New arrivals');
});

it('fills a section with picked products first, then labelled ones, then automatically, without repeats', function () {
    $picked = homeSectionSelection($this->website, 'Picked', ['published_at' => now()->subDays(5)]);
    $labelled = homeSectionSelection($this->website, 'Labelled', ['published_at' => now()->subDays(3)]);
    $newest = homeSectionSelection($this->website, 'Newest');
    $notOnSale = homeSectionSelection($this->website, 'Not on sale', ['status' => WebsiteProductStatus::Selected, 'published_at' => null]);

    app(ManageWebsiteLabels::class)->assign($this->website, $this->account->owner, $labelled, [homeLabel($this->website, 'new_arrival')->public_id]);

    $this->actingAs($this->account->owner)
        ->put(route('websites.settings.home-sections.update', $this->website->public_id), [
            'sections' => homeSectionsInput([
                'new_arrivals' => ['title' => 'Just in', 'limit' => 3, 'picked' => [$picked->public_id, $notOnSale->public_id]],
            ]),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('websites.settings.edit', $this->website->public_id));

    $section = homeSectionsFromApi($this)['new_arrivals'];

    expect($section['title'])->toBe('Just in')
        ->and($section['limit'])->toBe(3)
        ->and(array_column($section['products'], 'name'))->toBe(['Picked', 'Labelled', 'Newest'])
        ->and($section['products'][1]['labels'])->toBe([[
            'key' => 'new_arrival', 'name' => 'New Arrival', 'background' => '#2563eb', 'color' => '#ffffff',
        ]]);
});

it('keeps the partner\'s order, leaves out hidden sections, and caps a section at its limit', function () {
    foreach (range(1, 14) as $index) {
        homeSectionSelection($this->website, sprintf('Product %02d', $index), ['published_at' => now()->subMinutes($index), 'is_featured' => true]);
    }

    $this->actingAs($this->account->owner)
        ->put(route('websites.settings.home-sections.update', $this->website->public_id), [
            'sections' => homeSectionsInput(
                ['featured_categories' => ['enabled' => false], 'featured' => ['limit' => 12]],
                ['featured', 'sale', 'new_arrivals', 'best_sellers', 'trending', 'featured_categories'],
            ),
        ])
        ->assertSessionHasNoErrors();

    $sections = homeSectionsFromApi($this);

    expect(array_keys($sections))->toBe(['featured', 'new_arrivals'])
        ->and($sections['featured']['products'])->toHaveCount(HomeSections::MOST)
        // Filled automatically by "Featured", so "New arrivals" shows the other two.
        ->and(array_column($sections['new_arrivals']['products'], 'name'))->toBe(['Product 13', 'Product 14']);
});

it('shows best sellers only once something has sold, and sale items only while on promotion', function () {
    $sold = homeSectionSelection($this->website, 'Sold');
    homeSectionSelection($this->website, 'Unsold');
    homeSectionSelection($this->website, 'Discounted', [
        'promotional_price' => Money::fromDecimal('2200.00', Currency::BDT),
        'promotion_starts_at' => now()->subDay(),
        'promotion_ends_at' => now()->addDay(),
    ]);

    DB::table('website_product_sales')->insert([
        'website_product_id' => $sold->id,
        'website_id' => $this->website->id,
        'net_units' => 4,
        'order_count' => 2,
        'window_starts_at' => now()->subDays(30),
        'refreshed_at' => now(),
    ]);

    $this->actingAs($this->account->owner)
        ->put(route('websites.settings.home-sections.update', $this->website->public_id), [
            'sections' => homeSectionsInput([], ['best_sellers', 'sale', 'trending', 'new_arrivals', 'featured', 'featured_categories']),
        ])
        ->assertSessionHasNoErrors();

    $sections = homeSectionsFromApi($this);

    expect(array_column($sections['best_sellers']['products'], 'name'))->toBe(['Sold'])
        ->and(array_column($sections['sale']['products'], 'name'))->toBe(['Discounted'])
        ->and($sections['sale']['browse'])->toBe(['flash_deal' => 'true'])
        // The only seller is already shown automatically above.
        ->and($sections)->not->toHaveKey('trending');
});

it('shows the picked categories in order, only ones the shop sells in', function () {
    $shoes = Category::create(['name' => 'Shoes', 'slug' => 'shoes-'.Str::lower(Str::random(5)), 'is_active' => true]);
    $bags = Category::create(['name' => 'Bags', 'slug' => 'bags-'.Str::lower(Str::random(5)), 'is_active' => true]);
    homeSectionSelection($this->website, 'Sneaker', [], $shoes);
    homeSectionSelection($this->website, 'Tote', [], $bags);

    $this->actingAs($this->account->owner)
        ->put(route('websites.settings.home-sections.update', $this->website->public_id), [
            'sections' => homeSectionsInput(['featured_categories' => ['title' => 'Shop by category', 'picked' => [$bags->public_id, $shoes->public_id]]]),
        ])
        ->assertSessionHasNoErrors();

    $section = homeSectionsFromApi($this)['featured_categories'];

    expect($section['title'])->toBe('Shop by category')
        ->and(array_column($section['categories'], 'name'))->toBe(['Bags', 'Shoes']);

    // A category the shop has nothing in cannot be picked.
    $elsewhere = Category::create(['name' => 'Toys', 'slug' => 'toys-'.Str::lower(Str::random(5)), 'is_active' => true]);

    $this->actingAs($this->account->owner)
        ->put(route('websites.settings.home-sections.update', $this->website->public_id), [
            'sections' => homeSectionsInput(['featured_categories' => ['picked' => [$elsewhere->public_id]]]),
        ])
        ->assertSessionHasErrors('sections.0.picked');
});

it('refuses another shop\'s product, too many products, and a partial list of sections', function () {
    $otherWebsite = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    $theirs = homeSectionSelection($otherWebsite, 'Theirs');

    $save = fn (array $sections) => $this->actingAs($this->account->owner)
        ->put(route('websites.settings.home-sections.update', $this->website->public_id), ['sections' => $sections]);

    $save(homeSectionsInput(['new_arrivals' => ['picked' => [$theirs->public_id]]]))->assertSessionHasErrors('sections.1.picked');
    $save(homeSectionsInput(['new_arrivals' => ['limit' => 13]]))->assertSessionHasErrors('sections.1.limit');
    $save(array_slice(homeSectionsInput(), 1))->assertSessionHasErrors('sections');

    expect($this->website->homeSections()->count())->toBe(0);
});

it('lets a partner manage labels: rename built-in ones, add their own, and never delete a built-in one', function () {
    $selection = homeSectionSelection($this->website, 'Labelled');
    $owner = $this->account->owner;

    $this->actingAs($owner)
        ->post(route('websites.settings.labels.store', $this->website->public_id), ['name' => 'Eid Special', 'background' => '#0F766E', 'color' => '#ffffff'])
        ->assertSessionHasNoErrors();

    $mine = $this->website->labels()->where('name', 'Eid Special')->sole();
    expect($mine->background)->toBe('#0f766e')
        ->and($this->website->labels()->count())->toBe(count(ProductLabels::BUILT_IN) + 1);

    $this->actingAs($owner)
        ->post(route('websites.settings.labels.store', $this->website->public_id), ['name' => 'eid special', 'background' => '#000000', 'color' => '#ffffff'])
        ->assertSessionHasErrors('name');
    $this->actingAs($owner)
        ->post(route('websites.settings.labels.store', $this->website->public_id), ['name' => 'Bad', 'background' => 'red', 'color' => '#ffffff'])
        ->assertSessionHasErrors('background');

    $sale = homeLabel($this->website, 'sale');

    $this->actingAs($owner)
        ->put(route('websites.products.labels.update', [$this->website->public_id, $selection->public_id]), ['labels' => [$mine->public_id, $sale->public_id]])
        ->assertSessionHasNoErrors();

    $this->actingAs($owner)
        ->put(route('websites.settings.labels.update', [$this->website->public_id, $sale->public_id]), ['name' => 'Offer', 'background' => '#b91c1c', 'color' => '#fef2f2'])
        ->assertSessionHasNoErrors();

    expect($selection->fresh()->sync_status)->toBe(WebsiteSyncStatus::Pending);

    $labels = storefrontCall($this->credential, $this->secret, 'products/'.$selection->product->public_id)->assertOk()->json('labels');
    expect(array_column($labels, 'name'))->toEqualCanonicalizing(['Eid Special', 'Offer'])
        ->and(collect($labels)->firstWhere('key', 'sale')['color'])->toBe('#fef2f2');

    $this->actingAs($owner)
        ->delete(route('websites.settings.labels.destroy', [$this->website->public_id, $sale->public_id]))
        ->assertSessionHasErrors('label');
    $this->actingAs($owner)
        ->delete(route('websites.settings.labels.destroy', [$this->website->public_id, $mine->public_id]))
        ->assertSessionHasNoErrors();

    expect($selection->labels()->pluck('name')->all())->toBe(['Offer']);
});

it('refuses too many labels on a product, and another shop\'s label', function () {
    $selection = homeSectionSelection($this->website, 'Labelled');
    $labels = app(ManageWebsiteLabels::class)->all($this->website)->pluck('public_id')->all();
    $otherWebsite = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    $theirs = app(ManageWebsiteLabels::class)->all($otherWebsite)->first();

    $this->actingAs($this->account->owner)
        ->put(route('websites.products.labels.update', [$this->website->public_id, $selection->public_id]), ['labels' => array_slice($labels, 0, 6)])
        ->assertSessionHasErrors('labels');
    $this->actingAs($this->account->owner)
        ->put(route('websites.products.labels.update', [$this->website->public_id, $selection->public_id]), ['labels' => [$theirs->public_id]])
        ->assertSessionHasErrors('labels');

    expect($selection->labels()->count())->toBe(0);
});

it('gives the settings page the sections, labels and product search', function () {
    $selection = homeSectionSelection($this->website, 'Blue panjabi');
    homeSectionSelection($this->website, 'Red saree');

    $this->actingAs($this->account->owner)
        ->get(route('websites.settings.section', ['website' => $this->website->public_id, 'section' => 'home']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('home.sections', count(HomeSections::keys()))
            ->where('home.sections.1.key', 'new_arrivals')
            ->where('home.sections.1.default_title', 'New arrivals')
            ->has('home.labels', count(ProductLabels::BUILT_IN))
            ->where('home.most', HomeSections::MOST)
            ->missing('home_product_matches'));

    $this->actingAs($this->account->owner)
        ->get(route('websites.settings.edit', ['website' => $this->website->public_id, 'home_search' => 'panjabi']))
        ->assertInertia(fn (Assert $page) => $page
            ->reloadOnly('home_product_matches', fn (Assert $reload) => $reload
                ->has('home_product_matches', 1)
                ->where('home_product_matches.0.id', $selection->public_id)));

    // Words in any order, and only this website's own products, another's with the same name aside.
    homeSectionSelection(Website::factory()->forAccount(websiteTestAccount())->active()->create(), 'Blue panjabi');

    $this->actingAs($this->account->owner)
        ->get(route('websites.settings.edit', ['website' => $this->website->public_id, 'home_search' => 'panjabi blue']))
        ->assertInertia(fn (Assert $page) => $page
            ->reloadOnly('home_product_matches', fn (Assert $reload) => $reload
                ->has('home_product_matches', 1)
                ->where('home_product_matches.0.id', $selection->public_id)));
});

it('lets platform staff arrange a partner\'s home page, and refuses the admin routes to the partner', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $staff = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->actingAs($staff)
        ->put(route('admin.websites.settings.home-sections.update', $this->website->public_id), [
            'sections' => homeSectionsInput(['trending' => ['enabled' => false]]),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.websites.settings.edit', $this->website->public_id));

    expect($this->website->homeSections()->where('key', 'trending')->sole()->is_enabled)->toBeFalse();

    $this->actingAs($this->account->owner)
        ->put(route('admin.websites.settings.home-sections.update', $this->website->public_id), ['sections' => homeSectionsInput()])
        ->assertForbidden();
});
