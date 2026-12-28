<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Payout\Actions\SavePayoutMethod;
use App\Domain\Payout\Enums\PayoutMethodType;
use App\Domain\Payout\Enums\PayoutOwnerType;
use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Supplier\Actions\AdvanceSupplierWithdrawalStatus;
use App\Domain\Supplier\Actions\OpenSupplierWallet;
use App\Domain\Supplier\Actions\PaySupplierWithdrawal;
use App\Domain\Supplier\Actions\RequestSupplierWithdrawal;
use App\Domain\Supplier\Data\SupplierPostingContext;
use App\Domain\Supplier\Enums\SupplierLedgerEntryType;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Enums\SupplierWithdrawalStatus;
use App\Domain\Supplier\Models\DeliverySuccessFee;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierWallet;
use App\Domain\Supplier\SupplierWalletService;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;

/*
 * Fixtures for what Banij pays a vendor (D131) and the Platform fee on it (D140).
 *
 * Here rather than in one test file because Pest loads every test into one
 * global namespace: a helper defined in one file and called from another works
 * only while both happen to be loaded.
 *
 * The vehicle is one order line of 4 units at ৳1,000 given to a vendor: ৳4,000
 * when Banij approves them all, ৳60 of it the fee at 1.5%.
 */

/** A line of 4 given by staff to a vendor, at ৳1,000 unless said, taken to Banij's check. */
function vendorPayCollected(Supplier $supplier, User $staff, string $rate = '1000.00'): SupplierFulfilmentCommitment
{
    $offer = supplierTestOffer($supplier, supplierRate: $rate);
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

/** Banij checks the goods; the units it approves are paid at once. `test()->commitment` unless given one. */
function vendorPayCheck(int $received, int $approved, string $condition = 'good', ?SupplierFulfilmentCommitment $commitment = null): SupplierPayable
{
    $commitment ??= test()->commitment;

    vendorPayStaffPost($commitment, test()->staff, 'admin.orders.lines.fulfilment-commitments.check', [
        'received' => $received, 'approved' => $approved, 'condition' => $condition,
    ])->assertSessionHasNoErrors();

    return $commitment->refresh()->allocation->payable->refresh();
}

/** Staff who may see and move what vendors are owed. */
function vendorPayStaff(): User
{
    $staff = testPlatformStaff(PlatformRole::Admin);
    $staff->givePermissionTo([
        PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::View),
        PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::Approve),
    ]);

    return $staff;
}

/** Set the vendor rate, as Admin → Settings → Payments saves it. */
function vendorFeeRate(string $percent, bool $enabled = true): void
{
    app(ChangePlatformFeeRates::class)->handle(test()->staff, [
        PlatformFeeCategory::Vendor->value => ['enabled' => $enabled, 'percent' => $percent],
    ]);
}

/** Staff claim units back off a paid payable; its wallet entries and fee follow. */
function vendorFeeClaim(SupplierPayable $payable, int $quantity, ?string $key = null): void
{
    test()->actingAs(test()->staff)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.supplier-payables.claim', $payable->public_id), array_filter([
            'quantity' => $quantity, 'reason' => 'Found faulty after the check.', 'request_key' => $key,
        ]))
        ->assertSessionHasNoErrors();
}

/** The COD fee a payable on the old rule was charged on delivery, before the Platform fee replaced it. */
function vendorFeeOldCodFee(SupplierPayable $payable, string $percent = '1.00'): DeliverySuccessFee
{
    $fee = $payable->gross_amount->percentage($percent);
    $wallet = app(OpenSupplierWallet::class)->handle($payable->supplier, Currency::BDT);

    $entry = (new class(app(DatabaseManager::class)) extends SupplierWalletService
    {
        public function codFee(SupplierWallet $wallet, Money $amount, SupplierPostingContext $context): SupplierLedgerEntry
        {
            return $this->withLockedWallet($wallet, $context->idempotencyKey, function (SupplierWallet $locked) use ($amount, $context): SupplierLedgerEntry {
                $available = $locked->availableBalance();
                $debit = $amount->lessThanOrEqualTo($available) ? $amount : $available;

                return $this->writeDebit($locked, SupplierLedgerEntryType::DeliverySuccessFeeDebit, $context, $debit, $amount->minus($debit));
            });
        }
    })->codFee($wallet, $fee, new SupplierPostingContext(
        source: 'delivery_success_fee',
        description: "Delivery success fee for payable {$payable->reference}",
        idempotencyKey: 'delivery-success-fee:'.$payable->public_id,
        supplierPayableId: $payable->id,
    ));

    return DeliverySuccessFee::create([
        'order_id' => $payable->order_id,
        'order_item_id' => $payable->order_item_id,
        'supplier_id' => $payable->supplier_id,
        'supplier_payable_id' => $payable->id,
        'base_amount' => $payable->gross_amount,
        'currency_code' => 'BDT',
        'rate_percent' => $percent,
        'fee_amount' => $fee,
        'supplier_ledger_entry_id' => $entry->id,
        'created_at' => now(),
    ]);
}

/** The vendor withdraws `$amount`, and Banij pays it out. */
function vendorFeeWithdraw(Supplier $supplier, string $amount): void
{
    $method = app(SavePayoutMethod::class)->handle(
        ownerType: PayoutOwnerType::Supplier,
        ownerId: $supplier->id,
        type: PayoutMethodType::Bkash,
        label: 'bKash',
        details: ['account_holder_name' => 'Test vendor', 'account_number' => '01711112222'],
    );
    $withdrawal = app(RequestSupplierWithdrawal::class)->handle($supplier, $method, Money::fromDecimal($amount, Currency::BDT), "vendor-fee-test:{$amount}");

    foreach ([SupplierWithdrawalStatus::UnderReview, SupplierWithdrawalStatus::Approved, SupplierWithdrawalStatus::Processing] as $status) {
        $withdrawal = app(AdvanceSupplierWithdrawalStatus::class)->handle($withdrawal, $status, test()->staff->id);
    }

    app(PaySupplierWithdrawal::class)->handle($withdrawal, 'BKASH-1', test()->staff->id);
}

function vendorFeeWallet(Supplier $supplier): SupplierWallet
{
    return SupplierWallet::query()->where('supplier_id', $supplier->id)->sole();
}

/**
 * The vendor's wallet entries, oldest first, as "settlement_credit +4000.00".
 *
 * @return list<string>
 */
function vendorFeeStatement(Supplier $supplier): array
{
    return SupplierLedgerEntry::query()
        ->whereHas('wallet', fn ($wallet) => $wallet->where('supplier_id', $supplier->id))
        ->orderBy('id')
        ->get()
        ->map(fn (SupplierLedgerEntry $entry): string => $entry->type->value.' '.($entry->isCredit() ? '+'.$entry->credit->toDecimal() : '-'.$entry->debit->toDecimal()))
        ->values()
        ->all();
}

/**
 * What was taken and given back for a payable, oldest first, as
 * "collected settled 60.00 on 4000.00".
 *
 * @return list<string>
 */
function vendorFeeEntries(SupplierPayable $payable): array
{
    return PlatformFeeEntry::query()
        ->whereHas('platformFee', fn ($fee) => $fee->where('supplier_payable_id', $payable->id))
        ->orderBy('id')
        ->get()
        ->map(fn (PlatformFeeEntry $entry): string => "{$entry->type} {$entry->cause} {$entry->amount->toDecimal()} on {$entry->base_amount->toDecimal()}")
        ->values()
        ->all();
}

/*
 * A purchase its payment put on hold, because stock set aside for it was gone: ten
 * panjabis from Banij's own stock and four scarves checkout gave a vendor at ৳200, so
 * ৳800 to the vendor.
 */

function heldVendorWorld(): void
{
    wholesaleFeeWorld('0');
    test()->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    test()->offer = heldVendorOffer(test()->supplier, test()->scarf, preferred: true);
    test()->cart = wholesaleFeeCart([[test()->panjabi, 10], [test()->scarf, 4]]);
}

function heldVendorOffer(Supplier $supplier, Product $product, bool $preferred = false): SupplierOffer
{
    $offer = supplierTestOffer($supplier, $product, supplierRate: '200.00', platformRate: '260.00', preferred: $preferred);
    supplierTestOfferPriceVersion($offer);

    return $offer;
}

/** The order is placed, and paid when the stock of these products is no longer held for it, all of it unless said: it is put on hold. */
function heldVendorPaid(Product ...$lapsed): Order
{
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();
    $products = $lapsed === [] ? $order->items->pluck('product_id')->all() : array_map(fn (Product $product) => $product->id, $lapsed);

    foreach ($order->items()->whereIn('product_id', $products)->get() as $line) {
        app(StockReservations::class)->release($line->stockReservation, 'Released by hand');
    }

    wholesaleFeeNotify($order->payment, 'val-'.$order->reference);

    return $order->refresh();
}

/** The order is placed and paid, and goes on: its vendor has the four scarves to send. */
function vendorOrderPaid(): Order
{
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();
    wholesaleFeeNotify($order->payment, 'val-'.$order->reference);

    return $order->refresh();
}

/**
 * The vendor takes these steps with its order, from its own page.
 *
 * @param  list<string>  $steps
 */
function vendorOrderSteps(SupplierFulfilmentCommitment $commitment, array $steps): void
{
    foreach ($steps as $action) {
        test()->actingAs($commitment->offer->supplier, 'supplier')
            ->post(route('supplier.fulfilment.advance', $commitment->public_id), ['action' => $action])
            ->assertSessionHasNoErrors();
    }
}

/** The vendor takes its order on as far as handing the goods over, and Banij collects them. The only order unless given one. */
function heldVendorCollected(?SupplierFulfilmentCommitment $commitment = null): SupplierFulfilmentCommitment
{
    $commitment ??= SupplierFulfilmentCommitment::query()->sole();

    vendorOrderSteps($commitment, ['confirm', 'mark_ready', 'confirm_handover']);
    vendorPayStaffPost($commitment, test()->staff, 'admin.orders.lines.fulfilment-commitments.advance', ['action' => 'collect'])->assertSessionHasNoErrors();

    return $commitment->refresh();
}

/** Banij checks the goods it collected, and approves them all unless said. */
function heldVendorCheck(SupplierFulfilmentCommitment $commitment, ?int $approved = null): void
{
    $approved ??= $commitment->quantity;

    vendorPayStaffPost($commitment, test()->staff, 'admin.orders.lines.fulfilment-commitments.check', [
        'received' => $commitment->quantity, 'approved' => $approved, 'condition' => $approved === $commitment->quantity ? 'good' : 'mixed',
    ])->assertSessionHasNoErrors();
}

function heldVendorLine(Product $product): OrderItem
{
    return wholesaleFeeOrder()->items()->where('product_id', $product->id)->sole();
}

/** Staff give a line of the order another source, for all of it unless said, and in place of one they chose before if named. */
function heldVendorPick(Product $product, SupplierOffer|Warehouse $source, ?int $quantity = null, ?OrderItemAllocation $replacing = null): OrderItemAllocation
{
    return app(AllocateOrderLineSource::class)->handle(
        heldVendorLine($product),
        $source instanceof Warehouse ? AllocationSourceType::Warehouse : AllocationSourceType::SupplierOffer,
        $source->public_id, test()->staff, 'It has them ready.', quantity: $quantity, replacingAllocationId: $replacing?->public_id,
    );
}

/** @return array<string, int> what Banij's own warehouse holds of a product, the figures that are not zero */
function heldVendorShelf(Product $product, ?Warehouse $warehouse = null): array
{
    $stock = StockItem::query()->where('product_id', $product->id)->where('warehouse_id', ($warehouse ?? test()->warehouse)->id)->sole();

    return array_filter($stock->buckets());
}

/** @return array<string, int> what the vendor holds of its scarves, the figures that are not zero */
function heldVendorStock(?SupplierOffer $offer = null): array
{
    return array_filter(($offer ?? test()->offer)->stock->refresh()->buckets());
}
