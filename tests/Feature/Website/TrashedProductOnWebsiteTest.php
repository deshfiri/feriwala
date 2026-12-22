<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Catalog\Actions\ManageProducts;
use App\Domain\Catalog\Models\Product;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\SyncWebsiteInventory;
use App\Domain\Website\Actions\SyncWebsiteProduct;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A product moved to the catalogue's trash while it sits on a partner's website.
 *
 * The selection is kept, so restoring the product brings it back as it was, but
 * while the product is in the trash nothing may show, sync or act on it. Before
 * this, opening the website's products page failed outright ("termsFor():
 * Argument #1 ($product) must be of type Product, null given").
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::ProductPublishLimit->value => '1',
        PackageFeature::PartnerSellingEnabled->value => '1',
    ]);
    $this->website = Website::factory()->forAccount($this->account)->active()->create();

    $this->kept = websiteTestProduct();
    $this->trashed = websiteTestProduct();

    foreach ([$this->kept, $this->trashed] as $product) {
        websiteTestPurchase($this->account, $product);
    }

    $this->keptSelection = trashedProductSelection($this->website, $this->kept, WebsiteProductStatus::Selected);
    $this->trashedSelection = trashedProductSelection($this->website, $this->trashed, WebsiteProductStatus::Published);

    app(ManageProducts::class)->trash(testPlatformStaff(PlatformRole::SuperAdmin), $this->trashed, 'Discontinued by the vendor.');
});

function trashedProductSelection(Website $website, Product $product, WebsiteProductStatus $status): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => $product->id,
        'status' => $status,
        'sync_status' => WebsiteSyncStatus::Synced,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2500.00', Currency::BDT),
        'published_at' => $status === WebsiteProductStatus::Published ? now() : null,
    ]);
}

it('opens the website\'s products page, leaving out the product in the trash', function () {
    $this->actingAs($this->account->owner)
        ->get(route('websites.products.index', $this->website->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('selections.data', 1)
            ->where('selections.data.0.id', $this->keptSelection->public_id)
            // Nor does it use up the publishing limit.
            ->where('publishing.used', 0));
});

it('treats the selection as not there while its product is in the trash', function () {
    $this->actingAs($this->account->owner)
        ->put(route('websites.products.publication.update', [$this->website->public_id, $this->trashedSelection->public_id]), ['published' => false])
        ->assertNotFound();

    $this->actingAs($this->account->owner)
        ->patch(route('websites.products.update', [$this->website->public_id, $this->trashedSelection->public_id]), ['price' => '2600.00'])
        ->assertNotFound();
});

it('tells the storefront nothing about it while it is in the trash', function () {
    expect(app(SyncWebsiteProduct::class)->handle($this->trashedSelection->refresh(), WebhookEvent::ProductUpdated))->toBeNull();

    // The stock sync goes through the live selections without failing.
    app(SyncWebsiteInventory::class)->forWebsite($this->website);
})->throwsNoExceptions();

it('brings the selection back as it was when the product is restored', function () {
    app(ManageProducts::class)->restore(testPlatformStaff(PlatformRole::SuperAdmin), Product::withTrashed()->findOrFail($this->trashed->id));

    $this->actingAs($this->account->owner)
        ->get(route('websites.products.index', $this->website->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('selections.data', 2)
            ->where('publishing.used', 1));

    expect($this->trashedSelection->refresh()->status)->toBe(WebsiteProductStatus::Published);
});

it('opens on the mobile app too', function () {
    $token = $this->account->owner->createToken('test')->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/mobile/v1/websites/'.$this->website->public_id.'/products')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});
