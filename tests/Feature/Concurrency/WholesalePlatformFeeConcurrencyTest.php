<?php

use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\ChangeOrderPaymentMethod;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PayOrderFromWallet;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
 * The Platform fee on a wholesale order with several processes after it at once, for real
 * (D140): forked workers on a connection whose writes commit. Whoever gets there first,
 * the fee is taken once, given back once, and is always the order's own.
 */

beforeEach(function () {
    config()->set('database.connections.wholesale_fee_race', config('database.connections.pgsql'));
    config()->set('database.default', 'wholesale_fee_race');
});

/** @param  Closure(int): void  $work */
function wholesaleFeeRace(int $count, Closure $work): void
{
    DB::purge('wholesale_fee_race');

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

function wholesaleFeeLedgerProblems(): array
{
    return app(VerifyLedgerIntegrity::class)->problemsFor(Wallet::query()->where('business_account_id', test()->account->id)->sole());
}

it('takes the fee once however many callbacks confirm the payment, and gives it back once however many people cancel', function () {
    wholesaleFeeWorld();
    wholesaleFeeCart();
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();
    [$orderId, $paymentId, $staffId] = [$order->id, $order->payment_id, $this->admin->id];
    $this->gateway['tran_id'] = $order->payment->reference;
    $this->gateway['currency_amount'] = '5250.00';

    wholesaleFeeRace(6, fn (int $worker) => $worker % 2 === 0
        ? app(SettlePayment::class)->handle(Payment::query()->findOrFail($paymentId), 'val-1')
        : app(ConfirmOrderPayment::class)->handle(Payment::query()->findOrFail($paymentId)));

    // Whatever lost its race is caught up by the next minute's sweep.
    app(ConfirmOrderPayment::class)->handle(Payment::query()->findOrFail($paymentId));

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00']);

    wholesaleFeeRace(4, fn () => app(CancelPaidWholesaleOrder::class)->handleByStaff(Order::query()->findOrFail($orderId), User::query()->findOrFail($staffId), 'The business asked for it.'));

    expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
        ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00', 'refunded cancelled 150.00 on 5000.00'])
        ->and(wholesaleFeeWallet())->toBe('5250.00')
        ->and(wholesaleFeeLedgerProblems())->toBe([]);
});

it('keeps the fee with the one change that was made of several saved at once', function () {
    wholesaleFeeWorld(wallet: '12000.00');
    $order = wholesaleFeePaid();
    [$orderId, $staffId, $lineId] = [$order->id, $this->admin->id, $order->items()->sole()->id];

    wholesaleFeeRace(4, function (int $worker) use ($orderId, $staffId, $lineId): void {
        $order = Order::query()->findOrFail($orderId);
        $amendment = wholesaleFeeAmendment($order, [[$order->allItems()->findOrFail($lineId), [6, 12, 14, 8][$worker]]]);

        app(AmendWholesaleOrder::class)->handle(User::query()->findOrFail($staffId), $order, $amendment);
    });

    expect(OrderRevision::query()->where('order_id', $orderId)->count())->toBe(1)
        ->and(platformFeeEntries($order))->toHaveCount(2)
        ->and($order->refresh()->platform_fee->toDecimal())->toBe($order->subtotal->percentage('3.00')->toDecimal())
        ->and(bcadd(wholesaleFeeWallet(), $order->total->toDecimal(), 2))->toBe('12000.00');
    wholesaleFeeAddsUp($order);
});

it('pays an order at its own total or closes it with nothing taken, when the rate changes as people go to pay it', function () {
    wholesaleFeeWorld(wallet: '6000.00');
    wholesaleFeeCart();
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $this->gateway['status'] = 'PENDING';
    [$orderId, $staffId, $ownerId] = [wholesaleFeeOrder()->id, $this->admin->id, $this->account->owner_id];

    wholesaleFeeRace(5, function (int $worker) use ($orderId, $staffId, $ownerId): void {
        if ($worker === 0) {
            app(ChangePlatformFeeRates::class)->handle(User::query()->findOrFail($staffId), ['wholesale' => ['enabled' => true, 'percent' => '4']]);

            return;
        }

        app(ChangeOrderPaymentMethod::class)->handle(Order::query()->findOrFail($orderId), 'wallet');
        app(PayOrderFromWallet::class)->handle(Order::query()->findOrFail($orderId), User::query()->findOrFail($ownerId));
    });

    $order = Order::query()->findOrFail($orderId);
    $paid = $order->status === OrderStatus::Paid;

    expect($paid || $order->status === OrderStatus::Cancelled || $order->status === OrderStatus::PaymentPending)->toBeTrue()
        ->and(wholesaleFeeTotals($order))->toContain('fee 150.00, total 5250.00')
        ->and(platformFeeEntries($order))->toBe($paid ? ['collected settled 150.00 on 5000.00'] : [])
        ->and(wholesaleFeeWallet())->toBe($paid ? '750.00' : '6000.00')
        ->and(RefundRequest::query()->exists())->toBeFalse()
        ->and(wholesaleFeeLedgerProblems())->toBe([]);
});
