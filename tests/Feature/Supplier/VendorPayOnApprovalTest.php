<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\RestoreReturnedStock;
use App\Domain\Order\Data\ReturnedLine;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\ReturnDisposition;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\OrderReturnItem;
use App\Domain\Supplier\Actions\ApplyDeliverySuccessFee;
use App\Domain\Supplier\Actions\EvaluateSupplierPayableEligibility;
use App\Domain\Supplier\Actions\PaySupplierForApprovedGoods;
use App\Domain\Supplier\Actions\SettleSupplierPayable;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableEarningRule;
use App\Domain\Supplier\Enums\PayableReversalKind;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierLedgerEntryType;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\DeliverySuccessFee;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierGoodsReceipt;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPayableReversal;
use App\Domain\Supplier\Models\SupplierWallet;
use App\Models\User;
use App\Notifications\Supplier\SupplierPayableReversalSettled;
use App\Notifications\Supplier\SupplierPayableSettled;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * A vendor earns when Banij approves the goods it received (D131, release 3):
 * the agreed rate times the approved units, paid into its wallet at once.
 * Customer delivery, customer payment and customer returns no longer decide
 * it; only staff claiming units back does. Payables made before the release
 * keep the old rule.
 */

/** A line of 4 at ৳1,000 given by staff to a vendor, taken to Banij's check. */
function vendorPayCollected(Supplier $supplier, User $staff): SupplierFulfilmentCommitment
{
    $offer = supplierTestOffer($supplier);
    supplierTestOfferPriceVersion($offer);

    $order = Order::factory()->create();
    $line = OrderItem::create([
        'order_id' => $order->id,
        'line_number' => 1,
        'product_id' => $offer->product_id,
        'product_variant_id' => $offer->product_variant_id,
        'sku' => $offer->product->sku,
        'product_name' => $offer->product->name,
        'quantity' => 4,
        'currency_code' => 'BDT',
        'unit_price' => Money::fromDecimal('1300.00', Currency::BDT),
        'line_subtotal' => Money::fromDecimal('5200.00', Currency::BDT),
        'line_total' => Money::fromDecimal('5200.00', Currency::BDT),
        'created_at' => now(),
    ]);

    app(AllocateOrderLineSource::class)->handle($line, AllocationSourceType::SupplierOffer, $offer->public_id, $staff, 'From the vendor.');

    $commitment = SupplierFulfilmentCommitment::query()->where('order_item_id', $line->id)->sole();

    foreach (['confirm', 'mark_ready', 'confirm_handover'] as $action) {
        test()->actingAs($supplier, 'supplier')
            ->post(route('supplier.fulfilment.advance', $commitment->public_id), ['action' => $action])
            ->assertSessionHasNoErrors();
    }

    vendorPayStaffPost($commitment, $staff, 'admin.orders.lines.fulfilment-commitments.advance', ['action' => 'collect'])->assertSessionHasNoErrors();

    return $commitment->refresh();
}

function vendorPayStaffPost(SupplierFulfilmentCommitment $commitment, User $staff, string $route, array $data = []): mixed
{
    return test()->actingAs($staff)->post(route($route, [
        $commitment->orderItem->order->public_id, $commitment->orderItem->public_id, $commitment->public_id,
    ]), $data);
}

function vendorPayCheck(int $received, int $approved, string $condition = 'good'): SupplierPayable
{
    vendorPayStaffPost(test()->commitment, test()->staff, 'admin.orders.lines.fulfilment-commitments.check', [
        'received' => $received, 'approved' => $approved, 'condition' => $condition,
    ])->assertSessionHasNoErrors();

    return test()->commitment->refresh()->allocation->payable->refresh();
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::Admin);
    $this->staff->givePermissionTo([
        PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::Approve),
    ]);
    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    $this->commitment = vendorPayCollected($this->supplier, $this->staff);
});

it('pays the vendor for every approved unit, into its wallet at once, and completes the order', function () {
    Notification::fake();

    $payable = vendorPayCheck(4, 4);
    $wallet = SupplierWallet::query()->where('supplier_id', $this->supplier->id)->sole();
    $entry = SupplierLedgerEntry::query()->where('supplier_payable_id', $payable->id)->sole();

    expect($payable->earning_rule)->toBe(PayableEarningRule::GoodsApproval)
        ->and($payable->status)->toBe(PayableStatus::Settled)
        ->and($payable->supplier_goods_receipt_id)->toBe(SupplierGoodsReceipt::query()->sole()->id)
        ->and($payable->netAmount()->toDecimal())->toBe('4000.00')
        ->and($entry->type)->toBe(SupplierLedgerEntryType::SettlementCredit)
        ->and($entry->reference)->toBe($payable->settlement_reference)
        ->and($wallet->total->toDecimal())->toBe('4000.00')
        ->and($wallet->availableForWithdrawal()->toDecimal())->toBe('4000.00')
        ->and($this->commitment->refresh()->status)->toBe(FulfilmentCommitmentStatus::Completed)
        ->and($this->commitment->completed_at)->not->toBeNull();

    Notification::assertSentTo($this->supplier, SupplierPayableSettled::class);

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.wallet.show'))
        ->assertInertia(fn ($page) => $page
            ->where('payable_totals.settled.amount', '4000.00')
            ->where('payable_totals.earned.amount', '4000.00')
            ->where('payable_totals.withdrawn.amount', '0.00'));
});

it('pays only for the units Banij approves, taking the rest off without moving money', function () {
    $payable = vendorPayCheck(3, 2, 'mixed');
    $reversal = SupplierPayableReversal::query()->sole();

    expect($payable->status)->toBe(PayableStatus::Settled)
        ->and($payable->approvedQuantity())->toBe(2)
        ->and($payable->netAmount()->toDecimal())->toBe('2000.00')
        ->and($reversal->kind)->toBe(PayableReversalKind::NotApproved)
        ->and($reversal->quantity)->toBe(2)
        ->and($reversal->settlement_reversal_reference)->toBeNull()
        ->and(SupplierWallet::query()->where('supplier_id', $this->supplier->id)->sole()->total->toDecimal())->toBe('2000.00');

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.payables.show', $payable->public_id))
        ->assertInertia(fn ($page) => $page
            ->where('payable.paid_on_approval', true)
            ->where('payable.approved_quantity', 2)
            ->where('payable.reversals.0.kind', 'not_approved'));

    // Earned the day Banij approved the goods, for the approved units only.
    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.dashboard', ['period' => 'last_7_days']))
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($loaded) => $loaded
            ->where('sales.earnings.value.amount', '2000.00')));
});

it('pays once, whatever is asked twice', function () {
    $payable = vendorPayCheck(4, 4);

    app(SettleSupplierPayable::class)->handle($payable);
    app(PaySupplierForApprovedGoods::class)->handle($this->commitment->refresh(), SupplierGoodsReceipt::query()->sole());

    expect(SupplierLedgerEntry::query()->where('supplier_payable_id', $payable->id)->count())->toBe(1)
        ->and(SupplierWallet::query()->where('supplier_id', $this->supplier->id)->sole()->total->toDecimal())->toBe('4000.00');
});

it('is not earned by the customer\'s delivery or payment, and charges no Delivery Success Fee', function () {
    $payable = $this->commitment->allocation->payable;

    app(EvaluateSupplierPayableEligibility::class)->markDelivered($payable);
    app(EvaluateSupplierPayableEligibility::class)->markPaymentSettled($payable);

    expect($payable->refresh()->status)->toBe(PayableStatus::Pending)
        ->and($payable->eligible_at)->toBeNull();

    expect(app(ApplyDeliverySuccessFee::class)->handle($payable))->toBeNull()
        ->and(DeliverySuccessFee::query()->count())->toBe(0);
});

it('keeps the vendor\'s pay when a customer returns the goods, which come back into Banij\'s warehouse', function () {
    $payable = vendorPayCheck(4, 4);
    $line = $this->commitment->orderItem;
    $warehouse = Warehouse::query()->first() ?? Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);

    $case = OrderReturn::create([
        'order_id' => $line->order_id,
        'business_account_id' => $line->order->business_account_id,
        'source' => 'staff',
        'status' => 'under_inspection',
        'reason' => 'damaged',
        'requested_at' => now(),
        'received_at' => now(),
    ]);
    $item = OrderReturnItem::create(['order_return_id' => $case->id, 'order_item_id' => $line->id, 'quantity' => 1, 'approved_quantity' => 1]);

    DB::transaction(fn () => app(RestoreReturnedStock::class)->handle($item, new ReturnedLine($item->public_id, 1, ReturnDisposition::Damaged), $warehouse, $this->staff));

    $stock = StockItem::query()->where('warehouse_id', $warehouse->id)->where('product_id', $line->product_id)->sole();

    expect($item->refresh()->stock_movement_id)->not->toBeNull()
        ->and($item->supplier_stock_movement_id)->toBeNull()
        ->and($stock->damaged)->toBe(1)
        ->and($this->commitment->offer->stock->refresh()->returned_quantity + $this->commitment->offer->stock->damaged_quantity)->toBe(0)
        ->and(SupplierPayableReversal::query()->count())->toBe(0)
        ->and($payable->refresh()->status)->toBe(PayableStatus::Settled)
        ->and(SupplierWallet::query()->where('supplier_id', $this->supplier->id)->sole()->total->toDecimal())->toBe('4000.00');
});

it('lets staff claim units back from a paid vendor, out of its wallet, with a reason', function () {
    Notification::fake();
    $payable = vendorPayCheck(4, 4);
    $claim = fn (array $data) => $this->actingAs($this->staff)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.supplier-payables.claim', $payable->public_id), $data);

    $this->actingAs($this->staff)
        ->get(route('admin.supplier-payables.show', $payable->public_id))
        ->assertInertia(fn ($page) => $page
            ->where('payable.paid_on_approval', true)
            ->where('payable.left_quantity', 4)
            ->where('can.claim', true));

    $claim(['quantity' => 5, 'reason' => 'Faulty.'])->assertSessionHasErrors('quantity');

    $claim(['quantity' => 1, 'reason' => 'One found faulty after the check.', 'request_key' => 'k1'])->assertSessionHasNoErrors();
    $claim(['quantity' => 1, 'reason' => 'One found faulty after the check.', 'request_key' => 'k1'])->assertSessionHasNoErrors();

    $reversal = SupplierPayableReversal::query()->sole();

    expect($reversal->kind)->toBe(PayableReversalKind::VendorClaim)
        ->and($reversal->created_by)->toBe($this->staff->id)
        ->and($reversal->settlement_reversal_reference)->not->toBeNull()
        ->and($payable->refresh()->status)->toBe(PayableStatus::PartiallyReversed)
        ->and(SupplierWallet::query()->where('supplier_id', $this->supplier->id)->sole()->total->toDecimal())->toBe('3000.00');

    Notification::assertSentTo($this->supplier, SupplierPayableReversalSettled::class);
});

it('refuses a claim from staff who may not move vendor money, and on a payable not yet paid', function () {
    $viewer = testPlatformStaff(PlatformRole::Admin);
    $viewer->syncPermissions([PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::View)]);
    $viewer->syncRoles([]);
    $payable = $this->commitment->allocation->payable;

    $this->actingAs($this->staff)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.supplier-payables.claim', $payable->public_id), ['quantity' => 1, 'reason' => 'Faulty.'])
        ->assertSessionHasErrors('quantity');

    vendorPayCheck(4, 4);

    $this->actingAs($viewer)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.supplier-payables.claim', $payable->public_id), ['quantity' => 1, 'reason' => 'Faulty.'])
        ->assertForbidden();

    expect(SupplierPayableReversal::query()->count())->toBe(0);
});

it('lets a payable made before the release finish under the old rule', function () {
    $offer = supplierTestOffer(Supplier::factory()->create(['status' => SupplierStatus::Approved]));
    $price = supplierTestOfferPriceVersion($offer);
    $order = Order::factory()->create();
    $rate = $offer->supplier_rate;

    $line = DB::table('order_items')->insertGetId([
        'public_id' => (string) str()->ulid(), 'order_id' => $order->id, 'line_number' => 1,
        'product_id' => $offer->product_id, 'product_variant_id' => $offer->product_variant_id,
        'sku' => 'SKU-OLD', 'product_name' => 'Lamp', 'quantity' => 2, 'currency_code' => 'BDT',
        'unit_price' => '1300.00', 'line_subtotal' => '2600.00', 'line_total' => '2600.00',
        'supplier_id' => $offer->supplier_id, 'supplier_offer_id' => $offer->id, 'supplier_offer_price_change_id' => $price->id,
        'supplier_rate' => $rate->toDecimal(), 'platform_rate' => $offer->platform_rate->toDecimal(),
        'platform_margin' => $offer->platform_rate->minus($rate)->toDecimal(), 'supplier_currency_code' => 'BDT',
        'supplier_allocated_quantity' => 2, 'supplier_allocated_at' => CarbonImmutable::now(), 'created_at' => CarbonImmutable::now(),
    ]);

    $payable = SupplierPayable::create([
        'supplier_id' => $offer->supplier_id, 'order_id' => $order->id, 'order_item_id' => $line,
        'supplier_offer_id' => $offer->id, 'supplier_offer_price_change_id' => $price->id,
        'quantity' => 2, 'supplier_rate' => $rate, 'gross_amount' => $rate->multipliedBy(2), 'currency_code' => 'BDT',
        'status' => 'pending', 'triggering_event' => 'order_placed', 'earning_rule' => 'delivery_and_payment',
        'idempotency_key' => (string) str()->uuid(),
    ]);

    app(EvaluateSupplierPayableEligibility::class)->markDelivered($payable);
    expect($payable->refresh()->status)->toBe(PayableStatus::Pending);

    app(EvaluateSupplierPayableEligibility::class)->markPaymentSettled($payable);
    expect($payable->refresh()->status)->toBe(PayableStatus::Eligible);

    app(SettleSupplierPayable::class)->handle($payable, $this->staff->id);

    expect($payable->refresh()->status)->toBe(PayableStatus::Settled)
        ->and(fn () => DB::table('supplier_payables')->where('id', $payable->id)->update(['earning_rule' => 'goods_approval']))->toThrow(Exception::class);
});
