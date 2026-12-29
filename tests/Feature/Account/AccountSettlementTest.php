<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Data\UnsettledItem;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Queries\PartnerSettlement;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\ReturnChargeStatus;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Payout\Actions\SavePayoutMethod;
use App\Domain\Payout\Enums\PayoutMethodType;
use App\Domain\Payout\Enums\PayoutOwnerType;
use App\Domain\Payout\Models\PayoutMethod;
use App\Domain\Supplier\Actions\OpenSupplierWallet;
use App\Domain\Supplier\Actions\PlaceSupplierStockOrder;
use App\Domain\Supplier\Actions\RequestSupplierWithdrawal;
use App\Domain\Supplier\Data\SupplierPostingContext;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierWallet;
use App\Domain\Supplier\Queries\VendorSettlement;
use App\Domain\Supplier\SupplierWalletService;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletService;
use App\Domain\Withdrawal\Actions\RequestAccountWithdrawal;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * An account is closed only once everything is settled (D148, owner 2026-12-29):
 * each thing that can be open between Banij and a partner or a vendor keeps it
 * from closing, by name, on the page and on the server.
 */

beforeEach(function () {
    Notification::fake();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = testPlatformStaff(PlatformRole::Admin);
});

function settlementTestTaka(string $amount): Money
{
    return Money::fromDecimal($amount, Currency::BDT);
}

/** Money arriving in the partner's wallet: earned from sales unless said. */
function settlementTestCredit(BusinessAccount $account, string $amount, LedgerTransactionType $type = LedgerTransactionType::SalesCredit): Wallet
{
    $wallet = app(OpenWallet::class)->handle($account);
    app(WalletService::class)->credit($wallet, $type, settlementTestTaka($amount), new PostingContext(source: 'test', description: 'Money arrives'));

    return $wallet->refresh();
}

function settlementTestVendorCredit(Supplier $supplier, string $amount): SupplierWallet
{
    $wallet = app(OpenSupplierWallet::class)->handle($supplier, Currency::BDT);
    app(SupplierWalletService::class)->credit($wallet, settlementTestTaka($amount), new SupplierPostingContext(source: 'payable_settlement', description: 'Goods paid'));

    return $wallet->refresh();
}

function settlementTestPayout(PayoutOwnerType $owner, int $id): PayoutMethod
{
    return app(SavePayoutMethod::class)->handle(
        ownerType: $owner,
        ownerId: $id,
        type: PayoutMethodType::Bkash,
        label: 'bKash',
        details: ['account_holder_name' => 'Karim Traders', 'account_number' => '01711112222'],
    );
}

/** An order of the partner's, at the stage its status stands for. */
function settlementTestOrder(BusinessAccount $account, OrderStatus $status): Order
{
    return Order::factory()->create(['business_account_id' => $account->id, 'status' => $status]);
}

/** The profit on one storefront sale, `$delivered` or not. */
function settlementTestProfit(BusinessAccount $account, StorefrontProfitStatus $status, bool $delivered = true): PartnerStorefrontProfit
{
    return PartnerStorefrontProfit::create([
        'order_id' => settlementTestOrder($account, OrderStatus::Delivered)->id,
        'business_account_id' => $account->id,
        'currency_code' => 'BDT',
        'status' => $status,
        'delivered_at' => $delivered ? now() : null,
        'profit_amount' => settlementTestTaka('120.00'),
        'released_amount' => settlementTestTaka('0.00'),
        'topped_up_amount' => settlementTestTaka('0.00'),
        'reversed_amount' => settlementTestTaka('0.00'),
        'legacy_credited_amount' => settlementTestTaka('0.00'),
    ]);
}

/**
 * What is open, as "orders: 1" or "wallet: 500.00".
 *
 * @param  list<UnsettledItem>  $items
 * @return list<string>
 */
function settlementTestLines(array $items): array
{
    return array_map(fn (UnsettledItem $item): string => $item->key.': '.($item->amount?->isPositive() ? $item->amount->toDecimal() : $item->count), $items);
}

describe('a partner', function () {
    beforeEach(function () {
        $this->account = testBusinessAccount(AccountStatus::Active);
        $this->unsettled = fn (): array => settlementTestLines(app(PartnerSettlement::class)->unsettled($this->account->refresh()));

        /** Refused, by name, and still open; the page says the same. */
        $this->refused = function (string $key): void {
            $label = __("account.closure.unsettled.{$key}");

            $this->actingAs($this->admin)->post(route('admin.accounts.close', $this->account), ['reason' => 'Asked to close.'])->assertInvalid(['reason' => $label]);
            expect($this->account->refresh()->status)->toBe(AccountStatus::Active);

            $this->get(route('admin.accounts.show', $this->account))
                ->assertInertia(fn (Assert $page) => $page->where('unsettled', fn ($items) => collect($items)->contains('label', $label)));
        };
    });

    it('is not closed while an order is not finished', function () {
        settlementTestOrder($this->account, OrderStatus::Processing);

        expect(($this->unsettled)())->toBe(['orders: 1']);
        ($this->refused)('orders');
    });

    it('is not closed while a refund or a late payment waits for somebody', function () {
        $payment = Payment::create([
            'business_account_id' => $this->account->id, 'purpose' => PaymentPurpose::Activation,
            'status' => PaymentStatus::ReconciliationRequired, 'amount' => settlementTestTaka('500.00'), 'currency_code' => 'BDT',
        ]);
        RefundRequest::factory()->status(RefundStatus::Failed)->create(['business_account_id' => $this->account->id, 'payment_id' => $payment->id]);

        expect(($this->unsettled)())->toBe(['refunds: 1', 'payments: 1']);
        ($this->refused)('refunds');
    });

    it('is not closed while the profit on a delivered sale is not paid', function () {
        settlementTestProfit($this->account, StorefrontProfitStatus::Holding);

        expect(($this->unsettled)())->toBe(['profits: 120.00']);
        ($this->refused)('profits');
    });

    it('is not closed while it owes Banij', function () {
        app(PartnerPayables::class)->raiseManual($this->account, settlementTestTaka('300.00'), 'Courier charge for March.', null, $this->admin, (string) Str::uuid());

        expect(($this->unsettled)())->toBe(['owed: 300.00']);
        ($this->refused)('owed');
    });

    it('is not closed while a withdrawal is in progress, or money is left to withdraw', function () {
        $wallet = settlementTestCredit($this->account, '1500.00');
        app(RequestAccountWithdrawal::class)->handle(
            $this->account, $wallet, settlementTestPayout(PayoutOwnerType::BusinessAccount, $this->account->id), settlementTestTaka('1000.00'), 'settlement-test',
        );

        expect(($this->unsettled)())->toBe(['withdrawals: 1000.00', 'wallet: 500.00']);
        ($this->refused)('withdrawals');
    });

    it('is not closed while money in the wallet is on hold', function () {
        app(WalletService::class)->hold(
            settlementTestCredit($this->account, '400.00'), LedgerTransactionType::ManualDueDebit, settlementTestTaka('400.00'),
            new PostingContext(source: 'test', description: 'Under review'),
        );

        expect(($this->unsettled)())->toBe(['held: 400.00']);
        ($this->refused)('held');
    });

    it('is not closed while a referral reward is not paid', function () {
        referralTestSwitchOn();
        referralTestPlan([['fixed', '250.00']], ['holdingDays' => 7]);
        referralTestActivate(referralTestNewcomer($this->account));

        expect(($this->unsettled)())->toBe(['commissions: 250.00']);
        ($this->refused)('commissions');
    });

    it('closes with everything settled, and what cannot be withdrawn stays in the wallet', function () {
        foreach ([OrderStatus::Delivered, OrderStatus::Completed, OrderStatus::Refunded, OrderStatus::Draft] as $status) {
            settlementTestOrder($this->account, $status);
        }

        // Paid, and one that never reached its customer: nothing more comes of either.
        settlementTestProfit($this->account, StorefrontProfitStatus::Released);
        settlementTestProfit($this->account, StorefrontProfitStatus::AwaitingFacts, delivered: false);
        $wallet = settlementTestCredit($this->account, '200.00', LedgerTransactionType::TopUpCredit);

        expect(($this->unsettled)())->toBe([]);
        $this->actingAs($this->admin)
            ->get(route('admin.accounts.show', $this->account))
            ->assertInertia(fn (Assert $page) => $page->where('unsettled', [])->where('can.close', true));
        $this->post(route('admin.accounts.close', $this->account), ['reason' => 'Asked to close.'])->assertSessionHasNoErrors();

        expect($this->account->refresh()->status)->toBe(AccountStatus::Closed)
            ->and($wallet->refresh()->total->toDecimal())->toBe('200.00');
    });

    it('counts nobody else\'s', function () {
        settlementTestOrder(testBusinessAccount(AccountStatus::Active), OrderStatus::Processing);

        expect(($this->unsettled)())->toBe([]);
    });

    it('leads staff only to the pages they may open', function () {
        settlementTestOrder($this->account, OrderStatus::Processing);
        $lines = fn (PlatformRole $role): array => app(PartnerSettlement::class)->forStaff($this->account, testPlatformStaff($role));

        expect($lines(PlatformRole::Admin)[0]['url'])->toBe(route('admin.orders.index', ['partner' => $this->account->public_id]))
            ->and($lines(PlatformRole::SupplierManager)[0]['url'])->toBeNull();
    });
});

it('is not closed while a return or a damage is not decided, or its cost is owed', function () {
    caseTestSetUp();
    $order = caseTestDeliveredOrder();
    $open = fn (): array => array_column(array_map(
        fn (UnsettledItem $item): array => $item->toArray(false),
        app(PartnerSettlement::class)->unsettled($this->account->refresh()),
    ), 'count', 'key');

    expect($open())->not->toHaveKey('cases');

    caseTestDamageUnderReview($order, quantity: 1);
    expect($open()['cases'])->toBe(1);

    caseTestOpenReturn($order, quantity: 1);
    expect($open()['cases'])->toBe(2);

    $before = $open();
    caseTestDamagePosted(caseTestDeliveredOrder());
    // Posted, so decided; the wallet could not pay it, so it is owed.
    expect($open()['cases'])->toBe(2)
        ->and(DB::table('order_damage_charges')->value('status'))->toBe(ReturnChargeStatus::Outstanding->value)
        ->and($before)->not->toHaveKey('owed')
        ->and($open())->toHaveKey('owed');
});

describe('a vendor', function () {
    beforeEach(function () {
        $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
        $this->unsettled = fn (): array => settlementTestLines(app(VendorSettlement::class)->unsettled($this->supplier->refresh()));

        $this->refused = function (string $key): void {
            $label = __("account.closure.unsettled.{$key}");

            $this->actingAs($this->admin)->post(route('admin.suppliers.deactivation.store', $this->supplier), ['reason' => 'Asked to close.'])->assertInvalid(['reason' => $label]);
            expect($this->supplier->refresh()->status)->toBe(SupplierStatus::Approved);

            $this->get(route('admin.suppliers.show', $this->supplier))
                ->assertInertia(fn (Assert $page) => $page->where('unsettled', fn ($items) => collect($items)->contains('label', $label)));
        };
    });

    it('is not closed while goods are to come or not paid for', function () {
        $offer = supplierTestOffer($this->supplier);
        supplierTestOfferPriceVersion($offer);
        app(PlaceSupplierStockOrder::class)->handle(
            $offer, Warehouse::create(['code' => 'KHL', 'name' => 'Khulna']), 4, testPlatformStaff(PlatformRole::SuperAdmin),
        );

        expect(($this->unsettled)())->toHaveCount(2)
            ->and(($this->unsettled)()[0])->toBe('purchases: 1')
            ->and(($this->unsettled)()[1])->toStartWith('payables: ');
        ($this->refused)('purchases');

        // Checked and approved: only the money for them is left.
        SupplierFulfilmentCommitment::query()->update(['status' => FulfilmentCommitmentStatus::Approved, 'handed_over_at' => now(), 'collected_at' => now()]);
        expect(($this->unsettled)())->toHaveCount(1);
        ($this->refused)('payables');
    });

    it('is not closed while a withdrawal is in progress, or money is left to withdraw', function () {
        settlementTestVendorCredit($this->supplier, '1500.00');
        app(RequestSupplierWithdrawal::class)->handle(
            $this->supplier, settlementTestPayout(PayoutOwnerType::Supplier, $this->supplier->id), settlementTestTaka('1000.00'), 'settlement-test',
        );

        expect(($this->unsettled)())->toBe(['withdrawals: 1000.00', 'wallet: 500.00']);
        ($this->refused)('withdrawals');
    });

    it('is not closed while it owes Banij', function () {
        $wallet = settlementTestVendorCredit($this->supplier, '100.00');
        app(SupplierWalletService::class)->debitForReversal($wallet, settlementTestTaka('300.00'), new SupplierPostingContext(
            source: 'payable_reversal', description: 'Goods came back', reason: 'Returned by the customer.',
        ));

        expect(($this->unsettled)())->toBe(['owed: 200.00']);
        ($this->refused)('owed');
    });

    it('closes with everything settled', function () {
        $this->actingAs($this->admin)
            ->get(route('admin.suppliers.show', $this->supplier))
            ->assertInertia(fn (Assert $page) => $page->where('unsettled', [])->where('supplier.can_deactivate', true));
        $this->post(route('admin.suppliers.deactivation.store', $this->supplier), ['reason' => 'Asked to close.'])->assertSessionHasNoErrors();

        expect($this->supplier->refresh()->status)->toBe(SupplierStatus::Closed);
    });
});

it('counts every stage an order can be at as finished or not, on purpose', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $order = settlementTestOrder($account, OrderStatus::Processing);
    $open = [];

    foreach (OrderStage::cases() as $stage) {
        DB::table('orders')->where('id', $order->id)->update(['stage' => $stage->value]);

        if (app(PartnerSettlement::class)->unsettled($account) !== []) {
            $open[] = $stage;
        }
    }

    expect($open)->toBe([
        OrderStage::Pending, OrderStage::Confirmed, OrderStage::Processing, OrderStage::Packed, OrderStage::Shipped,
        OrderStage::OutForDelivery, OrderStage::OnHold, OrderStage::DeliveryFailed,
    ]);
});
