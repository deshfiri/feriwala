<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Queries\PartnerStockSummary;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\DeleteProductFromWebsite;
use App\Domain\Website\Actions\ManageWebhookEndpoint;
use App\Domain\Website\Actions\SyncWebsiteCatalogue;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Website\Models\WebsiteHomeSectionItem;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Queries\WebsiteHomeSettings;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/**
 * Deleting a product from a website (§15): it goes from the website for good,
 * and everything that was ever sold from it stays readable.
 */
beforeEach(function () {
    Http::fake(['*' => Http::response('ok')]);

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->website = Website::factory()->forAccount($this->account)->active()->create();
    $this->selection = deleteTestSelection($this->website, WebsiteProductStatus::Unpublished);
    $this->actingAs($this->account->owner);
});

function deleteTestSelection(Website $website, WebsiteProductStatus $status, ?Product $product = null): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => ($product ?? websiteTestProduct())->id,
        'status' => $status,
        'sync_status' => WebsiteSyncStatus::Synced,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => $status === WebsiteProductStatus::Selected ? null : now(),
    ]);
}

/** A line of an order placed on the website, sold from this selection. */
function deleteTestSale(WebsiteProduct $selection): OrderItem
{
    $buyer = WebsiteCustomer::create(['website_id' => $selection->website_id, 'mobile' => '+8801712345678', 'name' => 'Ayesha Rahman']);
    $order = Order::factory()->create([
        'source' => OrderSource::Website,
        'business_account_id' => $selection->business_account_id,
        'website_id' => $selection->website_id,
        'website_customer_id' => $buyer->id,
        'storefront_order_reference' => 'SF-DELETED',
        'placed_by' => null,
        'cart_id' => null,
    ]);
    $price = Money::fromDecimal('2600.00', Currency::BDT);

    return $order->items()->create([
        'line_number' => 1, 'product_id' => $selection->product_id, 'website_product_id' => $selection->id,
        'sku' => $selection->product->sku, 'product_name' => $selection->product->name, 'quantity' => 1,
        'currency_code' => 'BDT', 'unit_price' => $price, 'line_subtotal' => $price, 'line_total' => $price,
    ]);
}

function deleteTestRequest(WebsiteProduct $selection, string $route = 'websites.products.destroy')
{
    return test()->delete(route($route, [$selection->website->public_id, $selection->public_id]));
}

it('deletes an unpublished product that was already ordered, and keeps what its order says', function () {
    $line = deleteTestSale($this->selection);

    deleteTestRequest($this->selection)->assertRedirect()->assertSessionHasNoErrors();

    $this->get(route('websites.products.index', $this->website->public_id))
        ->assertInertia(fn ($page) => $page->has('selections.data', 0));

    expect(WebsiteProduct::query()->count())->toBe(0)
        ->and($line->refresh()->website_product_id)->toBe($this->selection->id)
        ->and(WebsiteProduct::withTrashed()->find($line->website_product_id)->price->toDecimal())->toBe('2600.00')
        ->and(Product::query()->whereKey($this->selection->product_id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'website.product_deleted')->where('actor_id', $this->account->owner->id)->count())->toBe(1);
});

it('can be chosen again, as new', function () {
    $this->selection->update(['is_featured' => true, 'promo_title' => 'Eid offer']);
    deleteTestSale($this->selection);
    deleteTestRequest($this->selection);

    $this->post(route('websites.products.store', $this->website->public_id), ['product' => $this->selection->product->public_id])
        ->assertSessionHasNoErrors();

    $again = WebsiteProduct::query()->sole();

    expect($again->id)->not->toBe($this->selection->id)
        ->and($again->status)->toBe(WebsiteProductStatus::Selected)
        ->and($again->is_featured)->toBeFalse()
        ->and($again->promo_title)->toBeNull();

    // Still once per website, for as long as it is there; and deleted again as easily.
    $this->post(route('websites.products.store', $this->website->public_id), ['product' => $this->selection->product->public_id])
        ->assertSessionHasErrors('product');
    deleteTestRequest($again)->assertSessionHasNoErrors();
    expect(WebsiteProduct::withTrashed()->count())->toBe(2);
});

it('takes it off the home page and out of its labels', function () {
    $label = app(WebsiteHomeSettings::class)->labels($this->website)[0];
    $this->put(route('websites.products.labels.update', [$this->website->public_id, $this->selection->public_id]), ['labels' => [$label['id']]])
        ->assertSessionHasNoErrors();
    $section = $this->website->homeSections()->create(['key' => 'featured_products', 'position' => 0, 'is_enabled' => true]);
    WebsiteHomeSectionItem::query()->create(['website_home_section_id' => $section->id, 'website_product_id' => $this->selection->id, 'position' => 0]);

    deleteTestRequest($this->selection);

    expect(WebsiteHomeSectionItem::query()->count())->toBe(0)
        ->and($this->selection->labels()->count())->toBe(0);
});

it('says under My Products that it is no longer there, and how to delete it while it is', function () {
    $state = fn () => collect(app(PartnerStockSummary::class)->forProducts($this->account, [$this->selection->product_id])[$this->selection->product_id]['storefronts'])
        ->sole()['selection'];

    expect($state())->toBe($this->selection->public_id);
    deleteTestRequest($this->selection);
    expect($state())->toBeNull();
});

it('tells the website first when the product is still on sale', function () {
    app(ManageWebhookEndpoint::class)->configure($this->website, $this->account->owner, 'https://shop.example.com/feriwala/webhooks');
    $onSale = deleteTestSelection($this->website, WebsiteProductStatus::Published);

    deleteTestRequest($onSale)->assertSessionHasNoErrors();

    $told = WebhookDelivery::query()->where('subject_id', $onSale->id)->sole();
    $gone = WebsiteProduct::withTrashed()->find($onSale->id);

    expect($told->event_type)->toBe(WebhookEvent::ProductUnpublished)
        ->and($gone->trashed())->toBeTrue()
        ->and($gone->status)->toBe(WebsiteProductStatus::Unpublished)
        // Delivered, so nothing is announced about it again.
        ->and($gone->sync_status)->toBe(WebsiteSyncStatus::Synced)
        ->and(app(SyncWebsiteCatalogue::class)->handle($this->website))->toBe(0);
});

it('still tells a website that was not reachable when the product went, unless it is back on sale', function () {
    $this->selection->update(['sync_status' => WebsiteSyncStatus::Pending]);
    deleteTestRequest($this->selection);
    app(ManageWebhookEndpoint::class)->configure($this->website, $this->account->owner, 'https://shop.example.com/feriwala/webhooks');

    $again = deleteTestSelection($this->website, WebsiteProductStatus::Published, $this->selection->product);
    WebsiteProduct::query()->whereKey($again->id)->toBase()->update(['last_synced_at' => now()->addMinute()]);
    app(SyncWebsiteCatalogue::class)->handle($this->website);
    expect(WebhookDelivery::query()->where('subject_id', $this->selection->id)->count())->toBe(0);

    app(DeleteProductFromWebsite::class)->handle($again, $this->account->owner);
    app(SyncWebsiteCatalogue::class)->handle($this->website);
    app(SyncWebsiteCatalogue::class)->handle($this->website);
    expect(WebhookDelivery::query()->where('subject_id', $this->selection->id)->sole()->event_type)->toBe(WebhookEvent::ProductUnpublished);
});

it('opens the page before when the last product of the last page is deleted', function () {
    foreach (range(1, 20) as $_) {
        deleteTestSelection($this->website, WebsiteProductStatus::Selected);
    }

    $second = route('websites.products.index', [$this->website->public_id, 'status' => '', 'page' => 2]);
    $this->get($second)->assertInertia(fn ($page) => $page->has('selections.data', 1));

    deleteTestRequest($this->selection);

    $this->followingRedirects()->get($second)
        ->assertInertia(fn ($page) => $page->has('selections.data', 20)->where('selections.current_page', 1));
});

it('lets staff delete it for the partner, from the admin panel', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin));

    deleteTestRequest($this->selection, 'admin.websites.products.destroy')->assertSessionHasNoErrors();

    expect(WebsiteProduct::query()->count())->toBe(0);
});

it('deletes it from the phone app, and never another business\'s', function () {
    $theirs = deleteTestSelection(
        Website::factory()->forAccount(websiteTestAccount())->active()->create(),
        WebsiteProductStatus::Unpublished,
    );
    deleteTestRequest($theirs)->assertNotFound();

    Sanctum::actingAs($this->account->owner);
    $this->deleteJson(route('mobile.v1.websites.products.destroy', [$theirs->website->public_id, $theirs->public_id]))->assertNotFound();
    $this->deleteJson(route('mobile.v1.websites.products.destroy', [$this->website->public_id, $this->selection->public_id]))->assertNoContent();

    expect(WebsiteProduct::query()->pluck('id')->all())->toBe([$theirs->id]);
});
