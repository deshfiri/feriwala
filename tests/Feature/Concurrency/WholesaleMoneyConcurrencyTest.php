<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\FinishWholesaleChange;
use App\Domain\Order\Actions\OpenWholesaleChange;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Domain\Order\Enums\WholesaleChangeMethod;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Events\WalletCredited;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
 * The money of a wholesale order and of a payable, with several processes after
 * it at once, for real (D70, D71): forked workers on a connection whose writes
 * commit. Whoever wins, every Taka is in one place and taken once.
 */

require_once __DIR__.'/../Orders/WholesaleOpsFixtures.php';

beforeEach(function () {
    config()->set('database.connections.wholesale_money_race', config('database.connections.pgsql'));
    config()->set('database.default', 'wholesale_money_race');
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'race-1']));

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = websiteTestAccount(extra: [PackageFeature::WholesaleEnabled->value => '1']);
    testBillingAddress($this->account);
    $this->stock = wholesaleOpsStock();
    $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('500.00')])->save();
    $this->order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 10));
    $this->wallet = websiteTestWallet($this->account, '0.00');
});

afterEach(function () {
    // What the race committed outlives the test. These tables refuse deletion by
    // design, and a race test is the one place allowed to reach past that.
    $tables = ['partner_payable_entries', 'partner_payables', 'wholesale_change_requests', 'wallet_transaction_events', 'ledger_entries', 'wallet_transactions', 'wallets'];
    $wallet = $this->wallet->id;
    $account = $this->account->id;

    foreach ($tables as $table) {
        DB::statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
    }

    DB::table('partner_payable_entries')->whereIn('partner_payable_id', DB::table('partner_payables')->where('business_account_id', $account)->select('id'))->delete();
    DB::table('partner_payables')->where('business_account_id', $account)->delete();
    DB::table('wholesale_change_requests')->where('business_account_id', $account)->delete();
    DB::table('wallet_transaction_events')->where('wallet_id', $wallet)->delete();
    DB::table('ledger_entries')->where('wallet_id', $wallet)->delete();
    DB::table('wallet_transactions')->where('wallet_id', $wallet)->delete();
    DB::table('wallets')->where('id', $wallet)->delete();

    foreach ($tables as $table) {
        DB::statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
    }
});

function wholesaleMoneyRace(int $count, Closure $work): void
{
    DB::purge('wholesale_money_race');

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

/** Money arrives; nothing is taken from it yet. */
function wholesaleMoneyFund(string $amount): void
{
    Event::fakeFor(fn () => app(WalletService::class)->credit(
        test()->wallet->refresh(), LedgerTransactionType::TopUpCredit, Money::fromDecimal($amount),
        new PostingContext(source: 'test', description: 'Money arrives', idempotencyKey: 'race-fund-'.Str::random(8)),
    ), [WalletCredited::class]);
}

function wholesaleMoneyAmendment(Order $order, int $quantity, string $key): OrderAmendment
{
    return new OrderAmendment(
        details: new OrderDetailsRevision([], [], [], null, false, 'Several people changed it at once.', null, 0, $key),
        lines: [['id' => $order->items()->firstOrFail()->public_id, 'sku' => null, 'quantity' => $quantity, 'unit_price' => null]],
        discount: null,
        delivery: null,
        passwordConfirmed: true,
        twoFactorEnabled: true,
    );
}

it('takes what is owed once when the sweep, a credit and the Partner reach for it together', function () {
    DB::transaction(fn () => app(PartnerPayables::class)->raise($this->order, Money::fromDecimal('100.00'), ['lines' => []]));
    wholesaleMoneyFund('150.00');
    [$accountId, $ownerId] = [$this->account->id, $this->account->owner->id];

    wholesaleMoneyRace(6, fn (int $worker) => match ($worker % 3) {
        0 => app(RecoverOutstandingCharges::class)->handle($accountId),
        1 => app(PartnerPayables::class)->settleFromWallet(User::query()->findOrFail($ownerId), $accountId),
        default => app(RecoverOutstandingCharges::class)->handle(),
    });

    $payable = PartnerPayable::query()->where('business_account_id', $accountId)->sole();

    expect($payable->status)->toBe(PartnerPayableStatus::Paid)
        ->and($payable->entries()->count())->toBe(1)
        ->and($this->wallet->refresh()->total->toDecimal())->toBe('50.00')
        ->and(WalletTransaction::query()->where('wallet_id', $this->wallet->id)->where('type', LedgerTransactionType::PartnerPayableDebit->value)->count())->toBe(1)
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor($this->wallet))->toBe([]);
});

it('makes one of several changes saved at once, and charges for that one', function () {
    wholesaleMoneyFund('9000.00');
    [$orderId, $staffId] = [$this->order->id, $this->staff->id];

    wholesaleMoneyRace(3, function (int $worker) use ($orderId, $staffId) {
        $order = Order::query()->findOrFail($orderId);
        app(AmendWholesaleOrder::class)->handle(User::query()->findOrFail($staffId), $order, wholesaleMoneyAmendment($order, 11 + $worker, 'race-'.$worker));
    });

    $order = $this->order->refresh();
    $stock = $this->stock->refresh();

    expect(OrderRevision::query()->where('order_id', $orderId)->count())->toBe(1)
        ->and(bcadd($this->wallet->refresh()->total->toDecimal(), $order->total->toDecimal(), 2))->toBe('14100.00')
        ->and($stock->processing)->toBe((int) $order->items()->sum('quantity'))
        ->and($stock->available + $stock->processing + $stock->reserved)->toBe(50)
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor($this->wallet))->toBe([]);
});

it('loses and doubles nothing when a paid change lands while the order is cancelled', function () {
    $owner = $this->account->owner;

    try {
        app(OpenWholesaleChange::class)->handle($owner, $this->order, wholesaleMoneyAmendment($this->order, 15, 'race-paid'), WholesaleChangeMethod::Online, 'sslcommerz');
    } catch (OrderRevisionRefused) {
        // The gateway's page is not this test's business; the change is open either way.
    }

    $change = WholesaleChangeRequest::query()->where('order_id', $this->order->id)->sole();
    DB::table('payments')->where('id', $change->payment_id)->update(['status' => PaymentStatus::Paid->value, 'completed_at' => now(), 'settled_amount' => '2500.00', 'gateway_reference' => 'race-'.Str::random(6)]);
    [$orderId, $paymentId, $ownerId] = [$this->order->id, $change->payment_id, $owner->id];

    wholesaleMoneyRace(4, fn (int $worker) => $worker % 2 === 0
        ? app(FinishWholesaleChange::class)->paid(Payment::query()->findOrFail($paymentId))
        : app(CancelPaidWholesaleOrder::class)->handle(Order::query()->findOrFail($orderId), User::query()->findOrFail($ownerId), 'We no longer need it.'));
    app(FinishWholesaleChange::class)->catchUp();

    $order = $this->order->refresh();
    $held = $order->status === OrderStatus::Paid ? $order->total->toDecimal() : '0.00';

    // ৳5,100 paid when it was placed and ৳2,500 for the change: on the order or in the wallet.
    expect(bcadd($this->wallet->refresh()->total->toDecimal(), $held, 2))->toBe('7600.00')
        ->and(Payment::query()->where('purpose', PaymentPurpose::WholesaleAdjustment->value)->where('payable_id', $orderId)->count())->toBe(1)
        ->and($this->stock->refresh()->available + $this->stock->processing)->toBe(50)
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor($this->wallet))->toBe([]);
});
