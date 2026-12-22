<?php

use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * A connected storefront of a Conditional account sells every product published
 * on the website, bought or not, exactly as a Non-Conditional one does: what
 * the partner has not bought is sold from central stock. (The one difference
 * between the account types, wallet cover for an order, is tested in
 * NonConditionalPublishingTest.)
 */
beforeEach(function () {
    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);

    $this->website = Website::factory()->forAccount($this->account)->active()->create();

    [$this->credential, $this->secret] = storefrontCredential($this->website, [
        CredentialScope::CatalogRead, CredentialScope::InventoryRead, CredentialScope::OrdersWrite,
    ]);
});

/**
 * A published selection of a fresh product on the test website.
 */
function wholeCatalogueSelection(Website $website): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => $website->business_account_id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT),
        'published_at' => now(),
    ]);
}

it('lists and serves every published product, bought or not', function () {
    $bought = wholeCatalogueSelection($this->website);
    $notBought = wholeCatalogueSelection($this->website);
    websiteTestPurchase($this->account, $bought->product);

    storefrontCall($this->credential, $this->secret, 'products')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    storefrontCall($this->credential, $this->secret, 'products/'.$bought->product->public_id)->assertOk();
    storefrontCall($this->credential, $this->secret, 'products/'.$notBought->product->public_id)->assertOk();
});

it('keeps listing a product whose purchase is unpaid or cancelled', function () {
    $unpaid = wholeCatalogueSelection($this->website);
    $cancelled = wholeCatalogueSelection($this->website);
    websiteTestPurchase($this->account, $unpaid->product, ['paid_at' => null]);
    websiteTestPurchase($this->account, $cancelled->product, ['cancelled_at' => now()]);

    storefrontCall($this->credential, $this->secret, 'products')->assertOk()->assertJsonCount(2, 'data');
});

it('quotes a product the partner has not bought', function () {
    $notBought = wholeCatalogueSelection($this->website);

    storefrontCall($this->credential, $this->secret, 'checkout/quote', method: 'POST', body: (string) json_encode([
        'items' => [['sku' => $notBought->product->sku, 'quantity' => 1]],
        'payment_method' => 'online',
    ]), overrides: ['headers' => ['Content-Type' => 'application/json']])
        ->assertOk();
});
