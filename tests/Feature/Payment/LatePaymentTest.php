<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Actions\SettleLatePayments;
use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Order\Actions\CancelUnpaidOrder;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\InitiateOrderPayment;
use App\Domain\Order\Actions\RefundWholesaleOrder;
use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\UnpaidOrderCancellation;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Models\Wallet;
use App\Notifications\Billing\PaymentReceived;
use App\Notifications\Orders\LateOrderPaymentReturned;
use App\Support\Concurrency\DistributedLock;
use App\Support\Money\Money;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * Money that arrives after what it was for is over (D146): the gateway confirms a payment
 * whose checkout had already closed. Banij verifies it like any other, and then puts it
 * where it belongs by itself: a wholesale order's or change's money into the business's
 * wallet, a shop order's into a refund for its customer, a top-up into the wallet it was
 * for. What Banij cannot decide waits for staff, and no sweep touches it: a package, an
 * exchange, a Partner's own gateway, and whatever came late before D146.
 *
 * The wholesale order is ten panjabis at ৳500, a ৳100 delivery and the 3% Platform fee:
 * ৳5,250. The shop order is two units at ৳2,600 and a ৳60 delivery: ৳5,260.
 */

/** A wholesale order that waits for its money at the gateway: ৳5,250, less what the wallet pays. */
function lateMoneyWholesaleOrder(?string $fromWallet = null): Order
{
    wholesaleFeeCart();
    wholesaleFeePlace('sslcommerz', $fromWallet)->assertSessionHasNoErrors();

    return wholesaleFeeOrder();
}

/** A shop order that waits for its money at Banij's gateway: ৳5,260. */
function lateMoneyShopOrder(): Order
{
    $order = partnerCheckoutPlace();
    app(InitiateOrderPayment::class)->handle($order);

    return $order->refresh();
}

/** Nobody paid in time, and the minute's sweep cancelled it. */
function lateMoneyRunsOut(Order $order): Order
{
    test()->travelTo($order->payment->expires_at->addMinutes(2));
    app(ExpireUnpaidOrders::class)->handle();

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);

    return $order;
}

/** The customer's money reaches Banij's gateway, and the gateway tells Banij. */
function lateMoneyArrivesFor(Order $shopOrder): Payment
{
    app(SettlePayment::class)->handle($shopOrder->payment, partnerCheckoutPays($shopOrder->payment));

    return $shopOrder->payment->refresh();
}

function lateMoneyWallet(): Wallet
{
    return Wallet::query()->where('business_account_id', test()->account->id)->sole();
}

/** The payment's own page, as staff see it. */
function lateMoneyStaffPage(Payment $payment): TestResponse
{
    return test()->actingAs(test()->admin)->get(route('admin.payments.show', $payment->public_id))->assertOk();
}

/** Staff press "Mark as paid" on the payment's page. */
function lateMoneyMarkPaid(Payment $payment, array $with = []): TestResponse
{
    return test()->actingAs(test()->admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.payments.manual-settlement', $payment->public_id), [
            'gateway_reference' => 'BANK-RECEIPT-1',
            'reason' => 'The money is in the merchant account.',
            'confirm' => '1',
            'override' => '1',
            ...$with,
        ]);
}

describe('a wholesale order that was over before its money arrived', function () {
    beforeEach(function () {
        wholesaleFeeWorld();
    });

    it('gives it back to the wallet, once, however the order ended', function (Closure $over) {
        $order = lateMoneyWholesaleOrder();
        $over->call($this, $order);

        $this->gateway['status'] = 'VALID';
        $this->gateway['bank_tran_id'] = 'BANK-77';
        wholesaleFeeNotify($order->payment);
        // Told again, asked again, and swept.
        wholesaleFeeNotify($order->payment);
        app(ExpireUnpaidOrders::class)->handle();
        expect(app(SettleLatePayments::class)->handle())->toBe(0);

        $order->refresh();
        $payment = $order->payment;
        $refund = RefundRequest::query()->sole();
        $stock = StockItem::query()->where('product_id', $this->panjabi->id)->sole();

        expect($order->status)->toBe(OrderStatus::Refunded)
            ->and($order->paid_at)->toBeNull()
            ->and($order->statusHistory->pluck('new_status')->all())->toBe([OrderStatus::PaymentPending, OrderStatus::Cancelled, OrderStatus::RefundPending, OrderStatus::Refunded])
            ->and($payment->status)->toBe(PaymentStatus::Refunded)
            ->and($payment->late_money_waiting_at)->toBeNull()
            ->and($payment->gateway_settlement_reference)->toBe('BANK-77')
            ->and($refund->status)->toBe(RefundStatus::Processed)
            ->and($refund->amount->toDecimal())->toBe('5250.00')
            // Money the business may take out, not credit it can only spend (D34).
            ->and(lateMoneyWallet()->withdrawableHolding()->toDecimal())->toBe('5250.00')
            ->and(lateMoneyWallet()->total->toDecimal())->toBe('5250.00')
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(lateMoneyWallet()))->toBe([])
            // Nothing was sold.
            ->and(Invoice::query()->exists())->toBeFalse()
            ->and(platformFeeEntries($order))->toBe([])
            ->and($stock->only(['available', 'reserved', 'processing']))->toBe(['available' => 100, 'reserved' => 0, 'processing' => 0])
            ->and(AuditLog::query()->where('action', 'order.late_payment_returned')->sole()->after)->toMatchArray(['payment' => $payment->reference, 'amount' => '5250.00', 'returned_to' => 'wallet']);
    })->with([
        'its time to pay had run out' => [fn (Order $order) => $this->travelTo($order->payment->expires_at->addSeconds(10))],
        'the sweep had cancelled it' => [fn (Order $order) => lateMoneyRunsOut($order)],
        'the gateway had declined it first' => [function (Order $order) {
            $this->gateway['status'] = 'FAILED';
            wholesaleFeeNotify($order->payment, 'val-declined');
        }],
        'the business had cancelled it' => [fn (Order $order) => $this->post(route('wholesale.orders.cancellation.store', $order->public_id))->assertSessionHasNoErrors()],
        'staff had cancelled it' => [fn (Order $order) => app(CancelUnpaidOrder::class)->handle($order, UnpaidOrderCancellation::ByStaff, $this->admin, 'The business asked us to.')],
    ]);

    it('gives back only what was paid online when the wallet was to pay a part', function () {
        websiteTestWallet($this->account, '2000.00');
        $order = lateMoneyWholesaleOrder('2000.00');
        expect($order->payment->amount->toDecimal())->toBe('3250.00');
        lateMoneyRunsOut($order);

        wholesaleFeeNotify($order->payment);

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and(RefundRequest::query()->sole()->amount->toDecimal())->toBe('3250.00')
            ->and(lateMoneyWallet()->total->toDecimal())->toBe('5250.00')
            ->and(lateMoneyWallet()->reserved->toDecimal())->toBe('0.00')
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(lateMoneyWallet()))->toBe([]);
    });

    it('tells the business in its own language, and never that the payment went through', function () {
        Notification::fake();
        $owner = $this->account->owner;
        $owner->forceFill(['locale' => 'bn'])->save();
        $order = lateMoneyRunsOut(lateMoneyWholesaleOrder());

        wholesaleFeeNotify($order->payment);

        Notification::assertSentTo($owner, LateOrderPaymentReturned::class, function (LateOrderPaymentReturned $notice, array $channels) use ($owner, $order): bool {
            app()->setLocale((string) $notice->locale);
            $message = $notice->toMail($owner);
            app()->setLocale('en');

            expect($channels)->toBe(['database', 'mail'])
                ->and($notice->locale)->toBe('bn')
                ->and($message->subject)->toBe('আপনার পেমেন্ট আপনার ওয়ালেটে আছে')
                ->and(implode(' ', $message->introLines))->toContain($order->total->jsonSerialize()['formatted'])->toContain($order->reference)
                ->and($notice->toArray($owner))->toMatchArray(['event' => 'orders.late_payment_returned', 'order' => $order->public_id]);

            return true;
        });
        Notification::assertNotSentTo($owner, PaymentReceived::class);
    });

    it('says so to whoever comes back from the gateway, and on the order', function () {
        $order = lateMoneyRunsOut(lateMoneyWholesaleOrder());
        $this->gateway['tran_id'] = $order->payment->reference;
        $this->gateway['currency_amount'] = '5250.00';
        $back = ['tran_id' => $order->payment->reference, 'val_id' => 'val-1', 'status' => 'VALID'];

        $this->get(route('wholesale.orders.payment.return', ['order' => $order->public_id, ...$back]))
            ->assertRedirect(route('wholesale.orders.show', $order->public_id));
        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertSee(__('orders.flash.late_payment_returned'), false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.status', 'refunded')
                ->where('order.payment_state', 'refunded')
                ->where('order.paid_too_late', true)
                ->where('order.timeline.3.note', __('orders.notes.late_payment_returned'))
                ->where('can.pay', false)
                ->where('can.cancel', false));

        // The app knows no such outcome, so it is told the payment failed, and why it did.
        Sanctum::actingAs($this->account->owner);
        $this->postJson(route('mobile.v1.wholesale.orders.payment.return', $order->public_id), $back)
            ->assertOk()
            ->assertJsonPath('outcome', 'failed')
            ->assertJsonPath('message', __('orders.flash.late_payment_returned'))
            ->assertJsonPath('data.status', 'refunded')
            ->assertJsonPath('data.paid_too_late', true);
    });

    it('keeps it waiting when it cannot go back just now, and the sweep finishes it', function () {
        $order = lateMoneyRunsOut(lateMoneyWholesaleOrder());
        $this->mock(RefundWholesaleOrder::class)->shouldReceive('payment')->once()->andThrow(new RuntimeException('The wallet could not be locked.'));

        wholesaleFeeNotify($order->payment);

        // The money is on record, nothing of it moved, and staff read that it is on its way.
        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment->status)->toBe(PaymentStatus::ReconciliationRequired)
            ->and($order->payment->late_money_waiting_at)->not->toBeNull()
            ->and(RefundRequest::query()->exists())->toBeFalse()
            ->and(wholesaleFeeWallet())->toBe('0.00');
        lateMoneyStaffPage($order->payment)->assertInertia(fn (Assert $page) => $page
            ->where('payment.needs_reconciliation', true)
            ->where('payment.reconciliation_note', __('payments.reconciliation.help.waiting')));

        $this->app->forgetInstance(RefundWholesaleOrder::class);

        expect(app(SettleLatePayments::class)->handle())->toBe(1)
            ->and(app(SettleLatePayments::class)->handle())->toBe(0)
            ->and($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and(wholesaleFeeWallet())->toBe('5250.00');
        lateMoneyStaffPage($order->payment)->assertInertia(fn (Assert $page) => $page
            ->where('payment.needs_reconciliation', false)
            ->where('payment.reconciliation_note', __('payments.reconciliation.in_wallet'))
            ->where('manual.available', false));
    });

    it('never pays out one that came late before Banij did this by itself', function () {
        $order = lateMoneyRunsOut(lateMoneyWholesaleOrder());
        $order->payment->transitionTo(PaymentStatus::ReconciliationRequired);
        $order->payment->forceFill(['reconciliation_required_at' => now()->subMonths(2)])->save();

        expect(app(SettleLatePayments::class)->handle())->toBe(0)
            ->and($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment->status)->toBe(PaymentStatus::ReconciliationRequired)
            ->and(wholesaleFeeWallet())->toBe('0.00');
        lateMoneyStaffPage($order->payment)->assertInertia(fn (Assert $page) => $page
            ->where('payment.reconciliation_note', __('payments.reconciliation.help.order')));
    });
});

describe('a late top-up', function () {
    it('goes into the wallet it was for, once', function () {
        wholesaleFeeWorld();
        testBillingAddress($this->account);
        $this->actingAs($this->account->owner)
            ->post(route('wallet.top-up.store'), ['amount' => '2000.00', 'gateway' => 'sslcommerz'])
            ->assertSessionHasNoErrors();
        $payment = Payment::query()->where('purpose', PaymentPurpose::WalletTopUp)->sole();
        $payment->transitionTo(PaymentStatus::Cancelled);
        $payment->forceFill(['cancelled_at' => now()])->save();

        wholesaleFeeNotify($payment);
        wholesaleFeeNotify($payment);
        app(SettleLatePayments::class)->handle();

        expect($payment->refresh()->status)->toBe(PaymentStatus::Paid)
            ->and($payment->wallet_credited_at)->not->toBeNull()
            ->and($payment->late_money_waiting_at)->toBeNull()
            ->and(wholesaleFeeWallet())->toBe('2000.00')
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(lateMoneyWallet()))->toBe([]);
        lateMoneyStaffPage($payment)->assertInertia(fn (Assert $page) => $page
            ->where('payment.reconciliation_note', __('payments.reconciliation.in_wallet')));
    });
});

describe('a shop order that was over before its money arrived', function () {
    beforeEach(function () {
        partnerCheckoutWorld(withPartnerGateway: false);
    });

    it('opens the refund of its customer, once, and is never paid', function () {
        $order = lateMoneyRunsOut(lateMoneyShopOrder());
        $payment = lateMoneyArrivesFor($order);
        app(SettlePayment::class)->handle($payment, (string) $payment->gateway_reference);
        app(SettleLatePayments::class)->handle();

        $refund = RefundRequest::query()->sole();

        expect($order->refresh()->status)->toBe(OrderStatus::RefundPending)
            ->and($order->paid_at)->toBeNull()
            ->and($order->statusHistory->last()->public_note)->toBe('store_orders.notes.late_payment')
            ->and($payment->refresh()->status)->toBe(PaymentStatus::Paid)
            ->and($payment->late_money_waiting_at)->toBeNull()
            // What the gateway asks for when the money is sent back.
            ->and($payment->gateway_settlement_reference)->toStartWith('BANK-')
            ->and($refund->status)->toBe(RefundStatus::Requested)
            ->and($refund->amount->toDecimal())->toBe('5260.00')
            ->and($payment->invoice()->exists())->toBeFalse()
            ->and(platformFeeEntries($order))->toBe([])
            // The Partner earns nothing on it, and none of it is the Partner's.
            ->and(Wallet::query()->where('business_account_id', $this->account->id)->first()?->total->toDecimal() ?? '0.00')->toBe('0.00')
            ->and(StockItem::query()->where('product_id', $this->product->id)->sole()->only(['available', 'reserved', 'processing']))->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0]);
        lateMoneyStaffPage($payment)->assertInertia(fn (Assert $page) => $page
            ->where('payment.reconciliation_note', __('payments.reconciliation.refund_open')));
    });

    it('waits while the order is on hold, until staff cancel it or take the payment', function (bool $goesOn) {
        $order = lateMoneyShopOrder();
        app(HoldOrder::class)->handle($order, $this->admin, 'The address is not clear.');
        $order->payment->transitionTo(PaymentStatus::Cancelled);
        $order->payment->save();
        $payment = lateMoneyArrivesFor($order->refresh());

        expect(app(SettleLatePayments::class)->handle())->toBe(0)
            ->and($order->refresh()->status)->toBe(OrderStatus::OnHold)
            ->and($payment->refresh()->status)->toBe(PaymentStatus::ReconciliationRequired);
        lateMoneyStaffPage($payment)->assertInertia(fn (Assert $page) => $page
            ->where('payment.reconciliation_note', __('payments.reconciliation.help.held')));

        if ($goesOn) {
            lateMoneyMarkPaid($payment)->assertSessionHasNoErrors()->assertSessionHas('success', __('payments.manual.done', ['reference' => $payment->reference]));
            app(ReleaseOrderHold::class)->handle($order->refresh(), $this->admin);
            app(ExpireUnpaidOrders::class)->handle();

            expect($order->refresh()->paid_at)->not->toBeNull()
                ->and($payment->refresh()->status)->toBe(PaymentStatus::Paid)
                ->and(app(SettleLatePayments::class)->handle())->toBe(0)
                ->and(RefundRequest::query()->exists())->toBeFalse();

            return;
        }

        app(CancelUnpaidOrder::class)->handle($order, UnpaidOrderCancellation::ByStaff, $this->admin, 'Nobody answers.');

        expect(app(SettleLatePayments::class)->handle())->toBe(1)
            ->and($order->refresh()->status)->toBe(OrderStatus::RefundPending)
            ->and(RefundRequest::query()->sole()->amount->toDecimal())->toBe('5260.00');
    })->with(['staff cancel it' => [false], 'staff take the payment and let it go on' => [true]]);

    it('refuses to take the cancellation back while its payment is being confirmed', function () {
        Sleep::fake(syncWithCarbon: true);
        $order = lateMoneyRunsOut(lateMoneyShopOrder());

        app(DistributedLock::class)->run('payment:settle:'.$order->payment_id, function () use ($order) {
            expect(fn () => app(ReinstateCancelledOrder::class)->handle($order, $this->admin, 'Cancelled by mistake.'))
                ->toThrow(StoreOrderRefused::class, __('orders.reinstate.busy'));
        }, ttlSeconds: 60);

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);

        // Its money went back meanwhile, so there is nothing to take back any more.
        lateMoneyArrivesFor($order);
        expect(fn () => app(ReinstateCancelledOrder::class)->handle($order->refresh(), $this->admin, 'Cancelled by mistake.'))
            ->toThrow(StoreOrderRefused::class, __('orders.reinstate.not_cancelled'));
    });
});

describe('what waits for staff', function () {
    it('leaves money on a Partner\'s own gateway to the Partner', function () {
        partnerCheckoutWorld();
        $order = lateMoneyRunsOut(lateMoneyShopOrder());
        expect($order->payment->isPartnerOwned())->toBeTrue();

        $payment = lateMoneyArrivesFor($order);

        expect($payment->status)->toBe(PaymentStatus::ReconciliationRequired)
            ->and($payment->late_money_waiting_at)->toBeNull()
            ->and(app(SettleLatePayments::class)->handle())->toBe(0)
            ->and($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(RefundRequest::query()->exists())->toBeFalse();
        // Never Banij's to mark as paid (D36).
        lateMoneyStaffPage($payment)->assertInertia(fn (Assert $page) => $page
            ->where('payment.reconciliation_note', __('payments.reconciliation.help.partner'))
            ->where('manual.available', false));
    });

    it('starts nothing by itself that somebody has to decide', function (PaymentPurpose $purpose, string $note) {
        wholesaleFeeWorld();
        $payment = Payment::create([
            'business_account_id' => $this->account->id,
            'purpose' => $purpose,
            'status' => PaymentStatus::Cancelled,
            'gateway' => 'sslcommerz',
            'amount' => Money::fromDecimal('6000.00'),
            'currency_code' => 'BDT',
            'cancelled_at' => now(),
        ]);

        wholesaleFeeNotify($payment);

        expect($payment->refresh()->status)->toBe(PaymentStatus::ReconciliationRequired)
            ->and($payment->late_money_waiting_at)->toBeNull()
            ->and(app(SettleLatePayments::class)->handle())->toBe(0)
            ->and(wholesaleFeeWallet())->toBe('0.00');
        lateMoneyStaffPage($payment)->assertInertia(fn (Assert $page) => $page
            ->where('payment.reconciliation_note', __('payments.reconciliation.help.'.$note))
            ->where('manual.available', true));
    })->with([
        'an activation' => [PaymentPurpose::Activation, 'package'],
        'a package upgrade' => [PaymentPurpose::PackageUpgrade, 'package'],
        'an exchange' => [PaymentPurpose::ExchangeDifference, 'exchange'],
    ]);
});

describe('"Mark as paid" on an order that was cancelled', function () {
    it('gives a wholesale order\'s money back to the wallet, and says so', function (?string $fromWallet) {
        wholesaleFeeWorld(wallet: $fromWallet ?? '0.00');
        $order = lateMoneyRunsOut(lateMoneyWholesaleOrder($fromWallet));
        $this->gateway['status'] = 'PENDING';

        lateMoneyMarkPaid($order->payment)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', __('payments.manual.returned', ['reference' => $order->payment->reference]));

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($order->payment->status)->toBe(PaymentStatus::Refunded)
            ->and($order->payment->late_money_waiting_at)->toBeNull()
            // Paid in two parts, the wallet's own went back when the order was cancelled.
            ->and(wholesaleFeeWallet())->toBe('5250.00')
            ->and(Invoice::query()->exists())->toBeFalse()
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(lateMoneyWallet()))->toBe([]);
        lateMoneyStaffPage($order->payment)->assertInertia(fn (Assert $page) => $page->where('manual.available', false));
    })->with(['paid online' => [null], 'paid in two parts' => ['2000.00']]);

    it('says that it is still on its way when it could not go back just now', function () {
        wholesaleFeeWorld();
        $order = lateMoneyRunsOut(lateMoneyWholesaleOrder());
        $this->gateway['status'] = 'PENDING';
        $this->mock(RefundWholesaleOrder::class)->shouldReceive('payment')->once()->andThrow(new RuntimeException('The wallet could not be locked.'));

        lateMoneyMarkPaid($order->payment)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', __('payments.manual.return_waiting', ['reference' => $order->payment->reference]));
        expect($order->payment->refresh()->late_money_waiting_at)->not->toBeNull()
            ->and(wholesaleFeeWallet())->toBe('0.00');

        $this->app->forgetInstance(RefundWholesaleOrder::class);

        expect(app(SettleLatePayments::class)->handle())->toBe(1)
            ->and($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and(wholesaleFeeWallet())->toBe('5250.00');
    });

    it('opens the refund of a shop order\'s customer, and keeps what the gateway said of the money', function () {
        partnerCheckoutWorld(withPartnerGateway: false);
        $order = lateMoneyRunsOut(lateMoneyShopOrder());
        // Came late before Banij did this by itself, and then the gateway could not be asked.
        $order->payment->transitionTo(PaymentStatus::ReconciliationRequired);
        $order->payment->forceFill(['reconciliation_required_at' => now(), 'gateway_reference' => 'VAL-EARLIER', 'gateway_settlement_reference' => 'BANK-EARLIER'])->save();

        lateMoneyMarkPaid($order->payment, ['gateway_reference' => 'VAL-EARLIER'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', __('payments.manual.refund_opened', ['reference' => $order->payment->reference]));

        expect($order->refresh()->status)->toBe(OrderStatus::RefundPending)
            ->and($order->payment->status)->toBe(PaymentStatus::Paid)
            ->and($order->payment->gateway_settlement_reference)->toBe('BANK-EARLIER')
            ->and(RefundRequest::query()->sole()->amount->toDecimal())->toBe('5260.00');
    });
});

describe('payments:late', function () {
    beforeEach(function () {
        wholesaleFeeWorld();
        // One the gateway confirmed too late, and one staff marked as paid once its order was
        // cancelled: both from before D146, when nothing gave the money back.
        $this->flagged = lateMoneyRunsOut(lateMoneyWholesaleOrder());
        $this->flagged->payment->transitionTo(PaymentStatus::ReconciliationRequired);
        $this->flagged->payment->forceFill(['reconciliation_required_at' => now()])->save();
        $this->marked = lateMoneyRunsOut(lateMoneyWholesaleOrder());
        $this->marked->payment->transitionToPaidManually();
        $this->marked->payment->forceFill(['completed_at' => now()])->save();
    });

    it('lists what waits, and changes nothing', function () {
        expect(Artisan::call('payments:late'))->toBe(0);

        expect(Artisan::output())
            ->toContain($this->flagged->payment->reference)
            ->toContain($this->marked->payment->reference)
            ->toContain('2 (10500.00)')
            ->toContain('Read-only: nothing was changed.')
            ->and(wholesaleFeeWallet())->toBe('0.00')
            ->and(RefundRequest::query()->exists())->toBeFalse();
    });

    it('puts back only the payments that are named, once', function () {
        // There is no "all".
        expect(Artisan::call('payments:late', ['--apply' => true]))->toBe(1)
            ->and(wholesaleFeeWallet())->toBe('0.00');

        expect(Artisan::call('payments:late', ['--apply' => true, '--payment' => [$this->marked->payment->reference]]))->toBe(0)
            ->and($this->marked->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($this->flagged->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(wholesaleFeeWallet())->toBe('5250.00');

        $both = ['--apply' => true, '--payment' => [$this->marked->payment->reference, $this->flagged->payment->reference]];
        Artisan::call('payments:late', $both);
        Artisan::call('payments:late', $both);

        expect(Artisan::output())->toContain('No money that arrived too late is waiting.')
            ->and($this->flagged->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and(wholesaleFeeWallet())->toBe('10500.00')
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(lateMoneyWallet()))->toBe([]);
    });
});
