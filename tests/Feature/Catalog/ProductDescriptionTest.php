<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A product's full description, formatted in the editor: kept as clean HTML
 * whoever writes it, shown formatted where a page can show it, and as plain
 * words everywhere else — so nobody ever sees a tag, and a script never runs.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->manager = testPlatformStaff(PlatformRole::ProductManager);
    Category::create(['name' => 'Kitchen']);
    Brand::create(['name' => 'Walton']);
});

/** What the editor sends for a description with a heading, a list, a table and a link. */
function productDescriptionFromEditor(): string
{
    return '<h2 style="text-align: center">Why you will love it</h2>'
        .'<p>Cooks <strong>evenly</strong>, <a href="https://example.com/manual">see the manual</a>.</p>'
        .'<ul><li><p>Non-stick</p></li><li><p>2.8 litre</p></li></ul>'
        .'<table style="min-width: 50px"><colgroup><col><col></colgroup><tbody>'
        .'<tr><th colspan="1" rowspan="1"><p>Weight</p></th><td colspan="1" rowspan="1"><p>2.8 kg</p></td></tr>'
        .'</tbody></table>';
}

describe('saving', function () {
    it('keeps the formatting the editor sends, cleaned of anything unsafe', function () {
        $this->actingAs($this->manager)
            ->post(route('admin.catalog.products.store'), [
                'name' => 'Walton Rice Cooker 2.8L',
                'sku' => 'fwrc28abc',
                'category_id' => Category::query()->value('public_id'),
                'brand_id' => Brand::query()->value('public_id'),
                'base_cost' => '1800.00',
                'wholesale_price' => '2490.00',
                'description' => productDescriptionFromEditor().'<p onclick="steal()" style="color:red">Safe<script>alert(1)</script></p>',
            ])
            ->assertSessionHasNoErrors();

        expect(Product::query()->sole()->description)->toBe(
            '<h2 style="text-align: center">Why you will love it</h2>'
            .'<p>Cooks <strong>evenly</strong>, <a href="https://example.com/manual" target="_blank" rel="noopener noreferrer nofollow">see the manual</a>.</p>'
            .'<ul><li><p>Non-stick</p></li><li><p>2.8 litre</p></li></ul>'
            .'<table><tbody><tr><th><p>Weight</p></th><td><p>2.8 kg</p></td></tr></tbody></table>'
            .'<p>Safe</p>',
        );
    });

    it('stores text written anywhere else as paragraphs, and an empty editor as nothing', function () {
        $product = websiteTestProduct(['description' => "Line one\nstill one\n\nTwo <b>not bold</b>"]);

        expect($product->refresh()->description)->toBe("<p>Line one<br>\nstill one</p><p>Two &lt;b&gt;not bold&lt;/b&gt;</p>");

        $product->update(['description' => '<p></p>']);

        expect($product->refresh()->description)->toBeNull();
    });

    it('opens a description written before the editor as paragraphs', function () {
        $product = websiteTestProduct();
        DB::table('products')->where('id', $product->id)->update(['description' => "Old text\n\nSecond"]);

        $this->actingAs($this->manager)
            ->get(route('admin.catalog.products.edit', $product->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('product.description', '<p>Old text</p><p>Second</p>'));
    });
});

describe('what a storefront receives', function () {
    beforeEach(function () {
        $account = websiteTestAccount(extra: [
            PackageFeature::PartnerSellingEnabled->value => '1',
            PackageFeature::ProductPublishLimit->value => null,
        ]);

        $this->website = Website::factory()->forAccount($account)->active()->create();
        [$this->credential, $this->secret] = storefrontCredential($this->website, [CredentialScope::CatalogRead]);

        $this->product = websiteTestProduct(['description' => productDescriptionFromEditor()]);
        $this->selection = WebsiteProduct::create([
            'website_id' => $this->website->id,
            'business_account_id' => $this->website->business_account_id,
            'product_id' => $this->product->id,
            'status' => WebsiteProductStatus::Published,
            'sync_status' => WebsiteSyncStatus::Pending,
            'currency_code' => 'BDT',
            'price' => Money::fromDecimal('2600.00', Currency::BDT),
            'published_at' => now(),
        ]);
        websiteTestOwnsSelection($this->selection, 100);
    });

    it('sends the words as plain text, and the formatting alongside as safe HTML', function () {
        $response = storefrontCall($this->credential, $this->secret, 'products/'.$this->product->public_id)->assertOk();

        expect($response->json('description'))->toBe("Why you will love it\n\nCooks evenly, see the manual.\n\n• Non-stick\n• 2.8 litre\n\nWeight\n\n2.8 kg")
            ->and($response->json('description_html'))->toBe($this->product->refresh()->description)
            ->and($response->json('description_html'))->toContain('<table>')->not->toContain('<script');
    });

    it('sends the Partner\'s own wording, as paragraphs, when they wrote one', function () {
        $this->selection->update(['marketing_description' => "Eid favourite\n\nLimited <i>stock</i>"]);

        storefrontCall($this->credential, $this->secret, 'products/'.$this->product->public_id)
            ->assertOk()
            ->assertJsonPath('description', "Eid favourite\n\nLimited <i>stock</i>")
            ->assertJsonPath('description_html', '<p>Eid favourite</p><p>Limited &lt;i&gt;stock&lt;/i&gt;</p>');
    });
});
