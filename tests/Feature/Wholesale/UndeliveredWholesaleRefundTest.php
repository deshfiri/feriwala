<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Actions\DecideRefund;
use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Actions\RefundPaymentToWallet;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\Order;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Models\Wallet;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A wholesale order that was sent and never delivered, or only in part (D159): once staff
 * approve the refund and send it, the money is in the business's wallet, as when a paid
 * order is cancelled. What was paid online can be withdrawn; nothing goes back through a
 * gateway.
 *
 * Ten panjabis at ৳500, a ৳100 delivery and a 3% fee: ৳5,250 paid.
 */

/** Sent, not delivered, and its refund asked for. */
function undeliveredWholesaleRefundOf(Order $order): Order
{
    platformFeeShip($order);
    app(RecordDeliveryOutcome::class)->handle(test()->admin, $order->refresh(), new DeliveryOutcomeSubmission(outcome: DeliveryOutcome::FailedDelivery));
    app(RequestUndeliveredRefund::class)->handle(test()->admin, $order->refresh(), 'The business asked for its money back.');

    // From here on, whatever is asked of a gateway is seen.
    Http::swap(new Factory);
    Http::fake();

    return $order->refresh();
}

function undeliveredWholesaleWallet(): Wallet
{
    return Wallet::query()->where('business_account_id', test()->account->id)->sole();
}

it('puts what was paid online into the wallet as withdrawable money, once staff approve and send it', function () {
    wholesaleFeeWorld();
    $order = undeliveredWholesaleRefundOf(wholesaleFeePaid('sslcommerz'));
    $refund = RefundRequest::query()->sole();

    app(DecideRefund::class)->approve($refund, $this->admin, 'Agreed with the business.');

    // Approved is not paid.
    expect(undeliveredWholesaleWallet()->total->toDecimal())->toBe('0.00');

    app(ProcessRefund::class)->handle($refund->refresh(), $this->admin, passwordConfirmed: true, twoFactorEnabled: true);
    $wallet = undeliveredWholesaleWallet();

    expect($wallet->total->toDecimal())->toBe('5250.00')
        ->and($wallet->platform_credit->toDecimal())->toBe('0.00')
        ->and($wallet->availableForWithdrawal()->toDecimal())->toBe('5250.00')
        ->and($refund->refresh()->status)->toBe(RefundStatus::Processed)
        ->and($order->refresh()->payment->status)->toBe(PaymentStatus::Refunded)
        ->and($order->delivery_status)->toBe(OrderDeliveryStatus::Refunded)
        // Its Platform fee went back with it, in the same wallet entry.
        ->and(PlatformFeeEntry::query()->where('type', PlatformFeeEntry::REFUNDED)->sole()->walletTransaction->amount->toDecimal())->toBe('5250.00')
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor($wallet))->toBe([]);
    Http::assertNothingSent();

    // Pressed again, it is refused and nothing more goes in.
    expect(fn () => app(ProcessRefund::class)->handle($refund->refresh(), $this->admin, passwordConfirmed: true, twoFactorEnabled: true))->toThrow(Exception::class)
        ->and(undeliveredWholesaleWallet()->total->toDecimal())->toBe('5250.00');
});

it('returns the wallet\'s own part as it was spent, and the online part as withdrawable money', function () {
    wholesaleFeeWorld(wallet: '2000.00');
    $before = undeliveredWholesaleWallet()->platform_credit->toDecimal();
    wholesaleFeeCart();
    wholesaleFeePlace('sslcommerz', '2000.00')->assertSessionHasNoErrors();
    wholesaleFeeNotify(wholesaleFeeOrder()->payment)->assertOk();
    $order = undeliveredWholesaleRefundOf(wholesaleFeeOrder());

    RefundRequest::query()->get()->each(fn (RefundRequest $refund) => wholesaleFeeRefund($refund));

    expect(undeliveredWholesaleWallet()->total->toDecimal())->toBe('5250.00')
        ->and(undeliveredWholesaleWallet()->platform_credit->toDecimal())->toBe($before)
        ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Refunded)
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor(undeliveredWholesaleWallet()))->toBe([]);
    Http::assertNothingSent();
});

it('is sent from the refund\'s page and never recorded by hand, also for a gateway that takes no refunds', function () {
    wholesaleFeeWorld();
    $order = wholesaleFeePaid('sslcommerz');
    $order->payment->forceFill(['gateway' => 'eps'])->save();
    undeliveredWholesaleRefundOf($order);
    $refund = RefundRequest::query()->sole();
    $manager = testPlatformStaff(PlatformRole::PaymentManager);
    app(DecideRefund::class)->approve($refund, $this->admin);

    $this->actingAs($manager)->get(route('admin.refunds.show', $refund->public_id))->assertInertia(fn (Assert $page) => $page
        ->where('refund.to_wallet', true)
        ->where('can.send', true)
        ->where('can.record', false));

    $confirmed = fn () => $this->actingAs($manager)->withSession(['auth.password_confirmed_at' => time()]);

    $confirmed()->post(route('admin.refunds.record', $refund->public_id), ['how' => 'Sent by bKash to the business.'])->assertSessionHasErrors('how');
    expect($refund->refresh()->status)->toBe(RefundStatus::Approved);

    $confirmed()->post(route('admin.refunds.process', $refund->public_id), ['confirm' => '1'])->assertSessionHasNoErrors();
    expect($refund->refresh()->status)->toBe(RefundStatus::Processed)
        ->and(undeliveredWholesaleWallet()->availableForWithdrawal()->toDecimal())->toBe('5250.00');
});

it('pays once, even where the first try stopped half way', function () {
    wholesaleFeeWorld();
    undeliveredWholesaleRefundOf(wholesaleFeePaid('sslcommerz'));
    $refund = RefundRequest::query()->sole();
    app(DecideRefund::class)->approve($refund, $this->admin);

    // In the wallet, and stopped before the refund said so.
    app(RefundPaymentToWallet::class)->handle($refund->payment, $refund->refresh());
    app(ProcessRefund::class)->handle($refund->refresh(), $this->admin, passwordConfirmed: true, twoFactorEnabled: true);

    expect(undeliveredWholesaleWallet()->total->toDecimal())->toBe('5250.00')
        ->and($refund->refresh()->status)->toBe(RefundStatus::Processed);
});

it('puts what was paid for the items not kept of a partial delivery there too', function () {
    wholesaleFeeWorld();
    $order = wholesaleFeePaid('sslcommerz');
    platformFeeShip($order);
    app(RecordDeliveryOutcome::class)->handle($this->admin, $order->refresh(), new DeliveryOutcomeSubmission(
        outcome: DeliveryOutcome::PartiallyDelivered,
        keptQuantities: [$order->items()->sole()->public_id => 6],
    ));
    Http::swap(new Factory);
    Http::fake();
    $refund = RefundRequest::query()->sole();

    // Four at ৳500 and 3% of them; the delivery was made, and stays paid.
    expect($refund->amount->toDecimal())->toBe('2060.00')
        ->and(undeliveredWholesaleWallet()->total->toDecimal())->toBe('0.00');

    wholesaleFeeRefund($refund);
    $wallet = undeliveredWholesaleWallet();

    expect($wallet->availableForWithdrawal()->toDecimal())->toBe('2060.00')
        ->and($wallet->platform_credit->toDecimal())->toBe('0.00')
        ->and($refund->refresh()->status)->toBe(RefundStatus::Processed)
        ->and($order->refresh()->payment->status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and(PlatformFeeEntry::query()->where('type', PlatformFeeEntry::REFUNDED)->sole()->walletTransaction->amount->toDecimal())->toBe('2060.00')
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor($wallet))->toBe([]);
    Http::assertNothingSent();
});

it('leaves the wallet alone when staff turn it down', function () {
    wholesaleFeeWorld();
    $order = undeliveredWholesaleRefundOf(wholesaleFeePaid('sslcommerz'));

    app(DecideRefund::class)->reject(RefundRequest::query()->sole(), $this->admin, 'It is going out again.');

    expect(undeliveredWholesaleWallet()->total->toDecimal())->toBe('0.00')
        ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::FailedDelivery);
});

it('tells staff on the order where the money will go', function () {
    wholesaleFeeWorld();
    $order = wholesaleFeePaid('sslcommerz');
    platformFeeShip($order);
    app(RecordDeliveryOutcome::class)->handle($this->admin, $order->refresh(), new DeliveryOutcomeSubmission(outcome: DeliveryOutcome::FailedDelivery));

    $this->actingAs($this->admin)->get(route('admin.orders.show', $order->public_id))->assertInertia(fn (Assert $page) => $page
        ->where('delivery_settlement.refund_to_wallet', true)
        ->where('delivery_settlement.undelivered.can_refund', true)
        ->where('delivery_settlement.undelivered.refund_to_wallet', true));
});
