<?php

use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Enums\WholesaleChangeStatus;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Wallet\Models\WalletTransaction;
use Illuminate\Testing\TestResponse;

/*
 * The Platform fee when a paid wholesale order changes (D71, D140): worked out again at
 * the order's own rate on what is left of its products, and settled inside the one charge
 * or refund the change comes to.
 *
 * Ten panjabis at ৳500 and a ৳100 delivery, 3%: ৳5,250 paid from a wallet that held
 * ৳8,000, so ৳2,750 is left in it.
 */

describe('what a change does to the fee', function () {
    it('works it out again on the products as they are now, in the same charge or refund', function (Closure $change, string $totals, array $entry, string $wallet) {
        wholesaleFeeWorld(wallet: '8000.00');
        $order = wholesaleFeePaid();
        expect(wholesaleFeeWallet())->toBe('2750.00');

        $change($order);

        expect(wholesaleFeeTotals($order))->toBe($totals)
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00', ...$entry])
            ->and(wholesaleFeeWallet())->toBe($wallet);
        wholesaleFeeAddsUp($order);
    })->with([
        // 2 × ৳500 and ৳30 of fee.
        'two more' => [
            fn (Order $order) => wholesaleFeeChange($order, [[$order->items()->sole(), 12]]),
            'products 6000.00, discount 0.00, delivery 100.00, fee 180.00, total 6280.00', ['collected changed 30.00 on 1000.00'], '1720.00',
        ],
        'four fewer' => [
            fn (Order $order) => wholesaleFeeChange($order, [[$order->items()->sole(), 6]]),
            'products 3000.00, discount 0.00, delivery 100.00, fee 90.00, total 3190.00', ['refunded changed 60.00 on 2000.00'], '4810.00',
        ],
        'another product added' => [
            fn (Order $order) => wholesaleFeeChange($order, [[$order->items()->sole(), 10], [test()->scarf, 2]]),
            'products 5600.00, discount 0.00, delivery 100.00, fee 168.00, total 5868.00', ['collected changed 18.00 on 600.00'], '2132.00',
        ],
        'one product for another' => [
            fn (Order $order) => wholesaleFeeChange($order, [[test()->scarf, 10]]),
            'products 3000.00, discount 0.00, delivery 100.00, fee 90.00, total 3190.00', ['refunded changed 60.00 on 2000.00'], '4810.00',
        ],
        'a dearer price' => [
            fn (Order $order) => wholesaleFeeChange($order, [[$order->items()->sole(), 10, '520.00']]),
            'products 5200.00, discount 0.00, delivery 100.00, fee 156.00, total 5456.00', ['collected changed 6.00 on 200.00'], '2544.00',
        ],
        'a discount' => [
            fn (Order $order) => wholesaleFeeChange($order, null, ['discount' => '500.00']),
            'products 5000.00, discount 500.00, delivery 100.00, fee 135.00, total 4735.00', ['refunded changed 15.00 on 500.00'], '3265.00',
        ],
        'a delivery charge alone' => [
            fn (Order $order) => wholesaleFeeChange($order, null, ['delivery' => '150.00']),
            'products 5000.00, discount 0.00, delivery 150.00, fee 150.00, total 5300.00', [], '2700.00',
        ],
        'an additional charge alone' => [
            fn (Order $order) => wholesaleFeeChange($order, null, ['extra' => '75.50', 'extra_label' => 'Gift packing']),
            'products 5000.00, discount 0.00, delivery 100.00, fee 150.00, total 5325.50', [], '2674.50',
        ],
        // ৳100 off the products and ৳3 off the fee, all of it on the delivery: nothing to pay or give back.
        'cheaper products and a dearer delivery that come to the same' => [
            fn (Order $order) => wholesaleFeeChange($order, [[$order->items()->sole(), 10, '490.00']], ['delivery' => '203.00']),
            'products 4900.00, discount 0.00, delivery 203.00, fee 147.00, total 5250.00', ['refunded changed 3.00 on 100.00'], '2750.00',
        ],
    ]);

    it('says what moved it: the change\'s payment, its refund, or the change itself', function () {
        wholesaleFeeWorld(wallet: '8000.00');
        $order = wholesaleFeePaid();
        $line = fn () => $order->refresh()->items()->sole();
        $last = fn (): PlatformFeeEntry => PlatformFeeEntry::query()->latest('id')->firstOrFail();

        wholesaleFeeChange($order, [[$line(), 12]]);
        $more = $last();
        wholesaleFeeChange($order, [[$line(), 10]]);
        $less = $last();
        $revision = wholesaleFeeChange($order, [[$line(), 10, '490.00']], ['delivery' => '203.00']);
        $same = $last();
        $refund = RefundRequest::query()->sole();

        expect($more->subject->is(Payment::query()->where('purpose', PaymentPurpose::WholesaleAdjustment->value)->sole()))->toBeTrue()
            ->and($more->walletTransaction->amount->toDecimal())->toBe('1030.00')
            ->and($less->subject->is($refund))->toBeTrue()
            ->and($less->walletTransaction->amount->toDecimal())->toBe('1030.00')
            ->and($refund->only(['platform_fee_id']))->toBe(['platform_fee_id' => $order->platformFee->id])
            ->and($refund->amount->toDecimal())->toBe('1030.00')
            ->and($refund->platform_fee_amount->toDecimal())->toBe('30.00')
            ->and($refund->platform_fee_base_amount->toDecimal())->toBe('1000.00')
            ->and($same->subject->is($revision))->toBeTrue()
            ->and($same->wallet_transaction_id)->toBeNull();
    });

    it('stays at the rate the order was placed at, whatever is set since', function (string $percent, bool $enabled) {
        wholesaleFeeWorld(wallet: '8000.00');
        $order = wholesaleFeePaid();
        platformFeeRate(PlatformFeeCategory::Wholesale, $percent, $enabled);

        wholesaleFeeChange($order, [[$order->items()->sole(), 12]]);

        expect(wholesaleFeeTotals($order))->toContain('fee 180.00, total 6280.00');
        wholesaleFeeAddsUp($order);
    })->with(['a higher one' => ['10', true], 'nothing' => ['0', true], 'switched off' => ['3', false]]);

    it('gives back each payment\'s part of it when a change is undone and more', function () {
        wholesaleFeeWorld(wallet: '8000.00');
        $order = wholesaleFeePaid();
        wholesaleFeeChange($order, [[$order->items()->sole(), 12]]);
        wholesaleFeeChange($order, [[$order->refresh()->items()->sole(), 6]]);

        // ৳3,090 back: all ৳1,030 of the change's payment and ৳2,060 of the first, the fee in proportion.
        expect(RefundRequest::query()->orderBy('id')->get()->map(fn (RefundRequest $refund): string => "{$refund->amount->toDecimal()} with {$refund->platform_fee_amount->toDecimal()}")->all())->toBe(['1030.00 with 30.00', '2060.00 with 60.00'])
            ->and(platformFeeEntries($order))->toBe([
                'collected settled 150.00 on 5000.00', 'collected changed 30.00 on 1000.00',
                'refunded changed 30.00 on 1000.00', 'refunded changed 60.00 on 2000.00',
            ]);
        wholesaleFeeAddsUp($order);
    });

    it('is changed once when the same change is sent twice', function () {
        wholesaleFeeWorld(wallet: '8000.00');
        $order = wholesaleFeePaid();
        $amendment = wholesaleFeeAmendment($order, [[$order->items()->sole(), 12]], ['key' => 'pressed-twice']);

        app(AmendWholesaleOrder::class)->handle($this->admin, $order->refresh(), $amendment);
        app(AmendWholesaleOrder::class)->handle($this->admin, $order->refresh(), $amendment);

        expect(OrderRevision::query()->count())->toBe(1)
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00', 'collected changed 30.00 on 1000.00'])
            ->and(wholesaleFeeWallet())->toBe('1720.00');
    });

    it('changes nothing when the wallet covers the products but not the fee on them', function () {
        // ৳1,020 left: enough for two more panjabis, ৳10 short of their fee.
        wholesaleFeeWorld(wallet: '6270.00');
        $order = wholesaleFeePaid();
        $postings = WalletTransaction::query()->count();

        expect(fn () => wholesaleFeeChange($order, [[$order->items()->sole(), 12]]))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wallet_short')->and($refused->getMessage())->toContain('1,030.00')->toContain('10.00'));

        expect(wholesaleFeeTotals($order))->toContain('products 5000.00')->toContain('fee 150.00, total 5250.00')
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00'])
            ->and(WalletTransaction::query()->count())->toBe($postings);
    });
});

describe('a change paid online', function () {
    beforeEach(function () {
        // ৳300 left in the wallet.
        wholesaleFeeWorld(wallet: '5550.00');
        $this->order = wholesaleFeePaid();
    });

    /** The business asks for two more, and pays the difference this way. */
    function wholesaleFeeAsk(string $method, string $agreed = '6280.00'): TestResponse
    {
        $order = test()->order->refresh();

        return test()->actingAs(test()->account->owner)->post(route('wholesale.orders.changes.store', $order->public_id), [
            'expected_total' => $agreed, 'method' => $method, 'gateway' => 'sslcommerz',
            'base_revision' => $order->revision_number, 'idempotency_key' => 'ask-'.str_replace('_', '-', $method), 'reason' => 'Two more for the weekend.',
            'lines' => [['id' => $order->items()->sole()->public_id, 'sku' => null, 'quantity' => 12, 'unit_price' => null]],
        ]);
    }

    /** The gateway confirms it, as often as it likes. */
    function wholesaleFeeAskPaid(int $times = 2): WholesaleChangeRequest
    {
        $change = WholesaleChangeRequest::query()->sole();
        test()->gateway['tran_id'] = $change->payment->reference;
        test()->gateway['currency_amount'] = $change->payment->amount->toDecimal();
        test()->gateway['bank_tran_id'] = 'BANK-'.$change->payment->reference;

        for ($time = 1; $time <= $times; $time++) {
            app(SettlePayment::class)->handle($change->payment, 'val-change');
        }

        return $change->refresh();
    }

    it('takes the fee on what was added only when that payment arrives, once', function (string $method, string $online, string $left) {
        wholesaleFeeAsk($method)->assertSessionHasNoErrors()->assertRedirect('https://pay.test/go');
        $payment = WholesaleChangeRequest::query()->sole()->payment;

        expect($payment->amount->toDecimal())->toBe($online)
            ->and(platformFeeEntries($this->order))->toBe(['collected settled 150.00 on 5000.00'])
            ->and(wholesaleFeeTotals($this->order))->toContain('total 5250.00');

        expect(wholesaleFeeAskPaid()->status)->toBe(WholesaleChangeStatus::Applied)
            ->and(wholesaleFeeTotals($this->order))->toBe('products 6000.00, discount 0.00, delivery 100.00, fee 180.00, total 6280.00')
            ->and(platformFeeEntries($this->order))->toBe(['collected settled 150.00 on 5000.00', 'collected changed 30.00 on 1000.00'])
            ->and(wholesaleFeeWallet())->toBe($left);
        wholesaleFeeAddsUp($this->order);
    })->with([
        'all of it online' => ['online', '1030.00', '300.00'],
        'part from the wallet, the rest online' => ['wallet_online', '730.00', '0.00'],
    ]);

    it('says in the payment how much of it is the fee', function () {
        wholesaleFeeAsk('online')->assertSessionHasNoErrors();
        $payment = WholesaleChangeRequest::query()->sole()->payment;
        $fee = PaymentAllocation::query()->where('payment_id', $payment->id)->where('type', AllocationType::PlatformFee->value)->sole();

        expect($fee->amount->toDecimal())->toBe('30.00')->and($fee->description)->toBe('Platform fee (3%)');
    });

    it('takes none of it when the change can no longer be made and its money goes back', function () {
        wholesaleFeeAsk('online')->assertSessionHasNoErrors();
        $this->panjabi->forceFill(['wholesale_price' => platformFeeTaka('650.00')])->save();

        expect(wholesaleFeeAskPaid()->status)->toBe(WholesaleChangeStatus::Refunded)
            ->and(platformFeeEntries($this->order))->toBe(['collected settled 150.00 on 5000.00'])
            ->and(wholesaleFeeTotals($this->order))->toContain('fee 150.00, total 5250.00')
            ->and(wholesaleFeeWallet())->toBe('1330.00');
        wholesaleFeeAddsUp($this->order);
    });

    it('asks again when the total it was agreed at leaves the fee out', function () {
        wholesaleFeeAsk('online', agreed: '6250.00')->assertSessionHasErrors();

        expect(WholesaleChangeRequest::query()->exists())->toBeFalse();
    });
});
