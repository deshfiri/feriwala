<?php

use App\Domain\Billing\Actions\SettleLatePayments;
use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Actions\SettlePaymentManually;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\InitiateOrderPayment;
use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
 * Money that arrives after its order is over (D146), with several processes after it at
 * once, for real: forked workers on a connection whose writes commit. However they
 * interleave, it goes back once, and an order that is taken back is never also refunded.
 */

beforeEach(function () {
    config()->set('database.connections.late_payment_race', config('database.connections.pgsql'));
    config()->set('database.default', 'late_payment_race');
});

afterEach(function () {
    config()->set('cache.default', 'array');
});

/** @param  Closure(int): void  $work */
function latePaymentRace(int $count, Closure $work): void
{
    DB::purge('late_payment_race');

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

it('gives it back to the wallet once, however many callbacks, sweeps and staff meet', function () {
    wholesaleFeeWorld();
    wholesaleFeeCart();
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();
    [$paymentId, $staffId] = [$order->payment_id, $this->admin->id];
    $this->gateway['tran_id'] = $order->payment->reference;
    $this->gateway['currency_amount'] = '5250.00';
    $this->travelTo($order->payment->expires_at->addMinutes(2));

    // Each worker's lock is its own here, so the database alone has to keep it to one.
    latePaymentRace(8, fn (int $worker) => match ($worker % 4) {
        0 => app(SettlePayment::class)->handle(Payment::query()->findOrFail($paymentId), 'val-1'),
        1 => app(ExpireUnpaidOrders::class)->handle(),
        2 => app(SettleLatePayments::class)->handle(),
        default => app(SettlePaymentManually::class)->handle(Payment::query()->findOrFail($paymentId), User::query()->findOrFail($staffId), 'val-1', 'The bank shows the money.', override: true, passwordConfirmed: true, twoFactorEnabled: true),
    });

    // Whatever lost its race is caught up by the next callback and sweep.
    app(SettlePayment::class)->handle(Payment::query()->findOrFail($paymentId), 'val-1');
    app(SettleLatePayments::class)->handle();

    expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
        ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($order->payment->late_money_waiting_at)->toBeNull()
        ->and(RefundRequest::query()->where('payment_id', $paymentId)->count())->toBe(1)
        ->and(wholesaleFeeWallet())->toBe('5250.00')
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor(Wallet::query()->where('business_account_id', $this->account->id)->sole()))->toBe([]);
});

it('pays an order that is taken back or refunds one that is not, never both', function () {
    // The payment's lock lives in the cache: the workers share one, as they do in production.
    config()->set('cache.default', 'redis');
    partnerCheckoutWorld(withPartnerGateway: false);
    $order = partnerCheckoutPlace();
    app(InitiateOrderPayment::class)->handle($order);
    $payment = $order->refresh()->payment;
    $payment->forceFill(['expires_at' => now()->subMinutes(2)])->save();
    app(ExpireUnpaidOrders::class)->handle();
    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);
    $valId = partnerCheckoutPays($payment);
    [$orderId, $paymentId, $staffId] = [$order->id, $payment->id, $this->admin->id];

    latePaymentRace(4, fn (int $worker) => $worker % 2 === 0
        ? app(SettlePayment::class)->handle(Payment::query()->findOrFail($paymentId), $valId)
        : app(ReinstateCancelledOrder::class)->handle(Order::query()->findOrFail($orderId), User::query()->findOrFail($staffId), 'Cancelled by mistake.'));

    app(SettlePayment::class)->handle(Payment::query()->findOrFail($paymentId), $valId);
    app(SettleLatePayments::class)->handle();

    $order->refresh();
    $refunds = RefundRequest::query()->where('payment_id', $paymentId)->count();

    expect($order->payment->refresh()->status)->toBe(PaymentStatus::Paid)
        ->and([$order->paid_at !== null, $order->status === OrderStatus::RefundPending, $refunds])
        ->toBeIn([[true, false, 0], [false, true, 1]]);
});
