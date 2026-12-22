<?php

use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use Database\Seeders\DemoStorefrontSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->account->owner->forceFill(['email' => DemoStorefrontSeeder::PARTNER_EMAIL])->save();
    $this->website = Website::factory()->forAccount($this->account)->active()->create();
});

it('buys, stocks and publishes the demo products on Partner 1\'s website', function () {
    $this->seed(DemoStorefrontSeeder::class);

    $selections = WebsiteProduct::query()->where('website_id', $this->website->id)->get();

    expect($selections)->toHaveCount(12)
        ->and($selections->every(fn (WebsiteProduct $selection) => $selection->status === WebsiteProductStatus::Published))->toBeTrue()
        ->and(Order::query()->where('business_account_id', $this->account->id)->whereNotNull('paid_at')->count())->toBe(1)
        ->and((int) DB::table('partner_stock_items')->where('business_account_id', $this->account->id)->sum('available'))
        ->toBe(12 * DemoStorefrontSeeder::STOCK);
});

it('adds nothing when run again', function () {
    $this->seed(DemoStorefrontSeeder::class);
    $this->seed(DemoStorefrontSeeder::class);

    expect(WebsiteProduct::query()->where('website_id', $this->website->id)->count())->toBe(12)
        ->and(Order::query()->where('business_account_id', $this->account->id)->count())->toBe(1);
});

it('refuses without Partner 1', function () {
    $this->account->owner->forceFill(['email' => 'someone-else@banij.test'])->save();

    $this->seed(DemoStorefrontSeeder::class);
})->throws(RuntimeException::class, DemoStorefrontSeeder::PARTNER_EMAIL);
