<?php

use App\Domain\Order\Enums\AdminOrderTab;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Risk\Models\CourierCustomerCheck;
use App\Domain\Website\Models\Website;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\DemoStorefrontSeeder;
use Illuminate\Database\Eloquent\Collection;

beforeEach(function () {
    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->account->owner->forceFill(['email' => DemoStorefrontSeeder::PARTNER_EMAIL])->save();
    $this->website = Website::factory()->forAccount($this->account)->active()->create();
});

/**
 * @return Collection<int, Order>
 */
function demoOrdersSeederShopOrders(): Collection
{
    return Order::query()->where('source', OrderSource::Website->value)->where('storefront_order_reference', 'like', DemoOrdersSeeder::REFERENCE_PREFIX.'%')->get();
}

it('puts demo orders in every tab, with history, couriers\' records and risk', function () {
    $this->seed(DemoOrdersSeeder::class);

    $orders = demoOrdersSeederShopOrders();
    $wholesale = Order::query()->where('source', OrderSource::ErpWholesale->value)->get();

    foreach (AdminOrderTab::cases() as $tab) {
        // The demo walks the steps and the everyday exceptions; the rest need a courier or a case.
        if (in_array($tab, [AdminOrderTab::OutForDelivery, AdminOrderTab::PartiallyDelivered, AdminOrderTab::ExchangeRequested, AdminOrderTab::Exchanged], true)) {
            continue;
        }

        // Only a wholesale purchase is ever kept at Banij Warehouse.
        $shown = $tab === AdminOrderTab::Stored ? $wholesale : $orders;

        expect($shown->filter(fn (Order $order) => $tab === AdminOrderTab::All || $order->refresh()->stage === $tab->stage())->isNotEmpty())
            ->toBeTrue($tab->value);
    }

    // Every step was a legal one, each with its history row.
    expect($orders->firstWhere('storefront_order_reference', 'DEMO-0021')->statusHistory()->count())->toBeGreaterThan(5)
        ->and(CourierCustomerCheck::query()->count())->toBeGreaterThan(0)
        ->and($orders->every(fn (Order $order) => $order->riskAssessment !== null))->toBeTrue();
});

it('adds nothing when run again', function () {
    $this->seed(DemoOrdersSeeder::class);
    $count = Order::query()->count();

    $this->seed(DemoOrdersSeeder::class);

    expect(Order::query()->count())->toBe($count);
});
