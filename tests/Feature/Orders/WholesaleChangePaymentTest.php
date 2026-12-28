<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\CloseWholesaleChange;
use App\Domain\Order\Actions\FinishWholesaleChange;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Enums\RevisionPaymentConsequence;
use App\Domain\Order\Enums\WholesaleChangeStatus;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\Models\TaxRule;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A change to a paid wholesale order that the business's wallet cannot cover
 * (D71): kept while it adds money, or paid online, whole or in part. Until the
 * money is really there the order, its stock and the wallet stay as they were;
 * once it is, everything is checked again, and a change that can no longer be
 * made gives the money back. Every gateway answer is faked.
 *
 * The world: ten units at ৳500 and ৳100 delivery, paid. The change asks for
 * five more: ৳2,500.
 */

require_once __DIR__.'/WholesaleOpsFixtures.php';

const WHOLESALE_PAY_REASON = 'We need five more for the weekend.';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    // What the gateway says now: whether it can be reached, and how it judges a payment.
    $this->gateway = new ArrayObject(['reachable' => true, 'status' => 'VALID', 'amount' => '2500.00']);
    Http::fake(function (ClientRequest $request) {
        if (! $this->gateway['reachable']) {
            throw new ConnectionException('Connection refused');
        }

        return str_contains($request->url(), 'gwprocess')
            ? Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1'])
            : Http::response(['status' => $this->gateway['status'], 'currency_amount' => $this->gateway['amount'], 'currency_type' => 'BDT', 'tran_id' => $this->gateway['tran_id'] ?? null, 'bank_tran_id' => 'BANK-'.($this->gateway['tran_id'] ?? '1')]);
    });

    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = websiteTestAccount(extra: [PackageFeature::WholesaleEnabled->value => '1']);
    testBillingAddress($this->account);
    $this->stock = wholesaleOpsStock();
    $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('500.00')])->save();
    $this->order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 10));
    $this->wallet = websiteTestWallet($this->account, '1000.00');
    $this->actingAs($this->account->owner);
});

/** @param  array<string, mixed>  $with */
function wholesalePayAsk(string $method, array $with = [], int $quantity = 15): TestResponse
{
    $line = test()->order->refresh()->items()->firstOrFail();

    return test()->post(route('wholesale.orders.changes.store', test()->order->public_id), [
        'expected_total' => app(AmendWholesaleOrder::class)->previewForAccount(test()->account->owner, test()->order, new OrderAmendment(
            details: new OrderDetailsRevision([], [], [], null, false, WHOLESALE_PAY_REASON, null, test()->order->revision_number, 'look'),
            lines: [['id' => $line->public_id, 'sku' => null, 'quantity' => $quantity, 'unit_price' => null]], discount: null, delivery: null,
        ))['totals']['total']['amount'] ?? '1.00',
        'method' => $method, 'gateway' => $method === 'top_up' ? null : 'sslcommerz',
        'base_revision' => test()->order->revision_number, 'idempotency_key' => 'ask-'.str_replace('_', '-', $method).'-'.$quantity, 'reason' => WHOLESALE_PAY_REASON,
        'lines' => [['id' => $line->public_id, 'sku' => null, 'quantity' => $quantity, 'unit_price' => null]],
        ...$with,
    ]);
}

function wholesalePayChange(): WholesaleChangeRequest
{
    return WholesaleChangeRequest::query()->latest('id')->firstOrFail();
}

/** The money is in, and whatever should have followed has not run yet. */
function wholesalePayArrivesUnused(Payment $payment): void
{
    DB::table('payments')->where('id', $payment->id)->update(['status' => PaymentStatus::Paid->value, 'completed_at' => now(), 'settled_amount' => $payment->amount->toDecimal(), 'gateway_reference' => 'late-'.$payment->reference]);
}

/** The gateway confirms the change's payment, as its notification does. */
function wholesalePayConfirm(?string $amount = null): void
{
    $payment = wholesalePayChange()->payment;
    test()->gateway['amount'] = $amount ?? $payment->amount->toDecimal();
    test()->gateway['tran_id'] = $payment->reference;

    app(SettlePayment::class)->handle($payment, 'VAL-'.$payment->reference);
}

function wholesalePayWallet(): Wallet
{
    return test()->wallet->refresh();
}

/** @return array<string, mixed> */
function wholesalePayState(): array
{
    $order = test()->order->refresh();

    return [
        'total' => $order->total->toDecimal(), 'revision' => $order->revision_number,
        'units' => $order->items()->get()->sum('quantity'),
        'wallet' => wholesalePayWallet()->total->toDecimal(), 'spendable' => wholesalePayWallet()->usableBalance()->toDecimal(),
        'shelf' => [test()->stock->refresh()->available, test()->stock->reserved, test()->stock->processing],
    ];
}

describe('adding money first', function () {
    it('keeps the change as asked, and finishes it from the wallet once the money is in', function () {
        $before = wholesalePayState();

        wholesalePayAsk('top_up')->assertSessionHasNoErrors()->assertRedirect(route('wallet.top-up.create'));

        $change = wholesalePayChange();
        expect($change->status)->toBe(WholesaleChangeStatus::Saved)
            ->and($change->amount_due->toDecimal())->toBe('2500.00')
            ->and(wholesalePayState())->toBe($before);

        // The order page shows it, worked out again, and what is still missing.
        $this->get(route('wholesale.orders.show', $this->order->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('change.status', 'saved')
            ->where('change.preview.settlement.shortfall.amount', '1500.00'));

        // Too early: it stays waiting, with the figures.
        $this->post(route('wholesale.orders.changes.finish', [$this->order->public_id, $change->public_id]), ['expected_total' => '7600.00'])->assertSessionHasErrors('change');
        expect($change->refresh()->status)->toBe(WholesaleChangeStatus::Saved);

        app(WalletService::class)->credit(wholesalePayWallet(), LedgerTransactionType::TopUpCredit, Money::fromDecimal('1500.00'), new PostingContext(source: 'test', description: 'Top-up'));
        $this->post(route('wholesale.orders.changes.finish', [$this->order->public_id, $change->public_id]), ['expected_total' => '7600.00'])->assertSessionHasNoErrors();
        // Pressed twice.
        $this->post(route('wholesale.orders.changes.finish', [$this->order->public_id, $change->public_id]), ['expected_total' => '7600.00']);

        expect($change->refresh()->status)->toBe(WholesaleChangeStatus::Applied)
            ->and($change->revision->made_by)->toBe('partner')
            ->and(wholesalePayState())->toBe(['total' => '7600.00', 'revision' => 1, 'units' => 15, 'wallet' => '0.00', 'spendable' => '0.00', 'shelf' => [35, 0, 15]]);
    });

    it('never charges a price the business has not seen', function () {
        wholesalePayAsk('top_up');
        app(WalletService::class)->credit(wholesalePayWallet(), LedgerTransactionType::TopUpCredit, Money::fromDecimal('9000.00'), new PostingContext(source: 'test', description: 'Top-up'));
        $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('650.00')])->save();

        $this->post(route('wholesale.orders.changes.finish', [$this->order->public_id, wholesalePayChange()->public_id]), ['expected_total' => '7600.00'])
            ->assertSessionHasErrors(['change' => __('orders.revision.refused.change_repriced')]);

        expect($this->order->refresh()->revision_number)->toBe(0);

        // Shown the new figure, and agreed to it.
        $this->post(route('wholesale.orders.changes.finish', [$this->order->public_id, wholesalePayChange()->public_id]), ['expected_total' => '8350.00'])->assertSessionHasNoErrors();

        expect($this->order->refresh()->total->toDecimal())->toBe('8350.00')->and(wholesalePayWallet()->total->toDecimal())->toBe('6750.00');
    });
});

describe('paying all of it online', function () {
    it('changes the order only when the gateway confirms, once, and leaves the wallet alone', function () {
        $before = wholesalePayState();
        wholesalePayAsk('online')->assertRedirect('https://pay.test/go');

        $change = wholesalePayChange();
        expect($change->payment->amount->toDecimal())->toBe('2500.00')
            ->and($change->payment->purpose)->toBe(PaymentPurpose::WholesaleAdjustment)
            ->and($change->payment->status)->toBe(PaymentStatus::Initiated)
            ->and(wholesalePayState())->toBe($before);

        wholesalePayConfirm();
        // The notification twice more, and the sweep.
        wholesalePayConfirm();
        app(FinishWholesaleChange::class)->catchUp();

        $revision = OrderRevision::query()->sole();
        expect($change->refresh()->status)->toBe(WholesaleChangeStatus::Applied)
            ->and($revision->payment_consequence)->toBe(RevisionPaymentConsequence::PaidOnline)
            ->and($revision->adjustments()->where('kind', 'balance_due_payment')->sole()->detail['payment'])->toBe($change->payment->reference)
            ->and(wholesalePayState())->toBe(['total' => '7600.00', 'revision' => 1, 'units' => 15, 'wallet' => '1000.00', 'spendable' => '1000.00', 'shelf' => [35, 0, 15]])
            ->and(RefundRequest::query()->count())->toBe(0);
    });

    it('leaves the order as it was when the payment fails, and lets the business try again', function () {
        $before = wholesalePayState();
        wholesalePayAsk('online');
        $this->gateway['status'] = 'FAILED';
        app(SettlePayment::class)->handle(wholesalePayChange()->payment, 'VAL-failed');

        expect(wholesalePayState())->toBe($before);

        // Asked again: the failed one is let go and a new payment is made.
        $this->gateway['status'] = 'VALID';
        wholesalePayAsk('online', ['idempotency_key' => 'second-try'])->assertRedirect('https://pay.test/go');
        wholesalePayConfirm();

        expect($this->order->refresh()->total->toDecimal())->toBe('7600.00')
            ->and(WholesaleChangeRequest::query()->pluck('status')->map->value->all())->toBe(['cancelled', 'applied']);
    });

    it('gives all of it back to the wallet when the change can no longer be made', function (Closure $meanwhile, string $why) {
        wholesalePayAsk('online');
        $meanwhile->call($this);
        $before = wholesalePayState();

        wholesalePayConfirm();
        wholesalePayConfirm();

        $change = wholesalePayChange();
        $after = wholesalePayState();

        expect($change->status)->toBe(WholesaleChangeStatus::Refunded)
            ->and($change->closed_reason)->toContain($why)
            ->and($after['total'])->toBe($before['total'])
            ->and($after['units'])->toBe($before['units'])
            ->and($after['shelf'])->toBe($before['shelf'])
            ->and(bcsub($after['wallet'], $before['wallet'], 2))->toBe('2500.00')
            ->and($change->payment->refresh()->status)->toBe(PaymentStatus::Refunded)
            ->and(RefundRequest::query()->where('payment_id', $change->payment_id)->count())->toBe(1)
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(wholesalePayWallet()))->toBe([]);
    })->with([
        'the stock went' => [fn () => $this->stock->forceFill(['available' => 3])->save(), 'not enough stock'],
        'the price went up' => [fn () => $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('650.00')])->save(), 'A price has changed'],
        'a courier was booked' => [fn () => testLabelledParcel($this->order), 'courier'],
    ]);

    // Late money waited for a person until D146: now it goes to the business's wallet by itself.
    it('is let go when nobody pays in time, and late money goes to the wallet, not the order', function () {
        $before = wholesalePayState();
        wholesalePayAsk('online');
        $this->travel(31)->minutes();

        expect(app(CloseWholesaleChange::class)->expire())->toBe(1);
        wholesalePayConfirm();
        wholesalePayConfirm();

        expect(wholesalePayChange()->status)->toBe(WholesaleChangeStatus::Expired)
            ->and(wholesalePayChange()->payment->status)->toBe(PaymentStatus::Refunded)
            ->and(wholesalePayState())->toBe([...$before, 'wallet' => '3500.00', 'spendable' => '3500.00']);
    });

    it('never counts money that arrived for a change not made yet as the order\'s', function () {
        wholesalePayAsk('online')->assertSessionHasNoErrors();
        $change = wholesalePayChange();
        wholesalePayArrivesUnused($change->payment);

        // Before the change is made, staff add one unit: ৳500, all from the wallet.
        $line = $this->order->refresh()->items()->firstOrFail();
        app(AmendWholesaleOrder::class)->handle($this->staff, $this->order, new OrderAmendment(
            details: new OrderDetailsRevision(customer: [], shippingAddress: [], billingAddress: [], customerNote: null, noteGiven: false, reason: WHOLESALE_PAY_REASON, internalNote: null, baseRevision: $this->order->revision_number, idempotencyKey: 'staff-meanwhile'),
            lines: [['id' => $line->public_id, 'sku' => null, 'quantity' => 11, 'unit_price' => null]], discount: null, delivery: null, passwordConfirmed: true, twoFactorEnabled: true,
        ));
        expect(wholesalePayState())->toMatchArray(['total' => '5600.00', 'wallet' => '500.00']);

        // The change can no longer be made: its ৳2,500 goes to the wallet, whole.
        app(FinishWholesaleChange::class)->catchUp();

        expect($change->refresh()->status)->toBe(WholesaleChangeStatus::Refunded)
            ->and(wholesalePayState())->toMatchArray(['total' => '5600.00', 'wallet' => '3000.00']);

        app(CancelPaidWholesaleOrder::class)->handle($this->order->refresh(), $this->account->owner, 'We no longer need it.');
        expect(wholesalePayWallet()->total->toDecimal())->toBe('8600.00');
    });

    it('puts money that arrives for a change already let go into the wallet, once', function () {
        wholesalePayAsk('online')->assertSessionHasNoErrors();
        $change = wholesalePayChange();
        $this->travel(31)->minutes();
        app(CloseWholesaleChange::class)->expire();
        expect($change->refresh()->status)->toBe(WholesaleChangeStatus::Expired);

        // Staff confirm the late payment by hand.
        wholesalePayArrivesUnused($change->payment);
        app(FinishWholesaleChange::class)->catchUp();
        app(FinishWholesaleChange::class)->paid($change->payment->refresh());
        app(FinishWholesaleChange::class)->catchUp();

        expect(wholesalePayState())->toMatchArray(['total' => '5100.00', 'units' => 10, 'wallet' => '3500.00'])
            ->and($change->payment->refresh()->status)->toBe(PaymentStatus::Refunded)
            ->and($change->refresh()->status)->toBe(WholesaleChangeStatus::Expired);

        // The order holds only its own money, so the business may still cancel it.
        app(CancelPaidWholesaleOrder::class)->handle($this->order->refresh(), $this->account->owner, 'We no longer need it.');
        expect(wholesalePayWallet()->total->toDecimal())->toBe('8600.00');
    });

    it('answers a repeated request with the same change, and a different one with its own', function () {
        $key = ['idempotency_key' => 'the-editor-kept-its-key'];
        wholesalePayAsk('online', $key)->assertSessionHasNoErrors();
        $first = wholesalePayChange();
        wholesalePayAsk('online', $key)->assertSessionHasNoErrors();
        expect(WholesaleChangeRequest::query()->count())->toBe(1);

        // The quantity on screen was changed before it was sent again.
        wholesalePayAsk('online', $key, quantity: 12)->assertSessionHasNoErrors();
        $second = wholesalePayChange();
        expect($second->id)->not->toBe($first->id)
            ->and($second->amount_due->toDecimal())->toBe('1000.00')
            ->and($first->refresh()->status)->toBe(WholesaleChangeStatus::Cancelled);

        // And one that ran out is never sent to be paid again.
        $this->travel(31)->minutes();
        app(CloseWholesaleChange::class)->expire();
        wholesalePayAsk('online', $key, quantity: 12)->assertSessionHasNoErrors();
        expect(wholesalePayChange()->id)->not->toBe($second->id)
            ->and(wholesalePayChange()->status)->toBe(WholesaleChangeStatus::AwaitingPayment);
    });

    it('locks the order first and the wallet last, so two changes never wait on each other', function () {
        wholesalePayAsk('wallet_online')->assertSessionHasNoErrors();
        $locked = [];
        DB::listen(function (QueryExecuted $query) use (&$locked): void {
            if (str_contains($query->sql, 'for update') && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
                $locked[] = $table[1];
            }
        });
        wholesalePayConfirm();

        // From the order to the wallet; the low-stock check runs on its own, once it has committed.
        $start = (int) array_search('orders', $locked, true);
        $locked = array_slice($locked, $start, (int) array_search('products', $locked, true) - $start);
        expect(wholesalePayChange()->status)->toBe(WholesaleChangeStatus::Applied)
            ->and(array_search('orders', $locked, true))->toBeLessThan(array_search('wholesale_change_requests', $locked, true))
            ->and(max(array_keys($locked, 'stock_items', true)))->toBeLessThan(min(array_keys($locked, 'wallets', true)));
    });

    it('refuses an amount the gateway did not take', function () {
        wholesalePayAsk('online');
        wholesalePayConfirm('1.00');

        expect($this->order->refresh()->revision_number)->toBe(0)
            ->and(wholesalePayChange()->payment->status)->toBe(PaymentStatus::Failed);
    });

    it('keeps the change to try again when the gateway cannot be reached', function () {
        $this->gateway['reachable'] = false;
        wholesalePayAsk('online')->assertSessionHasErrors('gateway');
        expect(wholesalePayChange()->status)->toBe(WholesaleChangeStatus::AwaitingPayment);

        $this->gateway['reachable'] = true;
        $this->post(route('wholesale.orders.changes.pay', [$this->order->public_id, wholesalePayChange()->public_id]))->assertRedirect('https://pay.test/go');

        expect(Payment::query()->where('purpose', PaymentPurpose::WholesaleAdjustment->value)->count())->toBe(1);
    });
});

describe('the wallet and online together', function () {
    it('sets the wallet\'s part aside, and spends it only when the rest is paid', function () {
        wholesalePayAsk('wallet_online')->assertRedirect('https://pay.test/go');

        expect(wholesalePayChange()->payment->amount->toDecimal())->toBe('1500.00')
            // Still the business's, but not to be spent twice.
            ->and(wholesalePayWallet()->total->toDecimal())->toBe('1000.00')
            ->and(wholesalePayWallet()->usableBalance()->toDecimal())->toBe('0.00');

        wholesalePayConfirm();

        expect(wholesalePayState())->toBe(['total' => '7600.00', 'revision' => 1, 'units' => 15, 'wallet' => '0.00', 'spendable' => '0.00', 'shelf' => [35, 0, 15]])
            ->and(wholesalePayWallet()->reserved->toDecimal())->toBe('0.00')
            ->and(WalletTransaction::query()->where('type', LedgerTransactionType::WholesaleOrderDebit->value)->where('status', 'settled')->count())->toBe(1)
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(wholesalePayWallet()))->toBe([]);
    });

    it('gives the wallet\'s part back when the rest is never paid', function (Closure $end) {
        wholesalePayAsk('wallet_online');
        $end->call($this);

        expect(wholesalePayState()['spendable'])->toBe('1000.00')
            ->and(wholesalePayWallet()->reserved->toDecimal())->toBe('0.00')
            ->and($this->order->refresh()->revision_number)->toBe(0);
    })->with([
        'cancelled by the business' => [fn () => $this->post(route('wholesale.orders.changes.cancel', [$this->order->public_id, wholesalePayChange()->public_id]))->assertSessionHasNoErrors()],
        'out of time' => [function () {
            $this->travel(31)->minutes();
            app(CloseWholesaleChange::class)->expire();
        }],
        'replaced by another change' => [fn () => wholesalePayAsk('top_up', [], 14)],
    ]);

    it('returns both parts when the change can no longer be made', function () {
        wholesalePayAsk('wallet_online');
        $this->stock->forceFill(['available' => 0])->save();
        wholesalePayConfirm();

        expect(wholesalePayWallet()->total->toDecimal())->toBe('2500.00')
            ->and(wholesalePayWallet()->usableBalance()->toDecimal())->toBe('2500.00')
            ->and($this->order->refresh()->revision_number)->toBe(0);
    });
});

describe('around it', function () {
    it('cancels the order with everything back, the waiting change with it', function () {
        wholesalePayAsk('wallet_online');

        app(CancelPaidWholesaleOrder::class)->handle($this->order->refresh(), $this->account->owner, 'We no longer need any of it.');
        wholesalePayConfirm();

        // ৳1,000 that was there, ৳5,100 for the order, and the late ৳1,500 (D146).
        expect(wholesalePayWallet()->usableBalance()->toDecimal())->toBe('7600.00')
            ->and(wholesalePayChange()->status)->toBe(WholesaleChangeStatus::Cancelled)
            ->and(wholesalePayChange()->payment->status)->toBe(PaymentStatus::Refunded);
    });

    it('waits for a payment the gateway is still confirming before the order is cancelled', function () {
        wholesalePayAsk('online');
        wholesalePayChange()->payment->transitionTo(PaymentStatus::Pending)->save();

        expect(fn () => app(CancelPaidWholesaleOrder::class)->handle($this->order->refresh(), $this->account->owner, 'We no longer need it.'))
            ->toThrow(OrderRefused::class, 'being confirmed');
    });

    it('is nobody else\'s to see, pay, finish or cancel', function () {
        wholesalePayAsk('top_up');
        $change = wholesalePayChange();
        $this->actingAs(websiteTestAccount(extra: [PackageFeature::WholesaleEnabled->value => '1'])->owner);

        foreach (['finish', 'pay', 'cancel'] as $action) {
            $this->post(route('wholesale.orders.changes.'.$action, [$this->order->public_id, $change->public_id]), ['expected_total' => '7600.00'])->assertNotFound();
        }

        $this->get(route('wholesale.orders.changes.payment.return', [$this->order->public_id, $change->public_id]))->assertNotFound();
    });

    it('never rewrites what was asked, and never deletes it', function () {
        wholesalePayAsk('top_up');
        $change = wholesalePayChange();

        expect(fn () => DB::transaction(fn () => $change->forceFill(['amount_due' => Money::fromDecimal('1.00')])->save()))->toThrow(QueryException::class)
            ->and(fn () => DB::transaction(fn () => DB::table('wholesale_change_requests')->delete()))->toThrow(QueryException::class);
    });

    it('shows the business every change made, with where the money went, and never Banij\'s reason', function () {
        app(AmendWholesaleOrder::class)->handle($this->staff, $this->order, new OrderAmendment(
            details: new OrderDetailsRevision([], [], [], null, false, 'STAFF-ONLY-REASON for this one.', 'STAFF-ONLY-NOTE', 0, 'staff-1'),
            lines: [['id' => $this->order->items()->sole()->public_id, 'sku' => null, 'quantity' => 9, 'unit_price' => null]], discount: null, delivery: null,
        ));

        $page = $this->get(route('wholesale.orders.show', $this->order->public_id));

        $page->assertInertia(fn (Assert $page) => $page
            ->has('changes', 1)
            ->where('changes.0.by_you', false)
            ->where('changes.0.reason', null)
            ->where('changes.0.difference.amount', '-500.00')
            ->where('changes.0.lines.0.quantity_after', 9)
            ->where('changes.0.money.0.kind', 'wallet_credit'));
        expect(json_encode($page->viewData('page')))->not->toContain('STAFF-ONLY');
    });
});

describe('what a wider review found', function () {
    it('invoices what was paid online once the change is made, and not before', function () {
        wholesalePayAsk('online');
        $payment = wholesalePayChange()->payment;
        expect(Invoice::query()->where('payment_id', $payment->id)->exists())->toBeFalse();

        wholesalePayConfirm();
        expect(Invoice::query()->where('payment_id', $payment->id)->sole()->total->toDecimal())->toBe('2500.00');
    });

    it('records one change once, its tax too, when it is paid in two parts', function () {
        TaxRate::factory()->percent(15.0)->create();
        TaxRule::factory()->create();
        wholesalePayAsk('wallet_online')->assertSessionHasNoErrors();
        $online = wholesalePayChange()->payment;
        wholesalePayConfirm();

        $payments = Payment::query()->where('purpose', PaymentPurpose::WholesaleAdjustment->value)->with('allocations')->orderBy('id')->get();
        $sum = fn (AllocationType $type) => $payments->flatMap->allocations->where('type', $type)->reduce(fn (string $carry, $line) => bcadd($carry, $line->amount->toDecimal(), 2), '0.00');
        $tax = bcsub($this->order->refresh()->total->toDecimal(), '7600.00', 2);

        expect($payments)->toHaveCount(2)
            ->and($payments[0]->id)->toBe($online->id)
            ->and($tax)->not->toBe('0.00')
            ->and($sum(AllocationType::WholesaleGoods))->toBe('2500.00')
            ->and($sum(AllocationType::Tax))->toBe($tax)
            ->and($sum(AllocationType::Discount))->toBe('0.00')
            ->and(bcadd($payments[0]->amount->toDecimal(), $payments[1]->amount->toDecimal(), 2))->toBe(bcadd('2500.00', $tax, 2))
            ->and(Invoice::query()->whereIn('payment_id', $payments->pluck('id'))->count())->toBe(2);
    });

    it('lets the change go when the card is declined, and frees the wallet at once', function () {
        wholesalePayAsk('wallet_online')->assertSessionHasNoErrors();
        expect(wholesalePayWallet()->usableBalance()->toDecimal())->toBe('0.00');

        $this->gateway['status'] = 'FAILED';
        app(SettlePayment::class)->handle(wholesalePayChange()->payment, 'VAL-declined');

        expect(wholesalePayChange()->status)->toBe(WholesaleChangeStatus::Cancelled)
            ->and(wholesalePayWallet()->usableBalance()->toDecimal())->toBe('1000.00')
            ->and($this->order->refresh()->revision_number)->toBe(0);
    });

    it('counts what a waiting change set aside for the change that takes its place', function () {
        wholesalePayAsk('wallet_online')->assertSessionHasNoErrors();
        $line = $this->order->refresh()->items()->firstOrFail();
        $two = ['base_revision' => 0, 'idempotency_key' => 'smaller-instead', 'reason' => WHOLESALE_PAY_REASON, 'lines' => [['id' => $line->public_id, 'sku' => null, 'quantity' => 12, 'unit_price' => null]]];

        // Two units cost ৳1,000: exactly what the first one holds.
        $this->postJson(route('wholesale.orders.lines.preview', $this->order->public_id), $two)->assertJsonPath('data.settlement.wallet_available.amount', '1000.00')->assertJsonPath('data.settlement.shortfall', null);
        expect(wholesalePayChange()->status)->toBe(WholesaleChangeStatus::AwaitingPayment);

        $this->post(route('wholesale.orders.lines', $this->order->public_id), [...$two, 'expected_total' => '6100.00'])->assertSessionHasNoErrors();
        expect(wholesalePayWallet()->total->toDecimal())->toBe('0.00')
            ->and(wholesalePayWallet()->reserved->toDecimal())->toBe('0.00');

        // Its payment page was open all along: nobody is sent there again, and what
        // was paid on it goes to the wallet by itself.
        $this->get(route('wholesale.orders.show', $this->order->public_id))->assertInertia(fn (Assert $page) => $page->where('change.urls.pay', null));
        // Pay pressed again on the old page: nobody is sent to pay for what cannot be made.
        $this->post(route('wholesale.orders.changes.store', $this->order->public_id), [
            ...$two, 'method' => 'wallet_online', 'gateway' => 'sslcommerz', 'idempotency_key' => 'ask-wallet-online-15', 'expected_total' => '7600.00',
            'lines' => [['id' => $line->public_id, 'sku' => null, 'quantity' => 15, 'unit_price' => null]],
        ])->assertSessionHasErrors('revision');
        wholesalePayConfirm();
        expect(wholesalePayChange()->status)->toBe(WholesaleChangeStatus::Refunded)
            ->and(wholesalePayWallet()->total->toDecimal())->toBe('1500.00')
            ->and($this->order->refresh()->total->toDecimal())->toBe('6100.00')
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(wholesalePayWallet()))->toBe([]);
    });

    it('asks for what the change costs now, not what it cost when it was saved', function () {
        wholesalePayAsk('top_up')->assertSessionHasNoErrors();
        $this->stock->product->refresh()->forceFill(['wholesale_price' => Money::fromDecimal('650.00')])->save();

        $this->get(route('wallet.top-up.create'))->assertInertia(fn (Assert $page) => $page
            ->where('change.shortfall.amount', '2250.00')
            ->where('change.top_up.amount', '2250.00'));
    });

    it('asks to add enough for what is owed as well as the change', function () {
        DB::transaction(fn () => app(PartnerPayables::class)->raise($this->order, Money::fromDecimal('1200.00'), ['lines' => []]));
        wholesalePayAsk('top_up')->assertSessionHasNoErrors();

        // ৳1,000 went to what is owed: ৳200 of that and ৳2,500 for the change are still needed.
        $this->get(route('wallet.top-up.create'))->assertInertia(fn (Assert $page) => $page
            ->where('change.shortfall.amount', '2500.00')
            ->where('change.with_owed', true)
            ->where('change.top_up.amount', '2700.00'));
    });
});
