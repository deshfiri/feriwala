<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Inventory\PartnerStockCostLots;
use App\Domain\Order\Actions\ReconcileStorefrontHistory;
use App\Domain\Order\Actions\RepairStorefrontProfitDistributions;
use App\Domain\Order\Data\StorefrontProfitRepairOptions;
use App\Domain\Order\Data\StorefrontReconciliationOptions;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Two repair workers at once, for real (D40, 2026-11-29): forked processes on a
 * connection whose writes commit, both running `--apply` over the same order an
 * older formula over-credited. One compensating debit, never two.
 */
beforeEach(function () {
    config()->set('database.connections.repair_race', config('database.connections.pgsql'));
    config()->set('database.default', 'repair_race');
    Storage::fake('local');

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    $this->website = Website::factory()->active()->forAccount($this->account)->create();
    $this->wallet = app(OpenWallet::class)->handle($this->account);
});

afterEach(function () {
    // What the race committed outlives the test. These tables refuse deletion
    // by design, and this is the one place allowed to reach past that.
    $tables = [
        'storefront_profit_repair_items', 'storefront_profit_repair_runs', 'storefront_reconciliation_items', 'storefront_reconciliation_runs',
        'partner_storefront_profit_reversals', 'partner_storefront_profit_top_ups', 'partner_storefront_profit_lines', 'partner_storefront_profits',
        'order_proceeds_settlements', 'wallet_transaction_events', 'ledger_entries', 'wallet_transactions', 'wallets',
    ];

    foreach ($tables as $table) {
        DB::statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
    }

    $orders = DB::table('orders')->where('business_account_id', $this->account->id)->pluck('id');
    $profits = DB::table('partner_storefront_profits')->where('business_account_id', $this->account->id)->pluck('id');
    DB::table('storefront_profit_repair_items')->whereIn('order_id', $orders)->delete();
    DB::table('storefront_profit_repair_runs')->whereNotIn('id', DB::table('storefront_profit_repair_items')->select('storefront_profit_repair_run_id'))->delete();
    DB::table('storefront_reconciliation_items')->whereIn('order_id', $orders)->delete();
    DB::table('storefront_reconciliation_runs')->whereNotIn('id', DB::table('storefront_reconciliation_items')->select('storefront_reconciliation_run_id'))->delete();
    DB::table('partner_storefront_profit_reversals')->whereIn('partner_storefront_profit_id', $profits)->delete();
    DB::table('partner_storefront_profit_top_ups')->whereIn('partner_storefront_profit_id', $profits)->delete();
    DB::table('partner_storefront_profit_lines')->whereIn('partner_storefront_profit_id', $profits)->delete();
    DB::table('partner_storefront_profits')->whereIn('id', $profits)->delete();
    DB::table('order_proceeds_settlements')->where('business_account_id', $this->account->id)->delete();
    DB::table('wallet_transaction_events')->where('wallet_id', $this->wallet->id)->delete();
    DB::table('ledger_entries')->where('wallet_id', $this->wallet->id)->delete();
    DB::table('wallet_transactions')->where('wallet_id', $this->wallet->id)->delete();
    DB::table('wallets')->where('id', $this->wallet->id)->delete();

    foreach ($tables as $table) {
        DB::statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
    }
});

function profitRepairRace(int $count, Closure $work): void
{
    DB::purge('repair_race');

    // A forked worker must not share the parent's Redis sockets (lock replies).
    foreach (array_keys(array_diff_key((array) config('database.redis'), array_flip(['client', 'options', 'clusters']))) as $connection) {
        Redis::purge((string) $connection);
    }

    $startAt = microtime(true) + 0.3;
    $pids = [];

    for ($worker = 0; $worker < $count; $worker++) {
        $pid = pcntl_fork();
        expect($pid)->not->toBe(-1);

        if ($pid === 0) {
            usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));

            try {
                $work($worker);
            } catch (Throwable) {
                // Losing a race is an expected outcome; the database says what happened.
            }

            posix_kill(posix_getpid(), SIGKILL);
        }

        $pids[] = $pid;
    }

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
}

it('debits once when two workers repair the same over-credited order', function () {
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $payment = Payment::create([
        'business_account_id' => $this->account->id, 'purpose' => PaymentPurpose::WebsiteOrder, 'status' => PaymentStatus::Paid,
        'currency_code' => 'BDT', 'amount' => $money('2700.00'), 'gateway' => 'sslcommerz', 'gateway_reference' => 'prr-'.Str::random(8),
        'completed_at' => now()->subDays(4), 'gateway_ownership' => GatewayOwnership::Platform, 'funds_destination' => 'platform', 'website_id' => $this->website->id,
    ]);
    $customer = WebsiteCustomer::create(['website_id' => $this->website->id, 'mobile' => '+88017'.random_int(10000000, 99999999), 'name' => 'Race customer']);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    $order = Order::create([
        'source' => OrderSource::Website, 'status' => OrderStatus::Paid->value, 'business_account_id' => $this->account->id,
        'website_id' => $this->website->id, 'website_customer_id' => $customer->id, 'storefront_order_reference' => 'SF-PRR-'.Str::upper(Str::random(5)),
        'idempotency_key' => (string) Str::uuid(), 'billing_address' => $address, 'shipping_address' => $address, 'payment_id' => $payment->id,
        'account_type' => AccountType::NonConditional, 'customer' => ['contact_name' => 'Race', 'mobile' => '01700000000'], 'currency_code' => 'BDT',
        'subtotal' => $money('2600.00'), 'discount' => $money('0.00'), 'delivery' => $money('100.00'), 'tax' => $money('0.00'), 'tax_included' => $money('0.00'),
        'total' => $money('2700.00'), 'placed_at' => now()->subDays(5),
    ]);
    $order->items()->create([
        'line_number' => 1, 'sku' => 'PRR-'.Str::upper(Str::random(5)), 'product_name' => 'Race product', 'quantity' => 1, 'currency_code' => 'BDT',
        'unit_price' => $money('2600.00'), 'line_subtotal' => $money('2600.00'), 'discount' => $money('0.00'), 'tax' => $money('0.00'),
        'tax_included' => $money('0.00'), 'line_total' => $money('2600.00'), 'product_cost' => $money('1500.00'), 'calculated_wholesale_unit_price' => $money('1500.00'),
    ]);
    $at = CarbonImmutable::now()->subDays(3);
    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'history', at: $at), OrderStatusChangeSource::Staff);
    }

    // Credited by the 2026-11-28 code: ৳1,100 + the ৳100 delivery charge.
    app()->bind(StorefrontProfitCalculator::class, fn ($app) => new class($app->make(PartnerStockCostLots::class), $app->make(WholesalePriceResolver::class)) extends StorefrontProfitCalculator
    {
        public function totals(Order $order, array $lines, ?int $formula = null, ?Money $codAdjustment = null): array
        {
            $totals = parent::totals($order, $lines, $formula, $codAdjustment);
            $totals['profit'] = $totals['profit']?->plus($totals['delivery']);

            return $totals;
        }
    });
    app(ReconcileStorefrontHistory::class)->run(new StorefrontReconciliationOptions(apply: true, order: $order->reference, courierApi: false, retryBaseMilliseconds: 0, pauseMilliseconds: 0));
    app()->offsetUnset(StorefrontProfitCalculator::class);
    expect(Wallet::query()->findOrFail($this->wallet->id)->total->toDecimal())->toBe('1200.00');

    profitRepairRace(2, fn () => app(RepairStorefrontProfitDistributions::class)->run(new StorefrontProfitRepairOptions(apply: true, order: $order->reference)));

    $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole();

    expect($profit->reversals()->count())->toBe(1)
        ->and(WalletTransaction::query()->where('idempotency_key', RepairStorefrontProfitDistributions::keyFor($order))->count())->toBe(1)
        ->and(DB::table('storefront_profit_repair_items')->where('order_id', $order->id)->whereNotNull('idempotency_key')->count())->toBe(1)
        ->and(Wallet::query()->findOrFail($this->wallet->id)->total->toDecimal())->toBe('1100.00')
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor(Wallet::query()->findOrFail($this->wallet->id)))->toBe([]);
});
