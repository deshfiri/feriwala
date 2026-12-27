<?php

use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\PlatformFee\Models\PlatformFeeRate;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Models\Wallet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
 * The Platform fee with several processes after it at once, for real (D140):
 * forked workers on a connection whose writes commit. Whoever gets there first,
 * the fee is taken once and given back once, and nobody's change of a rate is
 * lost or written twice.
 */

beforeEach(function () {
    config()->set('database.connections.platform_fee_race', config('database.connections.pgsql'));
    config()->set('database.default', 'platform_fee_race');
    platformFeeWorld();
});

/** @param  Closure(int): void  $work */
function platformFeeRace(int $count, Closure $work): void
{
    DB::purge('platform_fee_race');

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

it('takes the fee once and gives it back once, however many workers pay the profit and follow the return', function () {
    $orderId = platformFeeDeliver(platformFeeOrder())->id;
    $at = CarbonImmutable::parse('2026-11-02 10:00:00');
    $this->travelTo($at);

    platformFeeRace(6, fn (int $worker) => $worker % 2 === 0
        ? app(ReleaseDueStorefrontProfits::class)->handle($at)
        : app(SettleStorefrontProfit::class)->sync(Order::query()->findOrFail($orderId)));

    $order = Order::query()->findOrFail($orderId);

    expect(platformFeeBalance())->toBe('390.00')
        ->and(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00']);

    // Everything came back, and nothing has followed the return yet.
    platformFeeReturn($order, 1, follow: false);

    platformFeeRace(6, fn () => app(SettleStorefrontProfit::class)->sync(Order::query()->findOrFail($orderId)));

    expect(platformFeeBalance())->toBe('0.00')
        ->and(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00', 'refunded returned 10.00 on 1000.00'])
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor(Wallet::query()->where('business_account_id', $this->account->id)->sole()))->toBe([]);
});

it('pays every order wholly at one rate when the rate is changed while they are being paid', function () {
    $orders = collect(range(1, 8))->map(fn () => platformFeeDeliver(platformFeeOrder()));
    $adminId = $this->admin->id;
    $at = CarbonImmutable::parse('2026-11-02 10:00:00');
    $this->travelTo($at);

    platformFeeRace(6, function (int $worker) use ($adminId, $at): void {
        if ($worker % 2 === 0) {
            app(ReleaseDueStorefrontProfits::class)->handle($at);

            return;
        }

        foreach (range(1, 4) as $step) {
            app(ChangePlatformFeeRates::class)->handle(User::query()->findOrFail($adminId), ['partner_cod' => ['enabled' => true, 'percent' => (string) ($worker + $step)]]);
        }
    });

    // Whatever lost a race is paid by the next minute's sweep.
    app(ReleaseDueStorefrontProfits::class)->handle($at->addMinute());

    foreach ($orders as $order) {
        $fee = $order->refresh()->platformFee;
        $profit = platformFeeProfit($order);
        $taken = platformFeeTaka('1000.00')->percentage($fee->percent);

        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and($profit->breakdown['platform_fee_percent'])->toBe($fee->percent)
            ->and($profit->released_amount->toDecimal())->toBe(platformFeeTaka('400.00')->minus($taken)->toDecimal())
            ->and(platformFeeEntries($order))->toBe(["collected settled {$taken->toDecimal()} on 1000.00"]);
    }

    expect(app(VerifyLedgerIntegrity::class)->problemsFor(Wallet::query()->where('business_account_id', $this->account->id)->sole()))->toBe([]);
});

it('gives every change of a rate a version of its own when several people save at once, and one save sent twice writes once', function () {
    $adminId = $this->admin->id;
    $save = fn (string $percent) => app(ChangePlatformFeeRates::class)->handle(User::query()->findOrFail($adminId), ['partner_cod' => ['enabled' => true, 'percent' => $percent]]);

    platformFeeRace(3, fn (int $worker) => $save((string) ($worker + 2)));

    $versions = PlatformFeeRate::query()->where('category', 'partner_cod')->orderBy('version')->get();

    expect($versions->pluck('version')->all())->toBe([1, 2, 3, 4])
        ->and($versions->pluck('percent')->sort()->values()->all())->toBe(['1.00', '2.00', '3.00', '4.00']);

    platformFeeRace(4, fn () => $save('7.50'));

    expect(PlatformFeeRate::query()->where('category', 'partner_cod')->where('version', '>', 4)->pluck('percent')->all())->toBe(['7.50']);
});
