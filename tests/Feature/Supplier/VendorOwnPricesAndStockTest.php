<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Supplier\Actions\DecideOfferAvailabilityRequest;
use App\Domain\Supplier\Enums\StockUpdateStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Exceptions\SupplierAllocationRefused;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierStockMovement;
use App\Domain\Supplier\Models\SupplierStockUpdate;
use App\Domain\Supplier\Queries\ResolvePreferredOffer;
use App\Notifications\Supplier\SupplierPayableSettled;
use App\Support\Money\Currency;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;

/*
 * Vendors set their own supply price, stock and availability, in force at once
 * (D131): no staff approval, Banij's own prices untouched, history kept, a
 * count never undoing units held for Banij's orders, and an unavailable
 * product taking no new order.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    $this->offer = supplierTestOffer($this->supplier, preferred: true);
    supplierTestOfferPriceVersion($this->offer);
});

describe('price', function () {
    it('lets a vendor set its own price at once, keeping Banij\'s price and the history', function () {
        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.offers.rate', $this->offer->public_id), ['rate' => '1150.50', 'note' => 'Cotton went up.'])
            ->assertSessionHasNoErrors();

        $offer = $this->offer->refresh();
        $latest = $offer->priceHistory()->first();

        expect($offer->supplier_rate->toDecimal())->toBe('1150.50')
            ->and($offer->platform_rate->toDecimal())->toBe('1300.00')
            ->and($offer->priceHistory()->count())->toBe(2)
            ->and($latest->changed_by_supplier_id)->toBe($this->supplier->id)
            ->and($latest->changed_by)->toBeNull()
            ->and($latest->reason)->toBe('Cotton went up.')
            ->and(AuditLog::query()->where('action', 'supplier_offer.rates_changed')->where('actor_type', 'supplier')->exists())->toBeTrue();

        $this->actingAs($this->supplier, 'supplier')
            ->get(route('supplier.offers.show', $this->offer->public_id))
            ->assertInertia(fn ($page) => $page->where('offer.rate_history.0.by_vendor', true)->where('offer.rate_history.1.by_vendor', false));
    });

    it('refuses a price of nothing, and another vendor\'s product', function () {
        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.offers.rate', $this->offer->public_id), ['rate' => '0'])
            ->assertSessionHasErrors('rate');

        $this->actingAs(Supplier::factory()->create(['status' => SupplierStatus::Approved]), 'supplier')
            ->post(route('supplier.offers.rate', $this->offer->public_id), ['rate' => '900.00'])
            ->assertNotFound();

        expect($this->offer->refresh()->supplier_rate->toDecimal())->toBe('1000.00');
    });
});

describe('stock', function () {
    it('takes the vendor\'s physical count at once, keeping units held for Banij\'s orders', function () {
        $this->offer->stock->forceFill(['quantity' => 10, 'reserved_quantity' => 3, 'processing_quantity' => 2])->save();
        $pending = SupplierStockUpdate::create(['supplier_offer_id' => $this->offer->id, 'requested_quantity' => 99, 'status' => StockUpdateStatus::Pending]);

        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.stock.updates.store', $this->offer->public_id), ['quantity' => 20, 'note' => 'Counted today.'])
            ->assertSessionHasNoErrors();

        $stock = $this->offer->stock->refresh();
        $movement = SupplierStockMovement::query()->where('supplier_offer_id', $this->offer->id)->latest('id')->first();

        expect($stock->quantity)->toBe(15)
            ->and($stock->reserved_quantity)->toBe(3)
            ->and($stock->processing_quantity)->toBe(2)
            ->and($movement->source)->toBe('supplier_update')
            ->and($movement->actor_type)->toBe('supplier')
            ->and($pending->refresh()->status)->toBe(StockUpdateStatus::Superseded);
    });

    it('refuses a count below the units already held, and changes nothing', function () {
        $this->offer->stock->forceFill(['quantity' => 10, 'reserved_quantity' => 3, 'processing_quantity' => 2])->save();

        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.stock.updates.store', $this->offer->public_id), ['quantity' => 4])
            ->assertSessionHasErrors('quantity');

        expect($this->offer->stock->refresh()->quantity)->toBe(10);
    });
});

describe('availability', function () {
    it('keeps an unavailable product out of new orders until it is available again', function () {
        $resolve = fn () => app(ResolvePreferredOffer::class)->resolve($this->offer->product, null, 1, Currency::BDT);

        expect($resolve())->not->toBeNull();

        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.offers.availability', $this->offer->public_id), ['available' => '0'])
            ->assertSessionHasNoErrors();

        expect($this->offer->refresh()->is_available)->toBeFalse();
        expect($resolve)->toThrow(fn (SupplierAllocationRefused $refused) => expect($refused->reason)->toBe(SupplierAllocationRefused::OFFER_UNAVAILABLE));

        // Switching it back on is Banij's call: the vendor only asks (owner, 2026-12-26).
        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.offers.availability', $this->offer->public_id), ['available' => '1']);

        expect($this->offer->refresh()->is_available)->toBeFalse()
            ->and($this->offer->availability_requested_at)->not->toBeNull();

        app(DecideOfferAvailabilityRequest::class)->handle($this->offer, testPlatformStaff(PlatformRole::Admin), approve: true);

        expect($this->offer->refresh()->is_available)->toBeTrue()
            ->and($resolve())->not->toBeNull();
    });
});

describe('the mobile app', function () {
    it('sets price, stock and availability as the panel does', function () {
        Sanctum::actingAs($this->supplier);

        $this->postJson(route('mobile.v1.supplier.offers.rate', $this->offer->public_id), ['rate' => '980.00'])
            ->assertOk()->assertJsonPath('data.rate_history.0.by_vendor', true);
        $this->postJson(route('mobile.v1.supplier.offers.stock', $this->offer->public_id), ['quantity' => 7])
            ->assertOk()->assertJsonPath('data.available_quantity', 7);
        $this->postJson(route('mobile.v1.supplier.offers.availability', $this->offer->public_id), ['available' => false])
            ->assertOk()->assertJsonPath('data.is_available', false);
    });
});

it('links each vendor notification to the page it is about', function () {
    $this->supplier->notifications()->create([
        'id' => (string) str()->uuid(),
        'type' => SupplierPayableSettled::class,
        'data' => ['event' => 'supplier.payable_settled', 'payable_id' => '01JPAYABLE0000000000000000'],
    ]);

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.notifications.index'))
        ->assertInertia(fn ($page) => $page->where('notifications.0.href', route('supplier.payables.show', '01JPAYABLE0000000000000000')));
});
