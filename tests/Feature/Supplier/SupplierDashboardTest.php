<?php

use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Actions\OpenSupplierWallet;
use App\Domain\Supplier\Data\SupplierPostingContext;
use App\Domain\Supplier\Enums\ListingStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\SupplierWalletService;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The Supplier portal's landing screen (D25, P13-1) -- the operational
 * snapshot cards added alongside the shell's visual redesign.
 *
 * Every figure is scoped by this Supplier's own supplier_id (§31.3); the
 * active-listings fixture below always creates a second, unrelated
 * Supplier's listing too, so a count that leaked across suppliers would
 * fail this test. withdrawals_pending is the identical query shape scoped
 * the same way, only proven present and zero here -- constructing a real
 * withdrawal exercises wallet funding and payout methods, already covered
 * end-to-end in SupplierWalletTest.
 */
it('shows no snapshot while the supplier is not yet operational', function () {
    $supplier = Supplier::factory()->draft()->create();

    $this->actingAs($supplier, 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('supplier/dashboard')
            ->where('isOperational', false)
            ->where('snapshot', null),
        );
});

it('counts only this supplier\'s own active listings', function () {
    $supplier = Supplier::factory()->create();
    $stranger = Supplier::factory()->create();

    supplierTestListing($supplier, status: ListingStatus::Approved);
    supplierTestListing($supplier, status: ListingStatus::PartiallyApproved);
    supplierTestListing($supplier, status: ListingStatus::UnderReview);
    supplierTestListing($stranger, status: ListingStatus::Approved);

    $this->actingAs($supplier, 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('supplier/dashboard')
            ->where('isOperational', true)
            ->where('snapshot.active_listings', 2)
            ->where('snapshot.withdrawals_pending', 0),
        );
});

it('counts only this supplier\'s own pending listings, not an approved or a stranger\'s', function () {
    $supplier = Supplier::factory()->create();
    $stranger = Supplier::factory()->create();

    supplierTestListing($supplier, status: ListingStatus::Submitted);
    supplierTestListing($supplier, status: ListingStatus::UnderReview);
    supplierTestListing($supplier, status: ListingStatus::CorrectionRequired);
    supplierTestListing($supplier, status: ListingStatus::Approved);
    supplierTestListing($stranger, status: ListingStatus::Submitted);

    $this->actingAs($supplier, 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('snapshot.pending_listings', 3),
        );
});

it('counts this supplier\'s own active offers and sums their available stock', function () {
    $supplier = Supplier::factory()->create();
    $stranger = Supplier::factory()->create();

    supplierTestOffer($supplier); // stock quantity 10
    supplierTestOffer($supplier); // stock quantity 10
    supplierTestOffer($stranger); // must not count

    $this->actingAs($supplier, 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('snapshot.active_offers', 2)
            ->where('snapshot.stock_available', 20),
        );
});

it('shows zeroed payable totals and a zeroed wallet when there is nothing yet', function () {
    $supplier = Supplier::factory()->create();

    $this->actingAs($supplier, 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('snapshot.payables.pending.amount', '0.00')
            ->where('snapshot.payables.eligible.amount', '0.00')
            ->where('snapshot.payables.settled.amount', '0.00')
            ->where('snapshot.wallet', null),
        );
});

it('shows the available, reserved and recovery wallet balances, not just one figure', function () {
    $supplier = Supplier::factory()->create();
    $wallet = app(OpenSupplierWallet::class)->handle($supplier, Currency::BDT);
    app(SupplierWalletService::class)->credit(
        $wallet,
        Money::fromDecimal('5000.00', Currency::BDT),
        new SupplierPostingContext(source: 'payable_settlement', description: 'Fixture'),
    );

    $this->actingAs($supplier, 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('snapshot.wallet.total.amount', '5000.00')
            ->where('snapshot.wallet.available.amount', '5000.00')
            ->where('snapshot.wallet.reserved.amount', '0.00')
            ->where('snapshot.wallet.recovery.amount', '0.00'),
        );
});

/**
 * One order line given to a Vendor at ৳100 a unit, as the books hold it.
 *
 * @param  array<string, mixed>  $overrides
 */
function supplierDashboardClaim(Supplier $supplier, int $quantity, string $at, array $overrides = [], ?Order $order = null): SupplierPayable
{
    $offer = supplierTestOffer($supplier);
    $price = supplierTestOfferPriceVersion($offer);
    $order ??= Order::factory()->create(['placed_at' => CarbonImmutable::parse($at)]);
    $rate = $offer->supplier_rate;

    $line = DB::table('order_items')->insertGetId([
        'public_id' => (string) str()->ulid(), 'order_id' => $order->id,
        'line_number' => 1 + DB::table('order_items')->where('order_id', $order->id)->count(),
        'product_id' => $offer->product_id, 'product_variant_id' => $offer->product_variant_id,
        'sku' => 'SKU-'.str()->random(6), 'product_name' => 'Lamp', 'quantity' => $quantity, 'currency_code' => 'BDT',
        'unit_price' => '150.00', 'line_subtotal' => bcmul('150.00', (string) $quantity, 2), 'line_total' => bcmul('150.00', (string) $quantity, 2),
        'supplier_id' => $supplier->id, 'supplier_offer_id' => $offer->id, 'supplier_offer_price_change_id' => $price->id,
        'supplier_rate' => $rate->toDecimal(), 'platform_rate' => $offer->platform_rate->toDecimal(),
        'platform_margin' => $offer->platform_rate->minus($rate)->toDecimal(), 'supplier_currency_code' => 'BDT',
        'supplier_allocated_quantity' => $quantity, 'supplier_allocated_at' => CarbonImmutable::parse($at), 'created_at' => CarbonImmutable::parse($at),
    ]);

    return SupplierPayable::create([
        'supplier_id' => $supplier->id, 'order_id' => $order->id, 'order_item_id' => $line,
        'supplier_offer_id' => $offer->id, 'supplier_offer_price_change_id' => $price->id,
        'quantity' => $quantity, 'supplier_rate' => $rate, 'gross_amount' => $rate->multipliedBy($quantity), 'currency_code' => 'BDT',
        'status' => 'pending', 'triggering_event' => 'order_placed', 'idempotency_key' => (string) str()->uuid(),
        'created_at' => CarbonImmutable::parse($at),
        ...$overrides,
    ]);
}

it('shows a vendor their own sales, orders and earnings, never a stranger\'s or a cancelled line', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
    $supplier = Supplier::factory()->create();

    $moved = supplierDashboardClaim($supplier, 2, '2026-12-14 10:00');
    $rate = $moved->supplier_rate;
    // A second line of the same order is one order still.
    supplierDashboardClaim($supplier, 1, '2026-12-14 10:00', order: $moved->order);
    $delivered = CarbonImmutable::parse('2026-12-15 09:00');
    supplierDashboardClaim($supplier, 3, '2026-12-15 08:00', ['status' => 'eligible', 'delivered_at' => $delivered, 'payment_settled_at' => $delivered, 'eligible_at' => $delivered]);
    supplierDashboardClaim($supplier, 9, '2026-12-15 08:00', ['status' => 'cancelled', 'cancelled_at' => $delivered]);
    supplierDashboardClaim(Supplier::factory()->create(), 7, '2026-12-15 08:00');

    $this->actingAs($supplier, 'supplier')
        ->get(route('supplier.dashboard', ['period' => 'last_7_days']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('performance')
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('performance.measures.0.key', 'sales')
                ->where('performance.measures.0.metric.value.amount', $rate->multipliedBy(6)->toDecimal())
                ->where('performance.measures.1.metric.value.amount', $rate->multipliedBy(3)->toDecimal())
                ->where('performance.measures.2.metric.value.amount', $rate->multipliedBy(3)->toDecimal())
                ->where('performance.measures.3.metric.value', 2)
                ->where('performance.measures.4.metric.value', 6)
                ->where('today.sales.value.amount', $rate->multipliedBy(3)->toDecimal())
                ->where('today.orders.value', 1)
                ->where('today.ready.count', 1)
                ->where('payouts.stages.0.count', 2)
                ->has('lists.recent_orders', 4)
                ->where('lists.best_sellers.0.quantity', 3)
                // Banij's own rate and margin, and who bought, are never sent.
                ->missing('lists.recent_orders.0.platform_rate')
                ->missing('lists.recent_orders.0.customer')));
});

it('sends none of the figures to a vendor who is not open for business yet', function () {
    $this->actingAs(Supplier::factory()->draft()->create(), 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('filters')
            ->missing('attention')
            ->missing('performance'));
});

it('tells a vendor what needs them, and nothing when nothing does', function () {
    $supplier = Supplier::factory()->create();

    $this->actingAs($supplier, 'supplier')->get(route('supplier.dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('attention', []));

    supplierTestListing($supplier, status: ListingStatus::CorrectionRequired);
    $offer = supplierTestOffer($supplier);
    DB::table('supplier_offer_stock')->where('supplier_offer_id', $offer->id)->update(['quantity' => 0]);

    $this->actingAs($supplier, 'supplier')->get(route('supplier.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('attention', 2)
            ->where('attention.0.key', 'out_of_stock')
            ->where('attention.0.value', 1)
            ->where('attention.1.key', 'corrections'));
});

it('gives the header a vendor\'s own usable balance and nothing else', function () {
    $supplier = Supplier::factory()->create();
    app(SupplierWalletService::class)->credit(
        app(OpenSupplierWallet::class)->handle($supplier, Currency::BDT),
        Money::fromDecimal('1250.50', Currency::BDT),
        new SupplierPostingContext(source: 'payable_settlement', description: 'Fixture'),
    );

    $this->actingAs($supplier, 'supplier')
        ->getJson(route('supplier.wallet.quick-view'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['usable' => ['amount' => '1250.50', 'currency' => 'BDT', 'formatted' => '৳1,250.50']]);

    // No wallet yet reads as nothing in it, and a vendor not open for business is refused.
    $this->actingAs(Supplier::factory()->create(), 'supplier')
        ->getJson(route('supplier.wallet.quick-view'))
        ->assertJsonPath('usable.amount', '0.00');
    expect($this->actingAs(Supplier::factory()->draft()->create(), 'supplier')->getJson(route('supplier.wallet.quick-view'))->status())->not->toBe(200);
});
