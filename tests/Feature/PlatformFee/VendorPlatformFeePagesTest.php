<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Queries\BanijRevenueMetrics;
use App\Domain\Reporting\Queries\PlatformPanels;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * Where the Platform fee on a vendor's payable is shown (D140): the vendor's own
 * pages and app, the staff pages, the purchase invoice, the notices and the two
 * dashboards. Every one of them says the same figures, and none shows a fee line
 * where there is no fee.
 *
 * At 1.5%, 3 of 4 units approved at ৳1,000: ৳3,000 of goods, ৳45 of fee, ৳2,955
 * for the vendor.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = vendorPayStaff();
    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    $this->commitment = vendorPayCollected($this->supplier, $this->staff);
    $this->payable = $this->commitment->allocation->payable;
});

function vendorFeePageAs(string $who, string $route, mixed ...$parameters): Assert
{
    $response = $who === 'vendor'
        ? test()->actingAs(test()->supplier, 'supplier')->get(route($route, $parameters))
        : test()->actingAs(test()->staff)->get(route($route, $parameters));

    return Assert::fromTestResponse($response->assertOk());
}

describe('on the payable', function () {
    it('shows the vendor and staff each step from the units asked for to what the vendor gets', function (string $who, string $route) {
        vendorFeeRate('1.5');
        vendorPayCheck(4, 3, 'mixed');

        vendorFeePageAs($who, $route, $this->payable->public_id)
            ->where('payable.breakdown.state', 'paid')
            ->where('payable.breakdown.goods.amount', '4000.00')
            ->has('payable.breakdown.taken_off', 1)
            ->where('payable.breakdown.taken_off.0.label', 'Not approved by Banij')
            ->where('payable.breakdown.taken_off.0.quantity', 1)
            ->where('payable.breakdown.taken_off.0.amount.amount', '1000.00')
            ->where('payable.breakdown.platform_fee.percent', '1.5')
            ->where('payable.breakdown.platform_fee.base.amount', '3000.00')
            ->where('payable.breakdown.platform_fee.amount.amount', '45.00')
            ->where('payable.breakdown.net.amount', '2955.00')
            ->where('payable.net_amount.amount', '2955.00');
    })->with([
        'the vendor' => ['vendor', 'supplier.payables.show'],
        'staff' => ['staff', 'admin.supplier-payables.show'],
    ]);

    it('shows the rate in force while it waits, and the same total in the lists', function (string $who, string $list, string $show) {
        vendorFeeRate('1.5');

        vendorFeePageAs($who, $show, $this->payable->public_id)
            ->where('payable.breakdown.state', 'waiting')
            ->where('payable.breakdown.taken_off', [])
            ->where('payable.breakdown.platform_fee.amount.amount', '60.00')
            ->where('payable.breakdown.net.amount', '3940.00');

        vendorFeePageAs($who, $list)
            ->where('payables.data.0.id', $this->payable->public_id)
            ->where('payables.data.0.gross_amount.amount', '4000.00')
            ->where('payables.data.0.net_amount.amount', '3940.00');
    })->with([
        'the vendor' => ['vendor', 'supplier.payables.index', 'supplier.payables.show'],
        'staff' => ['staff', 'admin.supplier-payables.index', 'admin.supplier-payables.show'],
    ]);

    it('has no fee line while there is no fee', function () {
        vendorPayCheck(4, 4);

        vendorFeePageAs('vendor', 'supplier.payables.show', $this->payable->public_id)
            ->where('payable.breakdown.platform_fee', null)
            ->where('payable.breakdown.net.amount', '4000.00');

        vendorFeePageAs('vendor', 'supplier.fulfilment.show', $this->commitment->public_id)
            ->where('commitment.platform_fee', null)
            ->where('commitment.total.amount', '4000.00');
    });
});

it('shows the vendor the fee on the order it is for, before and after Banij pays', function () {
    vendorFeeRate('1.5');

    vendorFeePageAs('vendor', 'supplier.fulfilment.show', $this->commitment->public_id)
        ->where('commitment.total.amount', '4000.00')
        ->where('commitment.platform_fee.state', 'waiting')
        ->where('commitment.platform_fee.percent', '1.5')
        ->where('commitment.platform_fee.taken_off', [])
        ->where('commitment.platform_fee.amount.amount', '60.00')
        ->where('commitment.platform_fee.net.amount', '3940.00');

    vendorPayCheck(4, 3, 'mixed');

    // ৳4,000 less the unit not approved is ৳3,000, less ৳45 of fee is ৳2,955.
    vendorFeePageAs('vendor', 'supplier.fulfilment.show', $this->commitment->public_id)
        ->where('commitment.total.amount', '4000.00')
        ->where('commitment.platform_fee.state', 'paid')
        ->has('commitment.platform_fee.taken_off', 1)
        ->where('commitment.platform_fee.taken_off.0.label', 'Not approved by Banij')
        ->where('commitment.platform_fee.taken_off.0.quantity', 1)
        ->where('commitment.platform_fee.taken_off.0.amount.amount', '1000.00')
        ->where('commitment.platform_fee.amount.amount', '45.00')
        ->where('commitment.platform_fee.net.amount', '2955.00');

    vendorFeePageAs('vendor', 'supplier.allocations.show', $this->commitment->orderItem->public_id)
        ->where('allocation.payable.net_amount.amount', '2955.00')
        ->where('allocation.payable.paid_on_approval', true)
        ->where('allocation.payable.approved_quantity', 3);

    vendorFeePageAs('vendor', 'supplier.allocations.index')
        ->where('allocations.data.0.payable.net_amount.amount', '2955.00');
});

it('shows staff the fee beside what the vendor gets, on the customer\'s order', function () {
    vendorFeeRate('1.5');
    vendorPayCheck(4, 3, 'mixed');

    vendorFeePageAs('staff', 'admin.orders.show', $this->commitment->orderItem->order->public_id)
        ->where('order.lines.0.allocations.0.payable.gross_amount.amount', '4000.00')
        ->where('order.lines.0.allocations.0.payable.reversed_amount.amount', '1000.00')
        ->where('order.lines.0.allocations.0.payable.platform_fee.amount', '45.00')
        ->where('order.lines.0.allocations.0.payable.net_amount.amount', '2955.00');
});

it('counts what the vendor earned after the fee, and names the fee in the wallet', function () {
    vendorFeeRate('1.5');
    vendorFeeClaim(vendorPayCheck(4, 4), 1);

    vendorFeePageAs('vendor', 'supplier.wallet.show')
        ->where('wallet.available.amount', '2955.00')
        ->where('payable_totals.settled.amount', '2955.00')
        ->where('payable_totals.earned.amount', '3940.00')
        ->where('payable_totals.platform_fees.amount', '45.00');

    vendorFeePageAs('vendor', 'supplier.wallet.transactions')
        ->has('entries.data', 4)
        ->where('entries.data.1.type_label', 'Platform fee given back')
        ->where('entries.data.2.type_label', 'Platform fee');
});

it('writes the fee on the purchase invoice, as it was when Banij paid', function () {
    vendorFeeRate('1.5');
    vendorFeeClaim(vendorPayCheck(4, 4), 1);
    $invoice = SupplierPurchaseInvoice::query()->sole();

    expect($invoice->total->toDecimal())->toBe('4000.00');

    vendorFeePageAs('vendor', 'supplier.purchase-invoices.show', $invoice->public_id)
        ->where('document.grand_total', '4,000.00')
        ->where('document.totals', [
            ['label' => 'Total', 'value' => '4,000.00', 'grand' => true],
            ['label' => 'Platform fee (1.5%)', 'value' => '−60.00', 'grand' => false],
            ['label' => 'Paid to the vendor\'s Banij wallet', 'value' => '3,940.00', 'grand' => false],
        ]);

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.purchase-invoices.print', $invoice->public_id))
        ->assertOk()
        ->assertSee('Platform fee (1.5%)')
        ->assertSee('−60.00');
});

it('leaves an invoice with no fee as it was', function () {
    vendorPayCheck(4, 4);

    vendorFeePageAs('vendor', 'supplier.purchase-invoices.show', SupplierPurchaseInvoice::query()->sole()->public_id)
        ->has('document.totals', 2)
        ->where('document.totals.1.value', '4,000.00');
});

it('answers the app with the fee, what is paid and what is still to come', function () {
    vendorFeeRate('1.5');
    Sanctum::actingAs($this->supplier);

    $this->getJson(route('mobile.v1.supplier.payables.index'))
        ->assertOk()
        ->assertJsonPath('data.0.gross_amount.amount', '4000.00')
        ->assertJsonPath('data.0.net_amount.amount', '3940.00')
        ->assertJsonPath('data.0.platform_fee.percent', '1.5')
        ->assertJsonPath('data.0.platform_fee.base.amount', '4000.00')
        ->assertJsonPath('data.0.platform_fee.amount.amount', '60.00')
        ->assertJsonPath('data.0.settled_amount.amount', '0.00')
        ->assertJsonPath('data.0.outstanding_amount.amount', '3940.00');

    vendorPayCheck(4, 3, 'mixed');
    Sanctum::actingAs($this->supplier);

    $this->getJson(route('mobile.v1.supplier.payables.show', $this->payable->public_id))
        ->assertOk()
        ->assertJsonPath('data.net_amount.amount', '2955.00')
        ->assertJsonPath('data.platform_fee.amount.amount', '45.00')
        ->assertJsonPath('data.settled_amount.amount', '2955.00')
        ->assertJsonPath('data.outstanding_amount.amount', '0.00');

    $this->getJson(route('mobile.v1.supplier.fulfilment.show', $this->commitment->public_id))
        ->assertOk()
        ->assertJsonPath('data.platform_fee.amount.amount', '45.00')
        ->assertJsonPath('data.net_amount.amount', '2955.00');

    $this->getJson(route('mobile.v1.supplier.allocations.index'))
        ->assertOk()
        ->assertJsonPath('data.0.payable.net_amount.amount', '2955.00')
        ->assertJsonPath('data.0.payable.platform_fee.amount.amount', '45.00');

    $this->getJson(route('mobile.v1.supplier.wallet.show'))
        ->assertOk()
        ->assertJsonPath('payable_totals.earned.amount', '2955.00')
        ->assertJsonPath('payable_totals.platform_fees.amount', '45.00');
});

it('answers the app with no fee where there is none', function () {
    vendorPayCheck(4, 4);
    Sanctum::actingAs($this->supplier);

    $this->getJson(route('mobile.v1.supplier.payables.show', $this->payable->public_id))
        ->assertOk()
        ->assertJsonPath('data.platform_fee', null)
        ->assertJsonPath('data.net_amount.amount', '4000.00');
});

it('tells the vendor what reached the wallet, in both languages', function () {
    vendorFeeRate('1.5');
    vendorFeeClaim(vendorPayCheck(4, 4), 1);

    vendorFeePageAs('vendor', 'supplier.notifications.index')
        ->where('notifications', fn (Collection $notices) => $notices->firstWhere('title', 'You were paid')['description'] === '৳3,940.00 is in your wallet for goods you supplied.'
            && $notices->contains('title', 'Units came off a payable you were paid for'));

    $this->supplier->forceFill(['locale' => 'bn'])->save();
    Sanctum::actingAs($this->supplier->refresh());

    $answer = $this->withHeader('Accept-Language', 'bn')->getJson(route('mobile.v1.supplier.notifications.index'))->assertOk();
    $paid = collect($answer->json('data'))->firstWhere('title', 'আপনাকে টাকা দেওয়া হয়েছে');

    expect($paid['description'])->toBe('আপনার সরবরাহ করা পণ্যের জন্য ৳3,940.00 আপনার ওয়ালেটে জমা হয়েছে।');
});

describe('on the dashboards', function () {
    /** One piece of Banij's revenue, in the last 7 days. */
    function vendorFeeRevenue(array $query = [], string $piece = 'platform_fees'): string
    {
        $summary = app(BanijRevenueMetrics::class)->summary(DashboardFilters::fromRequest(Request::create('/admin/dashboard', 'GET', ['period' => 'last_7_days', ...$query])));

        return collect($summary['pieces'])->firstWhere('key', $piece)['value']['amount'];
    }

    it('counts the fee as Banij\'s own, less what was given back, and out of the vendor\'s earnings', function () {
        vendorFeeRate('1.5');
        vendorFeeClaim(vendorPayCheck(4, 4), 1);
        $partner = $this->commitment->orderItem->order->businessAccount;

        expect(vendorFeeRevenue())->toBe('45.00')
            ->and(vendorFeeRevenue(['partner' => $partner->public_id]))->toBe('45.00')
            ->and(vendorFeeRevenue(['partner' => testBusinessAccount()->public_id]))->toBe('0.00');

        vendorFeePageAs('vendor', 'supplier.dashboard', period: 'last_7_days')
            ->loadDeferredProps(fn (Assert $loaded) => $loaded->where('sales.earnings.value.amount', '2955.00'));
    });

    it('tells staff what is still owed to vendors and what was paid, after the fee and what came off', function () {
        vendorFeeRate('1.5');
        $panel = fn (): array => app(PlatformPanels::class)->suppliers(DashboardFilters::fromRequest(Request::create('/admin/dashboard', 'GET', ['period' => 'last_7_days'])));

        expect($panel()['payables_open']['value']['amount'])->toBe('3940.00')
            ->and($panel()['payables_settled']['value']['amount'])->toBe('0.00');

        // One unit not approved, then one claimed back.
        vendorFeeClaim(vendorPayCheck(4, 3, 'mixed'), 1);

        expect($panel()['payables_open']['value']['amount'])->toBe('0.00')
            ->and($panel()['payables_settled']['value']['amount'])->toBe('1970.00');
    });

    it('still counts the COD fees vendors paid before it', function () {
        supplierTestOldEarningRule($this->payable->order_item_id);
        vendorFeeOldCodFee($this->payable->refresh(), '1.00');

        expect(vendorFeeRevenue(piece: 'cod_fees'))->toBe('40.00')
            ->and(vendorFeeRevenue())->toBe('0.00');
    });
});

it('charges it on stock Banij orders for its own warehouse as well, which belongs to no partner', function () {
    vendorFeeRate('1.5');
    $this->staff->givePermissionTo([
        PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::Edit),
    ]);
    $offer = supplierTestOffer($this->supplier);
    supplierTestOfferPriceVersion($offer);

    $this->actingAs($this->staff)->post(route('admin.supplier-stock-orders.store'), [
        'offer' => $offer->public_id,
        'warehouse' => Warehouse::create(['code' => 'CTG', 'name' => 'Chattogram'])->public_id,
        'quantity' => 2,
    ])->assertSessionHasNoErrors();

    $order = SupplierFulfilmentCommitment::query()->whereNull('order_item_id')->sole();

    foreach (['confirm', 'mark_ready', 'confirm_handover'] as $action) {
        $this->actingAs($this->supplier, 'supplier')->post(route('supplier.fulfilment.advance', $order->public_id), ['action' => $action])->assertSessionHasNoErrors();
    }

    $this->actingAs($this->staff)->post(route('admin.supplier-stock-orders.advance', $order->public_id), ['action' => 'collect'])->assertSessionHasNoErrors();
    $this->actingAs($this->staff)->post(route('admin.supplier-stock-orders.check', $order->public_id), ['received' => 2, 'approved' => 2, 'condition' => 'good'])->assertSessionHasNoErrors();

    $payable = SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $order->id)->sole();

    expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +2000.00', 'platform_fee_debit -30.00'])
        ->and(vendorFeeEntries($payable))->toBe(['collected settled 30.00 on 2000.00'])
        ->and(vendorFeeRevenue())->toBe('30.00')
        ->and(vendorFeeRevenue(['partner' => testBusinessAccount()->public_id]))->toBe('0.00');

    vendorFeePageAs('vendor', 'supplier.fulfilment.show', $order->public_id)
        ->where('commitment.platform_fee.net.amount', '1970.00');
});
