<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Inventory\PartnerStockCostLots;
use App\Domain\Order\Actions\ReconcileStorefrontHistory;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\RepairStorefrontProfitDistributions;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Data\StorefrontProfitRepairOptions;
use App\Domain\Order\Data\StorefrontReconciliationOptions;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Models\PartnerStorefrontProfitReversal;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * storefront-profit:repair-distributions (D40, amended 2026-11-29): every
 * Storefront profit distributed under an older formula brought to
 *
 *     final selling price − delivery charge − base cost − tax
 *
 * from the order's frozen figures, once, with compensating ledger rows only.
 */

beforeEach(function () {
    // A profit sent to review tells the staff who may act on it.
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
});

/** @return array{account: BusinessAccount, website: Website, wallet: Wallet} */
function profitRepairPartner(): array
{
    $account = testBusinessAccount(AccountStatus::Active);
    $account->forceFill(['account_type' => AccountType::NonConditional])->save();

    return [
        'account' => $account->refresh(),
        'website' => Website::factory()->active()->forAccount($account)->create(),
        'wallet' => app(OpenWallet::class)->handle($account),
    ];
}

/**
 * A Storefront order exactly as it was frozen at placement, paid online
 * through Banij and delivered `$deliveredDaysAgo` days ago.
 *
 * @param  array{account: BusinessAccount, website: Website, wallet: Wallet}  $partner
 * @param  list<array{qty: int, unit: string, discount?: string, tax?: string, included?: string, cost: string|null}>  $lines  `cost` is the whole line's frozen wholesale price
 */
function profitRepairOrder(array $partner, array $lines, string $delivery = '0.00', ?string $deliveryTax = null, string $deliveryTaxMode = 'exclusive', int $deliveredDaysAgo = 3): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $zero = $money('0.00');
    $subtotal = $discount = $itemTax = $itemIncluded = $zero;

    foreach ($lines as $line) {
        $subtotal = $subtotal->plus($money($line['unit'])->multipliedBy($line['qty']));
        $discount = $discount->plus($money($line['discount'] ?? '0.00'));
        $itemTax = $itemTax->plus($money($line['tax'] ?? '0.00'));
        $itemIncluded = $itemIncluded->plus($money($line['included'] ?? '0.00'));
    }

    $deliveryTaxMoney = $deliveryTax === null ? null : $money($deliveryTax);
    $deliveryAdded = $deliveryTaxMoney !== null && $deliveryTaxMode === 'exclusive' ? $deliveryTaxMoney : $zero;
    $deliveryIncluded = $deliveryTaxMoney !== null && $deliveryTaxMode === 'inclusive' ? $deliveryTaxMoney : $zero;
    $total = $subtotal->minus($discount)->plus($itemTax)->plus($money($delivery))->plus($deliveryAdded);

    $payment = Payment::create([
        'business_account_id' => $partner['account']->id, 'purpose' => PaymentPurpose::WebsiteOrder, 'status' => PaymentStatus::Paid,
        'currency_code' => 'BDT', 'amount' => $total, 'gateway' => 'sslcommerz', 'gateway_reference' => 'pr-'.Str::random(8),
        'completed_at' => now()->subDays($deliveredDaysAgo + 1), 'gateway_ownership' => GatewayOwnership::Platform, 'funds_destination' => 'platform',
        'website_id' => $partner['website']->id,
    ]);
    $customer = WebsiteCustomer::create(['website_id' => $partner['website']->id, 'mobile' => '+88017'.random_int(10000000, 99999999), 'name' => 'Nusrat Customer']);
    $address = ['line1' => 'House 99 Secret Lane', 'city' => 'Dhaka', 'country' => 'BD'];

    $order = Order::create([
        'source' => OrderSource::Website, 'status' => OrderStatus::Paid->value, 'business_account_id' => $partner['account']->id,
        'website_id' => $partner['website']->id, 'website_customer_id' => $customer->id, 'storefront_order_reference' => 'SF-PR-'.Str::upper(Str::random(6)),
        'idempotency_key' => (string) Str::uuid(), 'billing_address' => $address, 'shipping_address' => $address, 'payment_id' => $payment->id,
        'account_type' => AccountType::NonConditional, 'customer' => ['contact_name' => 'Nusrat Customer', 'mobile' => '01711111111'], 'currency_code' => 'BDT',
        'subtotal' => $subtotal, 'discount' => $discount, 'delivery' => $money($delivery), 'delivery_tax' => $deliveryTaxMoney,
        'delivery_tax_mode' => $deliveryTaxMoney === null ? null : $deliveryTaxMode,
        'tax' => $itemTax->plus($deliveryAdded), 'tax_included' => $itemIncluded->plus($deliveryIncluded), 'total' => $total,
        'placed_at' => now()->subDays($deliveredDaysAgo + 2),
    ]);

    foreach ($lines as $number => $line) {
        $lineSubtotal = $money($line['unit'])->multipliedBy($line['qty']);
        $lineDiscount = $money($line['discount'] ?? '0.00');
        $lineTax = $money($line['tax'] ?? '0.00');
        $order->items()->create([
            'line_number' => $number + 1, 'sku' => 'PR-'.Str::upper(Str::random(5)), 'product_name' => 'Repair product', 'quantity' => $line['qty'],
            'currency_code' => 'BDT', 'unit_price' => $money($line['unit']), 'line_subtotal' => $lineSubtotal, 'discount' => $lineDiscount,
            'tax' => $lineTax, 'tax_included' => $money($line['included'] ?? '0.00'), 'line_total' => $lineSubtotal->minus($lineDiscount)->plus($lineTax),
            'product_cost' => $line['cost'] === null ? null : $money($line['legacy_cost'] ?? $line['cost']),
            'calculated_wholesale_unit_price' => array_key_exists('wholesale', $line)
                ? ($line['wholesale'] === null ? null : $money($line['wholesale']))
                : ($line['cost'] === null || $line['qty'] !== 1 ? null : $money($line['cost'])),
        ]);
    }

    $at = CarbonImmutable::now()->subDays($deliveredDaysAgo);
    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'history', at: $at), OrderStatusChangeSource::Staff);
    }

    return $order->refresh();
}

/**
 * Settle and credit the orders through the real reconciliation, under a
 * formula `$adjust` makes of the current one — as the older code did.
 *
 * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $adjust
 */
function profitRepairCreditUnder(?Closure $adjust, Order ...$orders): void
{
    if ($adjust !== null) {
        app()->bind(StorefrontProfitCalculator::class, fn ($app) => new class($app->make(PartnerStockCostLots::class), $app->make(WholesalePriceResolver::class), $adjust) extends StorefrontProfitCalculator
        {
            public function __construct(PartnerStockCostLots $lots, WholesalePriceResolver $prices, private Closure $adjust)
            {
                parent::__construct($lots, $prices);
            }

            public function totals(Order $order, array $lines, ?int $formula = null, ?Money $codAdjustment = null): array
            {
                return ($this->adjust)(parent::totals($order, $lines, $formula, $codAdjustment));
            }
        });
    }

    foreach ($orders as $order) {
        app(ReconcileStorefrontHistory::class)->run(new StorefrontReconciliationOptions(apply: true, order: $order->reference, courierApi: false, retryBaseMilliseconds: 0, pauseMilliseconds: 0));
    }

    app()->offsetUnset(StorefrontProfitCalculator::class);
}

/** The 2026-11-28 code: the delivery charge paid to the Partner on top. */
function profitRepairDeliveryOnTop(): Closure
{
    return function (array $totals): array {
        $totals['profit'] = $totals['profit']?->plus($totals['delivery']);

        return $totals;
    };
}

/** @return array<string, mixed> */
function profitRepairRun(bool $apply = true, array $extra = []): array
{
    return app(RepairStorefrontProfitDistributions::class)->run(new StorefrontProfitRepairOptions(...['apply' => $apply, ...$extra]));
}

/** @return array<string, mixed> */
function profitRepairRow(array $result, Order $order): array
{
    return collect($result['rows'])->firstWhere('order', $order->reference);
}

function profitRepairOf(Order $order): PartnerStorefrontProfit
{
    return PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole();
}

function profitRepairNet(Order $order): string
{
    $profit = profitRepairOf($order);

    return $profit->netCredited()->plus($profit->legacy_credited_amount)->toDecimal();
}

function profitRepairWallet(array $partner): Wallet
{
    return Wallet::query()->findOrFail($partner['wallet']->id);
}

function profitRepairLedgerClean(array $partner): bool
{
    return app(VerifyLedgerIntegrity::class)->problemsFor(profitRepairWallet($partner)) === [];
}

/** Spend `$amount` of the Partner's withdrawable money elsewhere. */
function profitRepairSpend(array $partner, string $amount): void
{
    app(WalletService::class)->debit(profitRepairWallet($partner), LedgerTransactionType::ServiceFeeDebit, Money::fromDecimal($amount, Currency::BDT), new PostingContext(
        source: 'system', description: 'Elsewhere', idempotencyKey: 'profit-repair-spend-'.Str::random(8),
    ));
}

describe('the correction', function () {
    it('debits, once, the delivery charge an older formula paid on top', function () {
        $partner = profitRepairPartner();
        // ৳2,700 final with ৳100 delivery, ৳1,500 base: correct ৳1,100; credited ৳1,200.
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);
        expect(profitRepairNet($order))->toBe('1200.00');

        $result = profitRepairRun();
        $row = profitRepairRow($result, $order);
        $reversal = profitRepairOf($order)->reversals()->sole();
        $debit = WalletTransaction::query()->where('idempotency_key', RepairStorefrontProfitDistributions::keyFor($order))->sole();

        expect($row['classification'])->toBe('over_credited')
            ->and($row['figures']['final_selling_price'])->toBe('2700.00')
            ->and($row['figures']['delivery_charge'])->toBe('100.00')
            ->and($row['figures']['calculated_wholesale_price'])->toBe('1500.00')
            ->and($row['figures']['correct_profit'])->toBe('1100.00')
            ->and($row['figures']['net_distributed'])->toBe('1200.00')
            ->and($row['figures']['required'])->toBe('-100.00')
            ->and($row['effects'])->toBe(['credited' => '0.00', 'debited' => '100.00', 'owed' => '0.00'])
            ->and($reversal->cause)->toBe('formula_restatement')
            ->and($reversal->status)->toBe(PartnerStorefrontProfitReversal::STATUS_POSTED)
            ->and($debit->amount->toDecimal())->toBe('100.00')
            ->and($debit->description)->toContain('not a product return')
            ->and(profitRepairNet($order))->toBe('1100.00')
            ->and(profitRepairWallet($partner)->total->toDecimal())->toBe('1100.00')
            ->and(profitRepairLedgerClean($partner))->toBeTrue()
            ->and(DB::table('audit_logs')->where('action', 'storefront_profit.formula_restated')->count())->toBe(1);
    });

    it('changes nothing when the older credit already deducted delivery correctly', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(null, $order);

        $result = profitRepairRun();

        expect(profitRepairRow($result, $order)['classification'])->toBe('already_correct')
            ->and($result['counts']['total_wallet_debit'])->toBe('0.00')
            ->and($result['counts']['total_wallet_credit'])->toBe('0.00')
            ->and(profitRepairOf($order)->reversals()->count())->toBe(0)
            ->and(WalletTransaction::query()->where('idempotency_key', RepairStorefrontProfitDistributions::keyFor($order))->count())->toBe(0);
    });

    it('credits an under-credited Partner the exact difference as withdrawable money, at once', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        // Delivery deducted twice: ৳1,000 credited instead of ৳1,100.
        profitRepairCreditUnder(function (array $totals): array {
            $totals['profit'] = $totals['profit']?->minus($totals['delivery']);

            return $totals;
        }, $order);

        $result = profitRepairRun();
        $credit = WalletTransaction::query()->where('idempotency_key', RepairStorefrontProfitDistributions::keyFor($order))->sole();

        expect(profitRepairRow($result, $order)['classification'])->toBe('under_credited')
            ->and($credit->amount->toDecimal())->toBe('100.00')
            ->and($credit->platform_credit_amount->toDecimal())->toBe('0.00')
            ->and(profitRepairOf($order)->topUps()->sole()->amount->toDecimal())->toBe('100.00')
            ->and(profitRepairNet($order))->toBe('1100.00')
            ->and(profitRepairWallet($partner)->total->toDecimal())->toBe('1100.00')
            ->and(profitRepairWallet($partner)->platformCredit()->toDecimal())->toBe('0.00')
            ->and(profitRepairLedgerClean($partner))->toBeTrue();
    });

    it('makes no delivery adjustment on a free-delivery order', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']]);
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);

        $result = profitRepairRun();

        expect(profitRepairRow($result, $order)['classification'])->toBe('already_correct')
            ->and(profitRepairRow($result, $order)['figures']['delivery_charge'])->toBe('0.00')
            ->and(profitRepairNet($order))->toBe('1100.00');
    });

    it('takes the delivery charge once, not per unit, on more than one unit', function () {
        $partner = profitRepairPartner();
        // ৳5,300 final, ৳100 delivery, ৳3,000 base: correct ৳2,200.
        $order = profitRepairOrder($partner, [['qty' => 2, 'unit' => '2600.00', 'cost' => '3000.00', 'wholesale' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);

        profitRepairRun();

        expect(profitRepairOf($order)->reversals()->sole()->amount->toDecimal())->toBe('100.00')
            ->and(profitRepairNet($order))->toBe('2200.00');
    });

    it('takes the discount off and leaves tax to neither side', function () {
        $partner = profitRepairPartner();
        // Goods ৳2,600 − ৳200 discount + ৳60 tax added, ৳100 delivery + ৳15 tax on it:
        // ৳2,575 final. Correct = 2,575 − 100 − 1,500 − 75 = ৳900.
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'discount' => '200.00', 'tax' => '60.00', 'cost' => '1500.00']], delivery: '100.00', deliveryTax: '15.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);

        $row = profitRepairRow(profitRepairRun(), $order);

        expect($row['figures']['final_selling_price'])->toBe('2575.00')
            ->and($row['figures']['tax_not_owned'])->toBe('75.00')
            ->and($row['figures']['correct_profit'])->toBe('900.00')
            ->and($row['figures']['banij_receivable'])->toBe('1600.00')
            ->and($row['effects']['debited'])->toBe('100.00')
            ->and(profitRepairNet($order))->toBe('900.00');
    });

    it('counts only the units delivered when part of the order never arrived', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 2, 'unit' => '2600.00', 'cost' => '3000.00', 'wholesale' => '1500.00']], delivery: '100.00');
        profitRepairReturn($order, 1);
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);

        $row = profitRepairRow(profitRepairRun(), $order);

        // One unit kept: ৳2,600 goods − ৳1,500 base = ৳1,100.
        expect($row['figures']['units_returned'])->toBe('1')
            ->and($row['figures']['correct_profit'])->toBe('1100.00')
            ->and($row['effects']['debited'])->toBe('100.00')
            ->and(profitRepairNet($order))->toBe('1100.00');
    });

    it('ends at the correct profit when units come back after the distribution, never twice', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 2, 'unit' => '2600.00', 'cost' => '3000.00', 'wholesale' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);
        expect(profitRepairNet($order))->toBe('2300.00');

        profitRepairReturn($order, 1);
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        profitRepairRun();
        profitRepairRun();

        expect(profitRepairNet($order))->toBe('1100.00')
            ->and(profitRepairWallet($partner)->total->toDecimal())->toBe('1100.00')
            ->and(profitRepairLedgerClean($partner))->toBeTrue();
    });
});

describe('the Wallet', function () {
    it('debits in full when the withdrawable balance covers it', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);

        $row = profitRepairRow(profitRepairRun(), $order);

        expect($row['figures']['available_withdrawable'])->toBe('1200.00')
            ->and($row['figures']['owed'])->toBe('0.00')
            ->and(profitRepairOf($order)->reversals()->where('status', PartnerStorefrontProfitReversal::STATUS_OWED)->count())->toBe(0);
    });

    it('debits what the Wallet can carry and records the rest owed, never below zero, then recovers it', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);
        profitRepairSpend($partner, '1170.00');

        $row = profitRepairRow(profitRepairRun(), $order);
        $owed = profitRepairOf($order)->reversals()->where('status', PartnerStorefrontProfitReversal::STATUS_OWED)->sole();

        expect($row['effects'])->toBe(['credited' => '0.00', 'debited' => '30.00', 'owed' => '70.00'])
            ->and(profitRepairWallet($partner)->total->toDecimal())->toBe('0.00')
            ->and($owed->amount->toDecimal())->toBe('70.00')
            ->and($owed->cause)->toBe('formula_restatement');

        // A later credit, and the existing sweep takes what is owed.
        app(WalletService::class)->credit(profitRepairWallet($partner), LedgerTransactionType::SalesCredit, Money::fromDecimal('500.00', Currency::BDT), new PostingContext(
            source: 'system', description: 'A later sale', idempotencyKey: 'profit-repair-later-'.Str::random(8),
        ));
        app(ReleaseDueStorefrontProfits::class)->handle();

        expect($owed->refresh()->status)->toBe(PartnerStorefrontProfitReversal::STATUS_POSTED)
            ->and(profitRepairWallet($partner)->total->toDecimal())->toBe('430.00')
            ->and(profitRepairNet($order))->toBe('1100.00')
            ->and(profitRepairLedgerClean($partner))->toBeTrue();
    });

    it('records the whole excess owed when the profit was already withdrawn', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);
        profitRepairSpend($partner, '1200.00');

        $row = profitRepairRow(profitRepairRun(), $order);

        expect($row['effects'])->toBe(['credited' => '0.00', 'debited' => '0.00', 'owed' => '100.00'])
            ->and(profitRepairWallet($partner)->total->toDecimal())->toBe('0.00')
            ->and(WalletTransaction::query()->where('idempotency_key', RepairStorefrontProfitDistributions::keyFor($order))->count())->toBe(0)
            ->and(profitRepairRow(profitRepairRun(), $order)['classification'])->toBe('already_correct');
    });
});

describe('idempotency and safety', function () {
    it('writes nothing on a dry run, and its report carries nothing about the customer', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);
        $before = [WalletTransaction::query()->count(), PartnerStorefrontProfitReversal::query()->count(), DB::table('storefront_profit_repair_runs')->count(), DB::table('audit_logs')->count()];

        $result = profitRepairRun(apply: false);
        $report = (string) file_get_contents($result['report']['json']).file_get_contents($result['report']['csv']);

        expect([WalletTransaction::query()->count(), PartnerStorefrontProfitReversal::query()->count(), DB::table('storefront_profit_repair_runs')->count(), DB::table('audit_logs')->count()])->toBe($before)
            ->and($result['run'])->toBeNull()
            ->and($result['counts']['over_credited'])->toBe(1)
            ->and($result['counts']['total_wallet_debit'])->toBe('100.00')
            ->and($report)->toContain($order->reference)
            ->and($report)->not->toContain('Nusrat')
            ->and($report)->not->toContain('Secret Lane')
            ->and($report)->not->toContain('01711111111');
    });

    it('has no second effect when the command runs again', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);

        $this->artisan('storefront-profit:repair-distributions', ['--apply' => true])->assertSuccessful();
        $this->artisan('storefront-profit:repair-distributions', ['--apply' => true, '--details' => true])->assertSuccessful();

        expect(profitRepairOf($order)->reversals()->count())->toBe(1)
            ->and(WalletTransaction::query()->where('idempotency_key', 'like', 'storefront-profit-formula-restatement:%')->count())->toBe(1)
            ->and(DB::table('storefront_profit_repair_items')->whereNotNull('idempotency_key')->count())->toBe(1);
    });

    it('reports zero effects on a second --apply', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);

        profitRepairRun();
        $second = profitRepairRun();

        expect($second['counts']['already_correct'])->toBe(1)
            ->and($second['counts']['total_wallet_credit'])->toBe('0.00')
            ->and($second['counts']['total_wallet_debit'])->toBe('0.00')
            ->and($second['counts']['total_owed'])->toBe('0.00');
    });

    it('resumes an interrupted run from its checkpoint without repeating a finished order', function () {
        $partner = profitRepairPartner();
        $first = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        $second = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $first, $second);

        // The process dies after the first order: its run is left running.
        $interrupted = profitRepairRun(extra: ['limit' => 1]);
        DB::table('storefront_profit_repair_runs')->where('public_id', $interrupted['run'])->update(['status' => 'running', 'finished_at' => null]);

        $resumed = profitRepairRun(extra: ['resume' => $interrupted['run']]);

        expect($resumed['run'])->toBe($interrupted['run'])
            ->and(collect($resumed['rows'])->pluck('order')->all())->toBe([$second->reference])
            ->and($resumed['counts']['over_credited'])->toBe(2)
            ->and($resumed['counts']['total_wallet_debit'])->toBe('200.00')
            ->and(profitRepairNet($first))->toBe('1100.00')
            ->and(profitRepairNet($second))->toBe('1100.00')
            ->and(DB::table('storefront_profit_repair_runs')->where('public_id', $interrupted['run'])->value('status'))->toBe('completed');
    });

    it('leaves an order unresolved, with the missing fact, when its base cost was never frozen', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);
        DB::statement('ALTER TABLE order_items DISABLE TRIGGER order_items_history_guard');
        DB::table('order_items')->where('order_id', $order->id)->update(['calculated_wholesale_unit_price' => null]);
        DB::statement('ALTER TABLE order_items ENABLE TRIGGER order_items_history_guard');
        // Credited before a profit kept the price it was paid on.
        DB::table('partner_storefront_profit_lines')->whereIn('order_item_id', $order->items()->pluck('id'))->update(['wholesale_unit_price' => null]);

        $row = profitRepairRow(profitRepairRun(), $order);

        expect($row['classification'])->toBe('unresolved')
            ->and($row['reasons'])->toContain('missing_wholesale_snapshot')
            ->and($row['effects'])->toBe(['credited' => '0.00', 'debited' => '0.00', 'owed' => '0.00'])
            ->and(profitRepairNet($order))->toBe('1200.00');
    });

    it('leaves an order unresolved when its frozen figures do not add up to what the customer paid', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $order);
        DB::statement('ALTER TABLE orders DISABLE TRIGGER USER');
        // The order's own figures still add up, but no longer to its lines.
        DB::table('orders')->where('id', $order->id)->update(['subtotal' => '2650.00', 'total' => '2750.00']);
        DB::statement('ALTER TABLE orders ENABLE TRIGGER USER');

        $row = profitRepairRow(profitRepairRun(), $order);

        expect($row['classification'])->toBe('unresolved')
            ->and($row['reasons'])->toContain('missing_frozen_selling_price');
    });

    it('never moves one Partner\'s correction through another Partner\'s Wallet', function () {
        $first = profitRepairPartner();
        $second = profitRepairPartner();
        $mine = profitRepairOrder($first, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        $theirs = profitRepairOrder($second, [['qty' => 1, 'unit' => '2600.00', 'cost' => '1500.00']], delivery: '100.00');
        profitRepairCreditUnder(profitRepairDeliveryOnTop(), $mine, $theirs);

        $result = profitRepairRun(extra: ['account' => $first['account']->public_id]);

        expect(collect($result['rows'])->pluck('order')->all())->toBe([$mine->reference])
            ->and(profitRepairWallet($first)->total->toDecimal())->toBe('1100.00')
            ->and(profitRepairWallet($second)->total->toDecimal())->toBe('1200.00')
            ->and(WalletTransaction::query()->where('idempotency_key', RepairStorefrontProfitDistributions::keyFor($mine))->value('business_account_id'))->toBe($first['account']->id);

        profitRepairRun(extra: ['website' => $second['website']->public_id]);

        expect(profitRepairWallet($first)->total->toDecimal())->toBe('1100.00')
            ->and(profitRepairWallet($second)->total->toDecimal())->toBe('1100.00')
            ->and(profitRepairLedgerClean($first))->toBeTrue()
            ->and(profitRepairLedgerClean($second))->toBeTrue();
    });

    it('refuses an export path outside private storage', function () {
        $this->artisan('storefront-profit:repair-distributions', ['--export' => '../../etc/report'])->assertFailed();
    });
});

/** The code before wholesale-snapshot-v2 settled ORD-261125-74K2ZD4X on its ৳350 base cost: ৳130 too much. */
function profitRepairOnBaseCost(): Closure
{
    return function (array $totals): array {
        $base = Money::fromDecimal('350.00', Currency::BDT);
        $totals['cost'] = $base;
        $totals['profit'] = $totals['selling']->minus($totals['delivery'])->minus($totals['tax'])->minus($totals['fees'])->minus($base);
        $totals['banij_receivable'] = $base->plus($totals['delivery']);

        return $totals;
    };
}

describe('ORD-261125-74K2ZD4X: ৳650 goods + ৳130 delivery = ৳780, base cost ৳350, calculated wholesale ৳480', function () {
    it('settles on the frozen calculated wholesale price: Partner ৳170, Banij ৳610', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '650.00', 'cost' => '480.00', 'legacy_cost' => '350.00', 'wholesale' => '480.00']], delivery: '130.00');

        $totals = app(StorefrontProfitCalculator::class)->totals($order, app(StorefrontProfitCalculator::class)->lines($order));

        expect($order->total->toDecimal())->toBe('780.00')
            ->and($totals['selling']->toDecimal())->toBe('780.00')
            ->and($totals['cost']?->toDecimal())->toBe('480.00')
            ->and($totals['profit']?->toDecimal())->toBe('170.00')
            ->and($totals['banij_receivable']?->toDecimal())->toBe('610.00');
    });

    it('never settles an older line on its stored figure: unresolved until a reviewed backfill', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '650.00', 'cost' => '350.00', 'wholesale' => null]], delivery: '130.00', deliveredDaysAgo: 0);
        profitRepairCreditUnder(profitRepairOnBaseCost(), $order);

        $row = profitRepairRow(profitRepairRun(), $order);

        expect($row['failure'])->toBeNull()
            ->and($row['classification'])->toBe('unresolved')
            ->and($row['reasons'])->toContain('missing_wholesale_snapshot')
            ->and(profitRepairOf($order)->status)->not->toBe(StorefrontProfitStatus::Released)
            ->and(profitRepairOf($order)->profit_amount)->toBeNull();
    });

    it('rebuilds a pending ৳300 to ৳170 before release, with no Wallet transaction, once', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '650.00', 'cost' => '350.00', 'wholesale' => null]], delivery: '130.00', deliveredDaysAgo: 0);
        profitRepairCreditUnder(profitRepairOnBaseCost(), $order);
        expect(profitRepairOf($order)->profit_amount?->toDecimal())->toBe('300.00')
            ->and(profitRepairOf($order)->status)->toBe(StorefrontProfitStatus::Holding);
        $transactions = WalletTransaction::query()->count();

        $this->artisan('storefront-profit:repair-distributions', [
            '--apply' => true, '--backfill-wholesale' => $order->reference.':480.00',
            '--reason' => 'Calculated wholesale price checked against the product pricing on 25 Nov', '--reference' => 'FIN-2026-11-29',
        ])->assertSuccessful();
        $second = profitRepairRun();

        expect(profitRepairOf($order)->profit_amount?->toDecimal())->toBe('170.00')
            ->and(profitRepairOf($order)->breakdown['banij_receivable'])->toBe('610.00')
            ->and(profitRepairOf($order)->status)->toBe(StorefrontProfitStatus::Holding)
            ->and(WalletTransaction::query()->count())->toBe($transactions)
            ->and(DB::table('storefront_profit_repair_items')->where('order_id', $order->id)->value('classification'))->toBe('pending_recalculated')
            ->and(profitRepairRow($second, $order)['classification'])->toBe('already_correct');
    });

    it('refuses a backfill above what the line sold for, and corrects a wrong one by a new row that keeps the old', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '650.00', 'cost' => '350.00', 'wholesale' => null]], delivery: '130.00', deliveredDaysAgo: 0);
        profitRepairCreditUnder(profitRepairOnBaseCost(), $order);
        $repair = app(RepairStorefrontProfitDistributions::class);
        $why = 'Calculated wholesale price checked against the product pricing';

        expect(fn () => $repair->backfill($order->reference, '1200.00', $why, 'FIN-1', apply: true))
            ->toThrow(InvalidArgumentException::class, 'above what');
        expect(DB::table('order_item_wholesale_backfills')->count())->toBe(0);

        // Recorded anyway, wrongly: the profit goes below zero and would be owed
        // when its 24 hours end (D86); put right before then, nothing is charged.
        $repair->backfill($order->reference, '1200.00', $why, 'FIN-1', apply: true, allowLoss: true);
        profitRepairRun();
        expect(profitRepairOf($order)->status)->toBe(StorefrontProfitStatus::Holding)
            ->and(profitRepairOf($order)->status_reason)->toBe('wholesale_shortfall');

        $done = $repair->backfill($order->reference, '480.00', 'The 1200.00 was a placeholder; 480.00 is the price list figure', 'FIN-2', apply: true);
        profitRepairRun();

        $rows = DB::table('order_item_wholesale_backfills')->orderBy('id')->get();
        expect($done['corrected'])->toBeTrue()
            ->and($rows)->toHaveCount(2)
            ->and((string) $rows[0]->unit_price)->toBe('1200.00')
            ->and($rows[1]->supersedes_id)->toBe($rows[0]->id)
            ->and(profitRepairOf($order)->profit_amount?->toDecimal())->toBe('170.00')
            ->and(profitRepairOf($order)->status)->toBe(StorefrontProfitStatus::Holding);

        // The same figure again records nothing.
        expect($repair->backfill($order->reference, '480.00', $why, 'FIN-2', apply: true)['recorded'])->toBeFalse()
            ->and(DB::table('order_item_wholesale_backfills')->count())->toBe(2);
    });

    it('backfills each line of an order with several lines older than the snapshot, all or none', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [
            ['qty' => 1, 'unit' => '650.00', 'cost' => '350.00', 'wholesale' => null],
            ['qty' => 1, 'unit' => '300.00', 'cost' => '100.00', 'wholesale' => null],
        ], delivery: '130.00', deliveredDaysAgo: 0);
        profitRepairCreditUnder(profitRepairOnBaseCost(), $order);
        $why = ['--reason' => 'Calculated wholesale prices checked against the price list', '--reference' => 'FIN-3', '--order' => $order->reference, '--apply' => true];

        $this->artisan('storefront-profit:repair-distributions', ['--backfill-wholesale' => [$order->reference.':480.00'], ...$why])->assertFailed();
        // A bad second figure leaves the good first one unwritten too.
        $this->artisan('storefront-profit:repair-distributions', ['--backfill-wholesale' => [$order->reference.':1:480.00', $order->reference.':2:900.00'], ...$why])->assertFailed();
        expect(DB::table('order_item_wholesale_backfills')->count())->toBe(0);

        $this->artisan('storefront-profit:repair-distributions', ['--backfill-wholesale' => [$order->reference.':1:480.00', $order->reference.':2:200.00'], ...$why])->assertSuccessful();

        expect(DB::table('order_item_wholesale_backfills')->count())->toBe(2)
            ->and(profitRepairOf($order)->profit_amount?->toDecimal())->toBe('270.00')
            ->and(profitRepairOf($order)->status)->toBe(StorefrontProfitStatus::Holding);
    });

    it('refuses to correct a backfill once the profit has been credited', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '650.00', 'cost' => '350.00', 'wholesale' => null]], delivery: '130.00');
        profitRepairCreditUnder(profitRepairOnBaseCost(), $order);
        $repair = app(RepairStorefrontProfitDistributions::class);

        $repair->backfill($order->reference, '480.00', 'Calculated wholesale price checked against the product pricing', 'FIN-1', apply: true);

        expect(fn () => $repair->backfill($order->reference, '400.00', 'A different figure after the credit', 'FIN-2', apply: true))
            ->toThrow(InvalidArgumentException::class, 'already credited');
    });

    it('debits a released ৳300 by ৳130, once, and a second apply has no effect', function () {
        $partner = profitRepairPartner();
        $order = profitRepairOrder($partner, [['qty' => 1, 'unit' => '650.00', 'cost' => '350.00', 'wholesale' => null]], delivery: '130.00');
        profitRepairCreditUnder(profitRepairOnBaseCost(), $order);
        expect(profitRepairNet($order))->toBe('300.00');

        app(RepairStorefrontProfitDistributions::class)->backfill($order->reference, '480.00', 'Calculated wholesale price checked against the product pricing', 'FIN-1', apply: true);
        $first = profitRepairRun();
        $second = profitRepairRun();

        expect(profitRepairRow($first, $order)['effects'])->toBe(['credited' => '0.00', 'debited' => '130.00', 'owed' => '0.00'])
            ->and(WalletTransaction::query()->where('idempotency_key', 'storefront-profit-formula-restatement:'.$order->public_id.':wholesale-snapshot-v2')->count())->toBe(1)
            ->and(profitRepairNet($order))->toBe('170.00')
            ->and($second['counts']['total_wallet_debit'])->toBe('0.00')
            ->and($second['counts']['total_wallet_credit'])->toBe('0.00')
            ->and($second['counts']['total_owed'])->toBe('0.00')
            ->and(profitRepairLedgerClean($partner))->toBeTrue();
    });
});

/** Units that came back and were received, as a completed return. */
function profitRepairReturn(Order $order, int $quantity): void
{
    $item = $order->items()->firstOrFail();
    $id = DB::table('order_returns')->insertGetId([
        'public_id' => (string) Str::ulid(), 'reference' => 'RT-'.Str::upper(Str::random(8)), 'order_id' => $order->id,
        'business_account_id' => $order->business_account_id, 'website_id' => $order->website_id, 'source' => 'staff',
        'status' => 'completed', 'reason' => 'Refused at the door', 'requested_at' => now(), 'received_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('order_return_items')->insert([
        'public_id' => (string) Str::ulid(), 'order_return_id' => $id, 'order_item_id' => $item->id, 'quantity' => $quantity,
        'approved_quantity' => $quantity, 'received_quantity' => $quantity, 'created_at' => now(), 'updated_at' => now(),
    ]);
}
