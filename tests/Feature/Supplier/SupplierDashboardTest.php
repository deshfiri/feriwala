<?php

use App\Domain\Learning\Enums\LearningAudience;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Learning\Models\LearningCategory;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Order\Models\Order;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Queries\VendorSales;
use App\Domain\Supplier\Actions\OpenSupplierWallet;
use App\Domain\Supplier\Data\SupplierPostingContext;
use App\Domain\Supplier\Enums\ListingStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\SupplierWalletService;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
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

it('shows a vendor their own sales over the period, never a stranger\'s or a cancelled line', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
    $supplier = Supplier::factory()->create();

    $moved = supplierDashboardClaim($supplier, 2, '2026-12-14 10:00');
    $rate = $moved->supplier_rate;
    // A second line of the same order is one order still.
    supplierDashboardClaim($supplier, 1, '2026-12-14 10:00', order: $moved->order);
    $delivered = CarbonImmutable::parse('2026-12-15 09:00');
    supplierDashboardClaim($supplier, 3, '2026-12-15 08:00', ['status' => 'eligible', 'earning_rule' => 'delivery_and_payment', 'delivered_at' => $delivered, 'payment_settled_at' => $delivered, 'eligible_at' => $delivered]);
    supplierDashboardClaim($supplier, 9, '2026-12-15 08:00', ['status' => 'cancelled', 'cancelled_at' => $delivered]);
    supplierDashboardClaim(Supplier::factory()->create(), 7, '2026-12-15 08:00');
    // Before the period: the comparison's, not the period's.
    supplierDashboardClaim($supplier, 4, '2026-12-05 08:00');

    $this->actingAs($supplier, 'supplier')
        ->get(route('supplier.dashboard', ['period' => 'last_7_days', 'partner' => 'ignored']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.period', 'last_7_days')
            ->where('filters.partner', null)
            ->missing('sales')
            ->loadDeferredProps(fn (Assert $loaded) => $loaded
                ->where('sales.sales.value.amount', $rate->multipliedBy(6)->toDecimal())
                ->where('sales.sales.previous', $rate->multipliedBy(4)->format())
                ->where('sales.orders.value', 2)
                ->where('sales.delivered.value.amount', $rate->multipliedBy(3)->toDecimal())
                ->where('sales.earnings.value.amount', $rate->multipliedBy(3)->toDecimal())));
});

it('greets a vendor by first name and the time of day, open for business or not', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 09:30:00'));

    foreach ([Supplier::factory()->create(['contact_person_name' => 'Rahim Uddin']), Supplier::factory()->draft()->create(['contact_person_name' => 'Rahim Uddin'])] as $supplier) {
        $this->actingAs($supplier, 'supplier')
            ->get(route('supplier.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('greeting.name', 'Rahim')
                ->where('greeting.period', 'morning'));
    }
});

it('sends no sales or period to a vendor who is not open for business yet', function () {
    $this->actingAs(Supplier::factory()->draft()->create(), 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('filters')
            ->missing('sales')
            ->missing('learning'));
});

it('ends an open vendor\'s dashboard with the newest Learning Center videos for vendors (D112)', function () {
    $category = LearningCategory::query()->where('slug', 'getting-started')->firstOrFail();
    $video = fn (string $title, LearningAudience $audience) => LearningVideo::create([
        'learning_category_id' => $category->id, 'title' => $title, 'source' => LearningVideoSource::Youtube,
        'url' => 'https://youtu.be/dQw4w9WgXcQ', 'provider_id' => 'dQw4w9WgXcQ', 'keywords' => [],
        'status' => LearningVideoStatus::Published, 'published_at' => now()->subHour(),
        'show_on_dashboard' => true, 'audience' => $audience,
    ]);
    $forVendors = $video('For vendors', LearningAudience::Vendors);
    $video('For partners', LearningAudience::Partners);

    $this->actingAs(Supplier::factory()->create(), 'supplier')
        ->get(route('supplier.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('learning')
            ->loadDeferredProps('learning', fn (Assert $loaded) => $loaded
                ->where('learning.url', route('supplier.learning.index'))
                ->where('learning.videos', fn ($videos) => collect($videos)->pluck('title')->all() === ['For vendors'])
                ->where('learning.videos.0.url', route('supplier.learning.show', $forVendors->public_id))));
});

it('takes the old COD fee off the vendor\'s chart on the day it was charged, as off their earnings', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 11:00:00'));
    $supplier = Supplier::factory()->create();
    $delivered = CarbonImmutable::parse('2026-12-14 10:00');
    $claim = supplierDashboardClaim($supplier, 3, '2026-12-14 09:00', ['status' => 'eligible', 'earning_rule' => 'delivery_and_payment', 'delivered_at' => $delivered, 'payment_settled_at' => $delivered, 'eligible_at' => $delivered]);
    vendorFeeOldCodFee($claim, '10.00');

    $filters = DashboardFilters::fromRequest(Request::create('/', 'GET', ['period' => 'last_7_days']));
    $sales = app(VendorSales::class);
    $points = collect($sales->trend($supplier, $filters)['series'])->firstWhere('key', 'earned')['points'];

    $left = $claim->gross_amount->minus($claim->gross_amount->percentage('10.00'))->format();
    expect(collect($points)->firstWhere('label', '14 Dec')['formatted'])->toBe($left)
        ->and($sales->kpis($supplier, $filters)['earnings']['value']['formatted'])->toBe($left);
});
