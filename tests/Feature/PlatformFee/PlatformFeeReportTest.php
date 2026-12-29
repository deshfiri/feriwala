<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Catalog\Models\Category;
use App\Domain\Order\Actions\AmendOrder;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\FollowPlatformFeeRate;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Queries\BanijRevenueMetrics;
use App\Domain\Supplier\Actions\HoldSupplierPayable;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierLedgerEntryType;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Admin → Finance → Platform fees (D140): what the fee brought in, what was given back
 * and what is still to come, by category, and every record behind it.
 *
 * Partner Selling at 1% on delivery and 2% online, on products at ৳1,000; wholesale at
 * 3%, on panjabis at ৳500; vendors at 1.5%, on goods at ৳1,000 a unit.
 */

beforeEach(function () {
    platformFeeWorld();
    platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');
    $this->seller = $this->account;
});

/** Nobody pays, and the time the order had to be paid in runs out. */
function feeReportLetExpire(Order $order): void
{
    if (isset(test()->gateway)) {
        test()->gateway['status'] = 'PENDING';
    }

    test()->travelTo($order->payment->expires_at->addMinute());
    app(ExpireUnpaidOrders::class)->handle();
}

/** A second partner, who buys wholesale at 3% with money in the wallet. */
function feeReportWholesaler(): BusinessAccount
{
    platformFeeRate(PlatformFeeCategory::Wholesale, '3');
    websiteTestFee(FeeType::WholesaleDelivery, 10000);
    test()->category = Category::create(['name' => 'Clothing']);
    test()->panjabi = wholesaleFeeProduct('Cotton panjabi', '500.00');
    test()->account = websiteTestAccount(extra: [PackageFeature::WholesaleEnabled->value => '1']);
    test()->account->forceFill(['name' => 'Dhaka Traders'])->save();
    websiteTestWallet(test()->account, '9000.00');

    return test()->account;
}

/** A vendor with 4 units at ৳1,000 for Banij to check, at 1.5%. */
function feeReportVendor(string $name): SupplierFulfilmentCommitment
{
    platformFeeRate(PlatformFeeCategory::Vendor, '1.5');
    test()->staff = vendorPayStaff();

    return vendorPayCollected(Supplier::factory()->create(['status' => SupplierStatus::Approved, 'business_name' => $name]), test()->staff);
}

/**
 * Something of every kind, over three days of November 2026:
 *
 *   - Partner Selling on delivery: 2 units paid out on the 2nd, ৳20, one of them back on
 *     the 3rd, ৳10; and 1 unit just ordered, ৳10 to come.
 *   - Partner Selling online: 1 unit, paid out on the 2nd, ৳20.
 *   - Wholesale: 10 panjabis paid for on the 3rd, ৳150, then 2 fewer, ৳30; and 2 more
 *     ordered and not paid for, ৳30 to come.
 *   - Vendors: 4 units paid for on the 3rd, ৳60, one claimed back, ৳15; and 4 units of
 *     another vendor's not checked yet, ৳60 to come.
 */
function feeReportEverything(): void
{
    test()->cod = platformFeeOrder(lines: [[test()->product, 2, '1000.00']]);
    test()->online = platformFeeOrder('online');
    platformFeePay(test()->online);
    platformFeeDeliver(test()->cod);
    platformFeeDeliver(test()->online);
    platformFeeSweep();

    test()->travelTo(CarbonImmutable::parse('2026-11-03 09:00:00'));
    platformFeeReturn(test()->cod, 1);
    test()->placed = platformFeeOrder();

    test()->wholesaler = feeReportWholesaler();
    test()->bought = wholesaleFeePaid();
    wholesaleFeeChange(test()->bought, [[test()->bought->items()->sole(), 8]]);
    wholesaleFeeCart([[test()->panjabi, 2]]);
    wholesaleFeePlace()->assertSessionHasNoErrors();
    test()->unpaid = wholesaleFeeOrder();

    test()->supplied = feeReportVendor('Karim Textiles');
    vendorFeeClaim(vendorPayCheck(4, 4, commitment: test()->supplied), 1);
    test()->waiting = feeReportVendor('Rahim Garments');
}

describe('the figures', function () {
    it('adds up each category from the money that moved, and what is still to come', function () {
        feeReportEverything();

        expect(feeReportFigures())->toBe([
            'partner_cod' => '20.00 - 10.00 = 10.00, 10.00 to come',
            'partner_online' => '20.00 - 0.00 = 20.00, 0.00 to come',
            'wholesale' => '150.00 - 30.00 = 120.00, 30.00 to come',
            'vendor' => '60.00 - 15.00 = 45.00, 60.00 to come',
            'total' => '250.00 - 55.00 = 195.00, 100.00 to come',
        ]);
    });

    it('is the same record by record, each with the movement of money it was part of', function () {
        feeReportEverything();
        $paid = $this->supplied->allocation->payable;

        expect(feeReportRecords())->toEqualCanonicalizing([
            "collected 20.00 on {$this->cod->reference}",
            "refunded -10.00 on {$this->cod->reference}",
            "pending 10.00 on {$this->placed->reference}",
            "collected 20.00 on {$this->online->reference}",
            "collected 150.00 on {$this->bought->reference}",
            "refunded -30.00 on {$this->bought->reference}",
            "pending 30.00 on {$this->unpaid->reference}",
            "collected 60.00 on {$paid->reference}",
            "refunded -15.00 on {$paid->reference}",
            "pending 60.00 on {$this->waiting->allocation->payable->reference}",
        ]);

        // The profit it came off, the wallet that paid for the panjabis, and the vendor's own wallet.
        $posted = fn (array $query): array => array_map(
            fn (array $row): ?string => $row['transaction']['reference'] ?? null,
            feeReportPage($query)['records']['data'],
        );

        expect($posted(['category' => 'partner_online']))->toBe([platformFeeProfit($this->online)->walletTransaction->reference])
            ->and($posted(['category' => 'wholesale', 'type' => 'collected']))->toBe([
                WalletTransaction::query()->where('type', LedgerTransactionType::WholesaleOrderDebit)->sole()->reference,
            ])
            ->and($posted(['category' => 'vendor', 'type' => 'collected']))->toBe([
                SupplierLedgerEntry::query()->where('supplier_payable_id', $paid->id)->where('type', SupplierLedgerEntryType::PlatformFeeDebit)->sole()->reference,
            ])
            ->and($posted(['type' => 'pending']))->toBe([null, null, null]);
    });

    it('says nothing of an order settled under the COD fee, nor of one charged nothing', function () {
        platformFeeBefore(function () {
            platformFeeDeliver(platformFeeOrder());
            platformFeeSweep();
        });
        platformFeeRate(PlatformFeeCategory::PartnerCod, '0');
        platformFeeOrder();

        expect(feeReportFigures())->toBe(['total' => '0.00 - 0.00 = 0.00, 0.00 to come'])
            ->and(feeReportRecords())->toBe([]);
    });
});

describe('what is still to come', function () {
    it('follows the rate in force until an order on delivery is paid, and is what was taken then', function () {
        $order = platformFeeOrder();
        expect(feeReportFigures()['partner_cod'])->toBe('0.00 - 0.00 = 0.00, 10.00 to come');

        platformFeeRate(PlatformFeeCategory::PartnerCod, '3');
        expect(feeReportFigures()['partner_cod'])->toBe('0.00 - 0.00 = 0.00, 30.00 to come');

        platformFeeDeliver($order);
        expect(feeReportFigures()['partner_cod'])->toBe('0.00 - 0.00 = 0.00, 30.00 to come');

        platformFeeRate(PlatformFeeCategory::PartnerCod, '2');
        app(FollowPlatformFeeRate::class)->handle(100);
        expect(feeReportFigures()['partner_cod'])->toBe('0.00 - 0.00 = 0.00, 20.00 to come');

        platformFeeSweep();
        platformFeeRate(PlatformFeeCategory::PartnerCod, '9');
        expect(feeReportFigures()['partner_cod'])->toBe('20.00 - 0.00 = 20.00, 0.00 to come');
    });

    it('is at the rate its customer paid online under, from then on', function () {
        $order = platformFeeOrder('online');
        platformFeeRate(PlatformFeeCategory::PartnerOnline, '4');
        expect(feeReportFigures()['partner_online'])->toBe('0.00 - 0.00 = 0.00, 40.00 to come');

        platformFeePay($order);
        platformFeeRate(PlatformFeeCategory::PartnerOnline, '9');
        expect(feeReportFigures()['partner_online'])->toBe('0.00 - 0.00 = 0.00, 40.00 to come');

        platformFeeDeliver($order);
        platformFeeSweep();
        expect(feeReportFigures()['partner_online'])->toBe('40.00 - 0.00 = 40.00, 0.00 to come');
    });

    it('is on the products an order has now, after its discount', function () {
        $order = platformFeeOrder(lines: [[$this->product, 2, '1000.00']], discount: '200.00');
        expect(feeReportFigures()['partner_cod'])->toBe('0.00 - 0.00 = 0.00, 18.00 to come');

        // One more unit, by staff: the line it had is replaced.
        app(AmendOrder::class)->handle($this->admin, $order->refresh(), wholesaleFeeAmendment($order, [[$order->items()->sole(), 3]]));

        expect($order->refresh()->subtotal->toDecimal())->toBe('3000.00')
            ->and($order->discount->toDecimal())->toBe('200.00')
            ->and(feeReportFigures()['partner_cod'])->toBe('0.00 - 0.00 = 0.00, 28.00 to come');
    });

    it('is nothing once an order is cancelled or closes unpaid', function (Closure $order, Closure $close) {
        $placed = $order();
        expect(feeReportFigures()['total'])->not->toBe('0.00 - 0.00 = 0.00, 0.00 to come');

        $close($placed);

        expect($placed->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(feeReportFigures())->toBe(['total' => '0.00 - 0.00 = 0.00, 0.00 to come']);
    })->with([
        'on delivery, cancelled by staff' => [
            fn () => platformFeeOrder(),
            fn (Order $order) => app(CancelStoreOrder::class)->handle($order, test()->admin, 'The customer changed their mind.'),
        ],
        'online, never paid' => [
            fn () => platformFeeOrder('online'),
            fn (Order $order) => feeReportLetExpire($order),
        ],
        'wholesale, never paid' => [
            function () {
                feeReportWholesaler();
                wholesaleFeeCart();
                wholesaleFeePlace()->assertSessionHasNoErrors();

                return wholesaleFeeOrder();
            },
            fn (Order $order) => feeReportLetExpire($order),
        ],
    ]);

    it('is nothing of a parcel that came back', function (string $method, OrderDeliveryStatus $before, string $askedFor) {
        $order = platformFeeOrder($method);
        if ($method === 'online') {
            platformFeePay($order);
        }
        $move = function (OrderDeliveryStatus ...$steps) use ($order): void {
            foreach ($steps as $step) {
                $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
            }
            app(SettleStorefrontProfit::class)->sync($order->refresh());
        };

        $move(OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, $before);
        expect(feeReportFigures()['total'])->toBe($method === 'online' ? '0.00 - 0.00 = 0.00, 20.00 to come' : '0.00 - 0.00 = 0.00, 10.00 to come');

        $move(OrderDeliveryStatus::ReturnRequested);
        expect(feeReportFigures()['total'])->toBe("0.00 - 0.00 = 0.00, {$askedFor} to come");
        $move(OrderDeliveryStatus::Returned);

        // Its profit still holds the whole order's fee, and will never be paid.
        $profit = platformFeeProfit($order);
        expect($profit->status->owesPartner())->toBeTrue()
            ->and($profit->breakdown['platform_fee'])->not->toBe('0.00')
            ->and(feeReportFigures())->toBe(['total' => '0.00 - 0.00 = 0.00, 0.00 to come'])
            ->and(feeReportRecords())->toBe([]);
    })->with([
        'refused at the door' => ['cod', OrderDeliveryStatus::FailedDelivery, '0.00'],
        'refused, and paid for online' => ['online', OrderDeliveryStatus::FailedDelivery, '0.00'],
        // Kept until it is back: it may still be turned down.
        'delivered, and all of it back within the day' => ['cod', OrderDeliveryStatus::Delivered, '10.00'],
    ]);

    it('is on the goods a vendor is still to be paid for, at the rate in force, held or not', function () {
        $payable = feeReportVendor('Karim Textiles')->allocation->payable;
        expect(feeReportFigures()['vendor'])->toBe('0.00 - 0.00 = 0.00, 60.00 to come');

        app(HoldSupplierPayable::class)->handle($payable->order, 'Waiting for a check of the invoice.');
        platformFeeRate(PlatformFeeCategory::Vendor, '2');
        expect($payable->refresh()->status)->toBe(PayableStatus::OnHold)
            ->and(feeReportFigures()['vendor'])->toBe('0.00 - 0.00 = 0.00, 80.00 to come');
    });
});

describe('the filters', function () {
    it('narrow every figure to the days, who paid, the category, the payment method and the order status', function () {
        feeReportEverything();
        $day = fn (string $date): array => ['period' => 'custom', 'from' => $date, 'to' => $date];

        expect(feeReportFigures($day('2026-11-02')))->toBe([
            'partner_cod' => '20.00 - 0.00 = 20.00, 0.00 to come',
            'partner_online' => '20.00 - 0.00 = 20.00, 0.00 to come',
            'total' => '40.00 - 0.00 = 40.00, 0.00 to come',
        ])
            ->and(feeReportFigures($day('2026-11-03'))['partner_cod'])->toBe('0.00 - 10.00 = -10.00, 10.00 to come')
            ->and(feeReportFigures(['partner' => $this->seller->public_id]))->toBe([
                'partner_cod' => '20.00 - 10.00 = 10.00, 10.00 to come',
                'partner_online' => '20.00 - 0.00 = 20.00, 0.00 to come',
                'total' => '40.00 - 10.00 = 30.00, 10.00 to come',
            ])
            ->and(feeReportFigures(['vendor' => $this->supplied->allocation->payable->supplier->public_id]))->toBe([
                'vendor' => '60.00 - 15.00 = 45.00, 0.00 to come',
                'total' => '60.00 - 15.00 = 45.00, 0.00 to come',
            ])
            ->and(feeReportFigures(['category' => 'wholesale']))->toBe([
                'wholesale' => '150.00 - 30.00 = 120.00, 30.00 to come',
                'total' => '150.00 - 30.00 = 120.00, 30.00 to come',
            ])
            ->and(feeReportFigures(['method' => 'cod'])['total'])->toBe('20.00 - 10.00 = 10.00, 10.00 to come')
            ->and(feeReportFigures(['method' => 'online'])['total'])->toBe('20.00 - 0.00 = 20.00, 30.00 to come')
            ->and(feeReportFigures(['method' => 'wallet'])['total'])->toBe('150.00 - 30.00 = 120.00, 0.00 to come')
            ->and(feeReportFigures(['stage' => OrderStage::Delivered->value]))->toBe([
                'partner_cod' => '20.00 - 10.00 = 10.00, 0.00 to come',
                'partner_online' => '20.00 - 0.00 = 20.00, 0.00 to come',
                'total' => '40.00 - 10.00 = 30.00, 0.00 to come',
            ])
            // What the page does not know is not asked for.
            ->and(feeReportFigures(['partner' => 'nobody', 'vendor' => 'nobody', 'category' => 'cod_fee', 'method' => 'cheque', 'stage' => 'lost'])['total'])
            ->toBe('250.00 - 55.00 = 195.00, 100.00 to come');
    });

    it('leave out the categories nobody asked about can be charged in', function (Closure $query, array $categories) {
        expect(array_column(feeReportPage($query())['figures']['categories'], 'category'))->toBe($categories);
    })->with([
        'nothing asked: all four' => [fn () => [], ['partner_cod', 'partner_online', 'wholesale', 'vendor']],
        'a partner' => [fn () => ['partner' => test()->seller->public_id], ['partner_cod', 'partner_online', 'wholesale']],
        'a vendor' => [fn () => ['vendor' => Supplier::factory()->create()->public_id], ['vendor']],
        'paid in cash on delivery' => [fn () => ['method' => 'cod'], ['partner_cod']],
        'paid online' => [fn () => ['method' => 'online'], ['partner_online', 'wholesale']],
        'paid from the wallet' => [fn () => ['method' => 'wallet'], ['wholesale']],
        'one category' => [fn () => ['category' => 'vendor'], ['vendor']],
    ]);

    it('narrow only the list by the kind of record and by what is typed', function () {
        feeReportEverything();
        $paid = $this->supplied->allocation->payable;
        $bought = ["collected 150.00 on {$this->bought->reference}", "refunded -30.00 on {$this->bought->reference}"];

        expect(feeReportRecords(['type' => 'refunded']))->toEqualCanonicalizing([
            "refunded -10.00 on {$this->cod->reference}",
            "refunded -30.00 on {$this->bought->reference}",
            "refunded -15.00 on {$paid->reference}",
        ])
            ->and(feeReportRecords(['search' => $this->bought->reference]))->toEqualCanonicalizing($bought)
            ->and(feeReportRecords(['search' => 'dhaka traders']))->toEqualCanonicalizing([...$bought, "pending 30.00 on {$this->unpaid->reference}"])
            ->and(feeReportRecords(['search' => 'karim']))->toEqualCanonicalizing(["collected 60.00 on {$paid->reference}", "refunded -15.00 on {$paid->reference}"])
            ->and(feeReportRecords(['search' => $paid->reference]))->toEqualCanonicalizing(["collected 60.00 on {$paid->reference}", "refunded -15.00 on {$paid->reference}"])
            ->and(feeReportFigures(['type' => 'refunded', 'search' => 'karim'])['total'])->toBe('250.00 - 55.00 = 195.00, 100.00 to come');
    });

    it('offer only who was charged, and the payment methods and statuses there are', function () {
        $order = platformFeeOrder();
        websiteTestAccount();
        Supplier::factory()->create(['status' => SupplierStatus::Approved]);

        $choices = feeReportPage()['choices'];

        expect($choices['partners'])->toBe([['value' => $this->seller->public_id, 'label' => $this->seller->name]])
            ->and($choices['vendors'])->toBe([])
            ->and(array_column($choices['categories'], 'value'))->toBe(['partner_cod', 'partner_online', 'wholesale', 'vendor'])
            ->and($choices['methods'])->toBe([['value' => 'cod', 'label' => 'Cash on delivery']])
            ->and(array_column($choices['stages'], 'value'))->toBe([$order->stage->value]);
    });
});

describe('who may read it', function () {
    it('is for staff who see the revenue, and opens only the pages each of them may', function () {
        platformFeeDeliver(platformFeeOrder());
        platformFeeSweep();
        $links = function (PlatformRole $role): array {
            $row = feeReportPage([], testPlatformStaff($role))['records']['data'][0];

            return [$row['on']['url'], $row['charged']['url'], $row['transaction']['url']];
        };
        $order = Order::query()->sole();
        $posted = platformFeeProfit($order)->walletTransaction;

        [$onOrder, $onPartner] = [route('admin.orders.show', $order->public_id), route('admin.accounts.show', $this->seller->public_id)];

        expect($links(PlatformRole::ReportViewer))->toBe([null, null, null])
            // Orders and partners, but nobody's wallet.
            ->and($links(PlatformRole::Admin))->toBe([$onOrder, $onPartner, null])
            ->and($links(PlatformRole::SuperAdmin))->toBe([
                $onOrder, $onPartner, route('admin.wallets.transactions.show', [$posted->wallet->public_id, $posted->public_id]),
            ]);
    });

    it('is in the menu of those staff', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::ReportViewer))
            ->get(route('admin.platform-fees.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/platform-fees/index')
                ->where('permissions', fn ($permissions): bool => $permissions['report.view'] === true && $permissions['payment.view'] === false));
    });

    it('is refused to a partner, a vendor and other staff', function (Closure $reader, int $status) {
        $reader();

        $this->get(route('admin.platform-fees.index'))->assertStatus($status);
    })->with([
        'a partner' => [fn () => test()->actingAs(test()->account->owner), 403],
        'a vendor' => [fn () => test()->actingAs(Supplier::factory()->create(['status' => SupplierStatus::Approved]), 'supplier'), 403],
        'staff who may not see reports' => [fn () => test()->actingAs(test()->staff), 403],
        'nobody signed in' => [fn () => null, 302],
    ]);
});

describe('Banij\'s revenue on the dashboard', function () {
    /**
     * Its Platform fees, and its COD fees on older orders.
     *
     * @return array{string, string}
     */
    function feeReportRevenue(array $query = []): array
    {
        $filters = DashboardFilters::fromRequest(Request::create('/admin/dashboard', 'GET', $query));
        $pieces = array_column(app(BanijRevenueMetrics::class)->summary($filters)['pieces'], null, 'key');

        return [$pieces['platform_fees']['value']['amount'], $pieces['cod_fees']['value']['amount']];
    }

    it('has every Platform fee less what was given back, the same as this page', function () {
        feeReportEverything();

        expect(feeReportRevenue())->toBe(['195.00', '0.00'])
            ->and(feeReportRevenue(['period' => 'yesterday'])[0])->toBe('40.00')
            ->and(feeReportRevenue(['partner' => $this->wholesaler->public_id])[0])->toBe('120.00')
            ->and(feeReportRevenue(['partner' => $this->seller->public_id])[0])->toBe('30.00');
    });

    /** What Banij kept on goods from its own stock. */
    function feeReportOwnStock(): string
    {
        $pieces = app(BanijRevenueMetrics::class)->summary(DashboardFilters::fromRequest(Request::create('/admin/dashboard', 'GET', [])))['pieces'];

        return array_column($pieces, null, 'key')['central_stock']['value']['amount'];
    }

    it('counts the wholesale price Banij keeps on its own stock, not the price suggested to the partner', function () {
        // Two at ৳1,000, which is what is suggested too; ৳600 of each is Banij's.
        $order = platformFeeOrder(lines: [[$this->product, 2, '1000.00']]);
        expect($order->items()->sole()->platform_retained_amount?->toDecimal())->toBe('2000.00');
        platformFeeDeliver($order);

        expect(feeReportOwnStock())->toBe('1200.00');

        platformFeeSweep();
        platformFeeReturn($order, 1);

        expect(feeReportOwnStock())->toBe('600.00');
    });

    it('leaves the partner\'s own units out of what Banij keeps, as they were paid for before', function () {
        websiteTestPurchase($this->account, $this->product, quantity: 5);
        platformFeeDeliver($order = platformFeeOrder());

        expect(DB::table('stock_reservations')->where('id', $order->items()->sole()->stock_reservation_id)->value('partner_stock_item_id'))->not->toBeNull()
            ->and(feeReportOwnStock())->toBe('0.00');
    });

    it('has the COD fees older orders were settled under apart, as far as each still stands', function () {
        platformFeeBefore(function () {
            $this->old = platformFeeOrder(lines: [[$this->product, 2, '1000.00']]);
            platformFeeDeliver($this->old);
            expect(feeReportRevenue())->toBe(['0.00', '0.00']);
            platformFeeSweep();
        });

        // 1% of the ৳2,100 collected, then of the ৳1,100 left once a unit is back.
        expect(feeReportRevenue())->toBe(['0.00', '21.00']);
        platformFeeReturn($this->old, 1);
        expect(feeReportRevenue())->toBe(['0.00', '11.00']);

        // A sale below its wholesale price: 1% of its ৳1,100, in the loss it left the partner
        // owing, and in it still while a return of it is open.
        platformFeeBefore(function () {
            $order = platformFeeOrder(lines: [[platformFeeProduct('1000.00', '1200.00'), 1, '1000.00']]);
            platformFeeDeliver($order);
            platformFeeSweep(2);
            expect(platformFeeProfit($order)->status_reason)->toBe('wholesale_shortfall')
                ->and(feeReportRevenue())->toBe(['0.00', '22.00']);

            platformFeeReturn($order, 1, follow: false);
            $unit = DB::table('order_return_items')->where('order_item_id', $order->items()->sole()->id);
            (clone $unit)->update(['received_quantity' => 0]);
            DB::table('order_returns')->where('order_id', $order->id)->update(['status' => 'requested']);
            app(SettleStorefrontProfit::class)->sync($order->refresh());
            expect(platformFeeProfit($order)->status)->toBe(StorefrontProfitStatus::Blocked)
                ->and(feeReportRevenue())->toBe(['0.00', '22.00']);

            // All of it back: nothing is owed, and nothing was kept.
            (clone $unit)->update(['received_quantity' => 1]);
            DB::table('order_returns')->where('order_id', $order->id)->update(['status' => 'completed']);
            app(SettleStorefrontProfit::class)->sync($order->refresh());
        });
        expect(feeReportRevenue())->toBe(['0.00', '11.00']);

        // And 1% of the ৳4,000 a vendor was owed.
        $payable = feeReportVendor('Karim Textiles')->allocation->payable;
        supplierTestOldEarningRule($payable->order_item_id);
        vendorFeeOldCodFee($payable->refresh());

        expect(feeReportRevenue())->toBe(['0.00', '51.00'])
            ->and(feeReportRevenue(['partner' => $this->seller->public_id])[1])->toBe('11.00')
            ->and(feeReportRevenue(['period' => 'last_month'])[1])->toBe('0.00');
    });
});
