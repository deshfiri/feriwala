<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Restriction\Actions\ApplyFeatureRestrictions;
use App\Domain\Restriction\Data\RestrictionRequest;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Enums\RestrictionLength;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Notifications\Supplier\SupplierOfferAvailabilityDecided;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The vendor panel as the owner approved it on 2026-12-26: a product the
 * vendor switched off comes back only when Banij approves it, takes no stock
 * meanwhile; Withdrawals hold the payout methods and the money figures;
 * Addresses search and filter as the Partner's do; the dashboard carries the
 * Partner dashboard's charts and activity with the vendor's own figures.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    $this->offer = supplierTestOffer($this->supplier);
    supplierTestOfferPriceVersion($this->offer);
    $this->staff = testPlatformStaff(PlatformRole::Admin);
    $this->staff->givePermissionTo([
        PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::Edit),
    ]);
});

function vendorPolishAvailability(bool $available, string $note = ''): mixed
{
    return test()->actingAs(test()->supplier, 'supplier')
        ->post(route('supplier.offers.availability', test()->offer->public_id), ['available' => $available ? '1' : '0', 'note' => $note]);
}

function vendorPolishDecide(string $decision, string $reason = ''): mixed
{
    return test()->actingAs(test()->staff)
        ->post(route('admin.supplier-offers.availability.decide', test()->offer->public_id), ['decision' => $decision, 'reason' => $reason]);
}

it('switches a product off at once, but only asks Banij to switch it back on', function () {
    vendorPolishAvailability(false)->assertSessionHasNoErrors();
    expect($this->offer->refresh()->is_available)->toBeFalse();

    vendorPolishAvailability(true, 'Restocked.')->assertSessionHasNoErrors();

    expect($this->offer->refresh()->is_available)->toBeFalse()
        ->and($this->offer->availability_requested_at)->not->toBeNull()
        ->and($this->offer->availability_request_note)->toBe('Restocked.');

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.offers.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('offers.data.0.is_available', false)
            ->whereNot('offers.data.0.availability_requested_at', null));

    $this->actingAs($this->staff)
        ->get(route('admin.supplier-offers.show', $this->offer->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('offer.availability_request_note', 'Restocked.'));
});

it('lets staff approve the request, and tells the vendor', function () {
    Notification::fake();
    vendorPolishAvailability(false);
    vendorPolishAvailability(true);

    vendorPolishDecide('approve')->assertSessionHasNoErrors();

    expect($this->offer->refresh()->is_available)->toBeTrue()
        ->and($this->offer->availability_requested_at)->toBeNull();
    Notification::assertSentTo($this->supplier, SupplierOfferAvailabilityDecided::class);
});

it('lets staff refuse the request with a reason, and keeps the product off', function () {
    Notification::fake();
    vendorPolishAvailability(false);
    vendorPolishAvailability(true);

    vendorPolishDecide('refuse', 'Quality complaints this month.')->assertSessionHasNoErrors();

    expect($this->offer->refresh()->is_available)->toBeFalse()
        ->and($this->offer->availability_requested_at)->toBeNull();
    Notification::assertSentTo($this->supplier, SupplierOfferAvailabilityDecided::class);
});

it('takes no new stock while a product is unavailable', function () {
    vendorPolishAvailability(false);

    $this->actingAs($this->supplier, 'supplier')
        ->post(route('supplier.stock.updates.store', $this->offer->public_id), ['quantity' => 50])
        ->assertSessionHasErrors();

    expect($this->offer->stock->refresh()->quantity)->toBe(10);
});

it('locks the product page\'s stock change while staff restrict stock management (D137)', function () {
    app(ApplyFeatureRestrictions::class)->handle(
        $this->staff,
        $this->supplier,
        [new RestrictionRequest(RestrictedFeature::StockManagement, RestrictionLength::Days7)],
        'Internal reason the vendor never sees',
    );
    app(FeatureRestrictions::class)->forget();

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.offers.show', $this->offer->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->component('supplier/offers/show')
            ->where('supplierAccount.restrictions.0.feature', 'stock_management'));

    $this->actingAs($this->supplier, 'supplier')
        ->post(route('supplier.stock.updates.store', $this->offer->public_id), ['quantity' => 5])
        ->assertForbidden();
});

it('refuses a decision from staff who may not edit vendor products', function () {
    vendorPolishAvailability(false);
    vendorPolishAvailability(true);
    $viewer = testPlatformStaff(PlatformRole::Admin);
    $viewer->syncRoles([]);
    $viewer->syncPermissions([PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View)]);

    $this->actingAs($viewer)
        ->post(route('admin.supplier-offers.availability.decide', $this->offer->public_id), ['decision' => 'approve'])
        ->assertForbidden();

    expect($this->offer->refresh()->is_available)->toBeFalse();
});

it('shows withdrawals with the payout methods and the money figures, as the Partner panel does', function () {
    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.withdrawals.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('supplier/withdrawals/index')
            ->has('payout.methods')
            ->has('payout.types')
            ->where('figures.withdrawable.amount', '0.00')
            ->where('figures.in_progress.amount', '0.00')
            ->where('figures.paid.amount', '0.00'));
});

it('searches and filters the vendor\'s addresses as the Partner panel does', function () {
    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.addresses.index', ['search' => 'Gulshan', 'type' => 'nonsense']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.search', 'Gulshan')
            ->where('filters.type', null)
            ->has('addresses', 0));
});

it('gives the dashboard the Partner dashboard\'s charts and activity, from the vendor\'s own figures', function () {
    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.dashboard', ['period' => 'last_7_days']))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('charts')
            ->loadDeferredProps(['charts', 'lists'], fn (Assert $loaded) => $loaded
                ->has('charts.trend.series', 2)
                ->has('charts.orders.slices', 5)
                ->where('charts.orders.total', 0)
                ->has('lists.best_sellers')
                ->has('lists.recent_orders')
                ->has('lists.transactions')));
});
