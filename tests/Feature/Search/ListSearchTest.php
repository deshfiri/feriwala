<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Payout\Actions\SavePayoutMethod;
use App\Domain\Payout\Enums\PayoutMethodType;
use App\Domain\Payout\Enums\PayoutOwnerType;
use App\Domain\Supplier\Actions\OpenSupplierWallet;
use App\Domain\Supplier\Actions\PlaceSupplierStockOrder;
use App\Domain\Supplier\Actions\RequestSupplierWithdrawal;
use App\Domain\Supplier\Data\SupplierPostingContext;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\LotStatus;
use App\Domain\Supplier\Enums\StockUpdateStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use App\Domain\Supplier\Models\SupplierStockUpdate;
use App\Domain\Supplier\SupplierWalletService;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\WalletService;
use App\Domain\Withdrawal\Actions\RequestAccountWithdrawal;
use App\Domain\Withdrawal\Models\AccountWithdrawal;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;

/*
 * The search box of 23 lists that showed one and ignored what was typed
 * (Project Owner, 2026-12-30). A list is found by what its rows show. A vendor
 * or a partner finds only their own rows, and only by what they are shown.
 * (The 24th, the exchange profit review, is in ExchangeCaseTest.)
 */

beforeEach(function () {
    Notification::fake();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
});

function listSearchTaka(string $amount): Money
{
    return Money::fromDecimal($amount, Currency::BDT);
}

/**
 * A vendor with one row in every vendor list, all of them about `$product`.
 *
 * @return array<string, mixed>
 */
function listSearchVendor(string $name, string $product, string $warehouse, string $account): array
{
    $vendor = Supplier::factory()->create(['business_name' => $name]);
    $offer = supplierTestOffer($vendor, websiteTestProduct(['name' => $product]));
    $price = supplierTestOfferPriceVersion($offer);

    // A customer's order line the vendor fills, and what it is owed for it.
    $order = Order::factory()->create(['placed_at' => now()]);
    $line = OrderItem::create([
        'order_id' => $order->id, 'line_number' => 1, 'product_id' => $offer->product_id,
        'sku' => $offer->product->sku, 'product_name' => $product, 'quantity' => 1, 'currency_code' => 'BDT',
        'unit_price' => listSearchTaka('1300.00'), 'line_subtotal' => listSearchTaka('1300.00'), 'line_total' => listSearchTaka('1300.00'),
        'supplier_id' => $vendor->id, 'supplier_offer_id' => $offer->id, 'supplier_offer_price_change_id' => $price->id,
        'supplier_rate' => listSearchTaka('1000.00'), 'platform_rate' => listSearchTaka('1300.00'), 'platform_margin' => listSearchTaka('300.00'),
        'supplier_currency_code' => 'BDT', 'supplier_allocated_quantity' => 1, 'supplier_allocated_at' => now(), 'created_at' => now(),
    ]);
    $payable = SupplierPayable::create([
        'supplier_id' => $vendor->id, 'order_id' => $order->id, 'order_item_id' => $line->id,
        'supplier_offer_id' => $offer->id, 'supplier_offer_price_change_id' => $price->id,
        'quantity' => 1, 'supplier_rate' => listSearchTaka('1000.00'), 'gross_amount' => listSearchTaka('1000.00'), 'currency_code' => 'BDT',
        'status' => 'pending', 'triggering_event' => 'order_placed', 'idempotency_key' => (string) str()->uuid(),
    ]);
    $commitment = SupplierFulfilmentCommitment::create([
        'order_item_id' => $line->id, 'supplier_offer_id' => $offer->id, 'quantity' => 1,
        'status' => FulfilmentCommitmentStatus::AwaitingConfirmation,
    ]);

    // Stock Banij ordered for its own warehouse, and its purchase invoice.
    $stockOrder = app(PlaceSupplierStockOrder::class)->handle($offer, Warehouse::create(['code' => strtoupper(substr($warehouse, 0, 3)), 'name' => $warehouse]), 2, test()->staff);
    $stockPayable = SupplierPayable::query()->where('supplier_fulfilment_commitment_id', $stockOrder->id)->sole();
    $invoice = SupplierPurchaseInvoice::create([
        'number' => SupplierPurchaseInvoice::nextNumber(now()->toImmutable()), 'supplier_id' => $vendor->id,
        'supplier_payable_id' => $stockPayable->id, 'supplier_fulfilment_commitment_id' => $stockOrder->id,
        'product_name' => $product, 'quantity' => 2, 'unit_rate' => listSearchTaka('1000.00'), 'total' => listSearchTaka('2000.00'),
        'currency_code' => 'BDT', 'settlement_reference' => 'SET-'.$vendor->id, 'issued_at' => now(),
    ]);

    $listing = supplierTestListing($vendor);
    $listing->forceFill(['product_name' => $product])->save();
    $lot = $vendor->lots()->create(['title' => $product.' batch', 'status' => LotStatus::UnderReview, 'submitted_at' => now()]);
    $stockUpdate = SupplierStockUpdate::create(['supplier_offer_id' => $offer->id, 'requested_quantity' => 5, 'status' => StockUpdateStatus::Pending]);

    $wallet = app(OpenSupplierWallet::class)->handle($vendor, Currency::BDT);
    $entry = app(SupplierWalletService::class)->credit($wallet, listSearchTaka('1000.00'), new SupplierPostingContext(
        source: 'payable_settlement', description: "Paid for {$product}", idempotencyKey: 'list-search:'.$vendor->id,
        internalNote: "Checked with {$name} by phone", supplierPayableId: $payable->id,
    ));
    $method = app(SavePayoutMethod::class)->handle(
        ownerType: PayoutOwnerType::Supplier, ownerId: $vendor->id, type: PayoutMethodType::Bkash,
        label: "{$warehouse} shop", details: ['account_holder_name' => 'Test', 'account_number' => $account],
    );
    $withdrawal = app(RequestSupplierWithdrawal::class)->handle($vendor, $method, listSearchTaka('500.00'), 'list-search:withdraw:'.$vendor->id);

    return compact(
        'vendor', 'offer', 'order', 'line', 'payable', 'commitment', 'stockOrder', 'stockPayable', 'invoice',
        'listing', 'lot', 'stockUpdate', 'entry', 'withdrawal',
    ) + ['wallet' => $wallet->refresh()];
}

/**
 * What a list shows for what was typed, by the rows' ids.
 *
 * @param  array<int, mixed>  $parameters
 * @return list<string>
 */
function listSearchRows(string $route, string $rows, string $typed, array $parameters = []): array
{
    return collect(test()->get(route($route, [...$parameters, 'search' => $typed]))->assertOk()->inertiaProps("{$rows}.data"))
        ->pluck('id')->sort()->values()->all();
}

/** @param  list<mixed>  $records */
function listSearchIds(array $records): array
{
    return collect($records)->pluck('public_id')->sort()->values()->all();
}

it('finds staff\'s vendor lists by what their rows show', function () {
    $wanted = listSearchVendor('Akash Traders', 'Jamdani saree', 'Khulna', '01711112222');
    $other = listSearchVendor('Borsha Supplies', 'Steel bottle', 'Rajshahi', '01833334444');
    $this->actingAs($this->staff);
    $compact = fn (string $reference): string => strtolower(str_replace('-', '', $reference));

    $lists = [
        ['admin.supplier-allocations.index', 'allocations', ['line'], [$compact($wanted['order']->reference), 'JAMDANI', 'akash traders']],
        ['admin.supplier-payables.index', 'payables', ['payable'], [$compact($wanted['payable']->reference), $wanted['order']->reference]],
        ['admin.supplier-payables.index', 'payables', ['stockPayable'], [$wanted['stockOrder']->reference]],
        ['admin.supplier-payables.index', 'payables', ['payable', 'stockPayable'], ['Akash']],
        ['admin.supplier-listing-lots.index', 'lots', ['lot'], [$compact($wanted['lot']->reference), 'saree batch', 'akash']],
        ['admin.supplier-listings.index', 'listings', ['listing'], [$compact($wanted['listing']->reference), 'jamdani', 'akash']],
        ['admin.supplier-offers.index', 'offers', ['offer'], [$compact($wanted['offer']->reference), 'jamdani', $wanted['offer']->product->sku, 'akash']],
        ['admin.supplier-purchase-invoices.index', 'invoices', ['invoice'], [$compact($wanted['invoice']->number), 'jamdani', 'akash']],
        ['admin.supplier-stock-orders.index', 'orders', ['stockOrder'], [$compact($wanted['stockOrder']->reference), 'jamdani', 'akash', 'khulna']],
        ['admin.supplier-stock.index', 'updates', ['stockUpdate'], ['jamdani', $wanted['offer']->product->sku, 'akash']],
        ['admin.supplier-wallets.index', 'wallets', ['wallet'], ['akash', $wanted['vendor']->reference]],
        ['admin.supplier-withdrawals.index', 'withdrawals', ['withdrawal'], [$compact($wanted['withdrawal']->reference), 'akash']],
    ];

    foreach ($lists as [$route, $rows, $kinds, $searches]) {
        $found = listSearchIds(array_map(fn (string $kind) => $wanted[$kind], $kinds));

        foreach ($searches as $typed) {
            expect(listSearchRows($route, $rows, $typed))->toBe($found, "{$route} by {$typed}");
        }

        expect(listSearchRows($route, $rows, 'zzqxw 99887766'))->toBe([], "{$route} by nothing it has")
            ->and(listSearchRows($route, $rows, '  '))->toContain(...$found, ...listSearchIds(array_map(fn (string $kind) => $other[$kind], $kinds)));
    }

    // The next page is of the same search.
    expect($this->get(route('admin.supplier-stock.index', ['search' => 'akash']))->inertiaProps('updates.first_page_url'))->toContain('search=akash');
});

it('finds a vendor wallet\'s transactions for staff, their own note included', function () {
    $wanted = listSearchVendor('Akash Traders', 'Jamdani saree', 'Khulna', '01711112222');
    $this->actingAs($this->staff);
    $finds = fn (string $typed): array => listSearchRows('admin.supplier-wallets.show', 'entries', $typed, [$wanted['wallet']->public_id]);
    $credit = listSearchIds([$wanted['entry']]);

    foreach ([$wanted['entry']->reference, 'paid jamdani', 'by phone', $wanted['payable']->reference] as $typed) {
        expect($finds($typed))->toBe($credit, $typed);
    }

    expect($finds($wanted['withdrawal']->reference))->not->toBeEmpty()->not->toContain(...$credit)
        ->and($finds('zzqxw'))->toBe([]);
});

it('finds a vendor\'s own rows by what the vendor is shown, and nothing else', function () {
    $own = listSearchVendor('Akash Traders', 'Jamdani saree', 'Khulna', '01711112222');
    $other = listSearchVendor('Borsha Supplies', 'Steel bottle', 'Rajshahi', '01833334444');
    $this->actingAs($own['vendor'], 'supplier');

    $lists = [
        ['supplier.allocations.index', 'allocations', ['line'], fn (array $of) => [$of['order']->reference, $of['line']->product_name, $of['payable']->reference]],
        ['supplier.fulfilment.index', 'commitments', ['commitment'], fn (array $of) => [$of['commitment']->reference, $of['order']->reference]],
        ['supplier.fulfilment.index', 'commitments', ['commitment', 'stockOrder'], fn (array $of) => [$of['line']->product_name, $of['line']->sku]],
        ['supplier.listing-lots.index', 'lots', ['lot'], fn (array $of) => [$of['lot']->reference, $of['lot']->title]],
        ['supplier.listings.index', 'listings', ['listing'], fn (array $of) => [$of['listing']->reference, $of['listing']->product_name]],
        ['supplier.offers.index', 'offers', ['offer'], fn (array $of) => [$of['offer']->reference, $of['offer']->product->name, $of['offer']->product->sku]],
        ['supplier.payables.index', 'payables', ['payable'], fn (array $of) => [$of['payable']->reference, $of['order']->reference]],
        ['supplier.payables.index', 'payables', ['stockPayable'], fn (array $of) => [$of['stockOrder']->reference]],
        ['supplier.payables.index', 'payables', ['payable', 'stockPayable'], fn (array $of) => [$of['line']->product_name]],
        ['supplier.purchase-invoices.index', 'invoices', ['invoice'], fn (array $of) => [$of['invoice']->number, $of['invoice']->product_name]],
        ['supplier.wallet.transactions', 'entries', ['entry'], fn (array $of) => [$of['entry']->reference, $of['entry']->description, $of['payable']->reference]],
        ['supplier.withdrawals.index', 'withdrawals', ['withdrawal'], fn (array $of) => [$of['withdrawal']->reference, $of['withdrawal']->payout_snapshot['label'], substr($of['withdrawal']->payout_snapshot['masked_number'], -4)]],
    ];

    foreach ($lists as [$route, $rows, $kinds, $typedOf]) {
        foreach ($typedOf($own) as $typed) {
            expect(listSearchRows($route, $rows, $typed))->toBe(listSearchIds(array_map(fn (string $kind) => $own[$kind], $kinds)), "{$route} by {$typed}");
        }

        // Another vendor's numbers and products find nothing, nor does who the customer is.
        foreach ([...$typedOf($other), $own['order']->customer['business_name'], $own['order']->customer['contact_name']] as $typed) {
            expect(listSearchRows($route, $rows, $typed))->toBe([], "{$route} by {$typed}, which is not the vendor's to see");
        }
    }

    // Staff's note on an entry is not shown to the vendor, so it finds nothing.
    expect(listSearchRows('supplier.wallet.transactions', 'entries', 'checked by phone'))->toBe([]);
});

/** @return array{owner: User, withdrawal: AccountWithdrawal, name: string} */
function listSearchPartnerWithdrawal(string $label, string $number): array
{
    $account = testBusinessAccount(AccountStatus::Active);
    $account->forceFill(['name' => "{$label} Stores"])->save();
    $wallet = app(OpenWallet::class)->handle($account);
    app(WalletService::class)->credit($wallet, LedgerTransactionType::SalesCredit, listSearchTaka('1000.00'), new PostingContext(source: 'test', description: 'Sales'));
    $method = app(SavePayoutMethod::class)->handle(
        ownerType: PayoutOwnerType::BusinessAccount, ownerId: $account->id, type: PayoutMethodType::Bkash,
        label: "{$label} bKash", details: ['account_holder_name' => 'Test', 'account_number' => $number],
    );

    return [
        'owner' => $account->owner,
        'withdrawal' => app(RequestAccountWithdrawal::class)->handle($account, $wallet->refresh(), $method, listSearchTaka('500.00'), 'list-search:'.$account->id),
        'name' => $account->name,
    ];
}

it('finds a partner withdrawal for staff by its number or partner, and for the partner only their own', function () {
    $own = listSearchPartnerWithdrawal('Megh', '01711112222');
    $other = listSearchPartnerWithdrawal('Nodi', '01833334444');
    $found = listSearchIds([$own['withdrawal']]);

    $this->actingAs($this->staff);

    foreach ([strtolower(str_replace('-', '', $own['withdrawal']->reference)), 'megh stores'] as $typed) {
        expect(listSearchRows('admin.account-withdrawals.index', 'withdrawals', $typed))->toBe($found, $typed);
    }

    expect(listSearchRows('admin.account-withdrawals.index', 'withdrawals', 'zzqxw'))->toBe([]);

    $this->actingAs($own['owner']);

    foreach ([$own['withdrawal']->reference, 'megh', '2222'] as $typed) {
        expect(listSearchRows('withdrawals.index', 'withdrawals', $typed))->toBe($found, $typed);
    }

    // The whole number is hidden from the page, so it finds nothing either.
    foreach ([$other['withdrawal']->reference, 'nodi', '4444', '01711112222'] as $typed) {
        expect(listSearchRows('withdrawals.index', 'withdrawals', $typed))->toBe([], $typed);
    }
});

it('finds a shipment by its own number, its order, its tracking number or its courier', function () {
    $couriers = CourierProvider::query()->orderBy('id')->limit(2)->get();
    $shipments = $couriers->map(fn (CourierProvider $courier, int $index) => Shipment::create([
        'order_id' => Order::factory()->create()->id, 'courier_provider_id' => $courier->id, 'status' => OrderCourierStatus::Assigned,
        'tracking_number' => ['TRK-700-AB', 'PKG-811-CD'][$index], 'currency_code' => 'BDT', 'delivery_charge' => listSearchTaka('80.00'),
    ]));
    $this->actingAs($this->staff);

    foreach ([$shipments[0]->reference, $shipments[0]->order->reference, 'trk700', $couriers[0]->name] as $typed) {
        expect(listSearchRows('admin.shipments.index', 'shipments', $typed))->toBe(listSearchIds([$shipments[0]]), $typed);
    }

    expect(listSearchRows('admin.shipments.index', 'shipments', 'zzqxw'))->toBe([]);
});
