<?php

use App\Domain\Billing\Actions\DecideRefund;
use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Actions\SettleRefund;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\RefundOrderReturn;
use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnReason;
use App\Domain\Order\Enums\ReturnStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Models\Wallet;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

/*
 * The Platform fee when a paid wholesale order is cancelled, never delivered, partly
 * delivered or returned (D140): it goes back with the money it was part of, in proportion
 * to the products that go, and is recorded as given back when that refund is really paid.
 *
 * Ten panjabis at ৳500 and a ৳100 delivery, 3%: ৳5,250 paid, ৳150 of it the fee.
 */

/** What is left of the fee, by its entries. */
function wholesaleFeeLeft(Order $order): string
{
    return PlatformFeeEntry::query()->where('platform_fee_id', $order->platformFee->id)->get()
        ->reduce(fn (Money $sum, PlatformFeeEntry $entry): Money => $sum->plus($entry->signedAmount()), platformFeeTaka('0.00'))->toDecimal();
}

/** Every refund, as "5250.00 with 150.00 on 5000.00". */
function wholesaleFeeRefunds(): array
{
    return RefundRequest::query()->orderBy('id')->get()
        ->map(fn (RefundRequest $refund): string => "{$refund->amount->toDecimal()} with {$refund->platform_fee_amount?->toDecimal()} on {$refund->platform_fee_base_amount?->toDecimal()}")->all();
}

describe('cancelling a paid order', function () {
    it('gives the whole fee back with the rest of the money, however it was paid', function (string $method, ?string $fromWallet, string $wallet, int $refunds) {
        wholesaleFeeWorld(wallet: $wallet);
        wholesaleFeeCart();
        wholesaleFeePlace($method, $fromWallet)->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();

        if ($method !== 'wallet') {
            wholesaleFeeNotify($order->payment)->assertOk();
        }

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Ordered the wrong size.'])->assertSessionHasNoErrors();

        $given = RefundRequest::query()->get();
        $sum = fn (string $of): string => $given->reduce(fn (Money $total, RefundRequest $refund): Money => $total->plus($refund->{$of}), platformFeeTaka('0.00'))->toDecimal();
        $entries = PlatformFeeEntry::query()->where('type', PlatformFeeEntry::REFUNDED)->get();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($given)->toHaveCount($refunds)
            ->and($sum('amount'))->toBe('5250.00')
            ->and($sum('platform_fee_amount'))->toBe('150.00')
            ->and($sum('platform_fee_base_amount'))->toBe('5000.00')
            ->and($entries)->toHaveCount($refunds)
            ->and($entries->pluck('cause')->unique()->all())->toBe(['cancelled'])
            // Each entry is the refund's that carried it, and that refund's credit in the wallet.
            ->and($entries->every(fn (PlatformFeeEntry $entry): bool => $entry->subject instanceof RefundRequest && $entry->amount->equals($entry->subject->platform_fee_amount) && $entry->walletTransaction !== null))->toBeTrue()
            ->and(wholesaleFeeLeft($order))->toBe('0.00')
            // Everything the business had, and what it paid online, is in its wallet.
            ->and(wholesaleFeeWallet())->toBe($method === 'wallet' ? $wallet : '5250.00')
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(Wallet::query()->where('business_account_id', $this->account->id)->sole()))->toBe([]);
    })->with([
        'from the wallet' => ['wallet', null, '6000.00', 1],
        'online' => ['sslcommerz', null, '0.00', 1],
        'part from the wallet, the rest online' => ['sslcommerz', '2000.00', '2000.00', 2],
    ]);

    it('gives it back once when two people cancel it, and after a change gives back what it had become', function () {
        wholesaleFeeWorld(wallet: '8000.00');
        $order = wholesaleFeePaid();
        wholesaleFeeChange($order, [[$order->items()->sole(), 12]]);

        app(CancelPaidWholesaleOrder::class)->handleByStaff($order->refresh(), $this->admin, 'The business asked for it.');
        app(CancelPaidWholesaleOrder::class)->handleByStaff($order->refresh(), $this->admin, 'The business asked for it.');

        expect(wholesaleFeeLeft($order))->toBe('0.00')
            ->and(PlatformFeeEntry::query()->where('type', 'refunded')->get()->reduce(fn (Money $sum, PlatformFeeEntry $entry): Money => $sum->plus($entry->amount), platformFeeTaka('0.00'))->toDecimal())->toBe('180.00')
            ->and(wholesaleFeeWallet())->toBe('8000.00');
    });
});

describe('an order the customer did not get, or not all of', function () {
    /** Shipped, and what staff record of its delivery, that many of the ten kept. */
    function wholesaleFeeDelivered(Order $order, ?int $kept): Order
    {
        platformFeeShip($order);
        app(RecordDeliveryOutcome::class)->handle(test()->admin, $order->refresh(), new DeliveryOutcomeSubmission(
            outcome: $kept === null ? DeliveryOutcome::FailedDelivery : DeliveryOutcome::PartiallyDelivered,
            keptQuantities: $kept === null ? [] : [$order->items()->sole()->public_id => $kept],
        ));

        return $order->refresh();
    }

    it('gives the fee on what was not kept back with its price, and only once that refund is paid', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        $order = wholesaleFeeDelivered(wholesaleFeePaid(), kept: 6);

        // Four at ৳500, and 3% of them.
        expect(wholesaleFeeRefunds())->toBe(['2060.00 with 60.00 on 2000.00'])
            ->and(wholesaleFeeLeft($order))->toBe('150.00')
            ->and(wholesaleFeeWallet())->toBe('750.00');

        wholesaleFeeRefund(RefundRequest::query()->sole());

        expect(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00', 'refunded returned 60.00 on 2000.00'])
            ->and(PlatformFeeEntry::query()->latest('id')->first()->walletTransaction->amount->toDecimal())->toBe('2060.00')
            ->and(wholesaleFeeWallet())->toBe('2810.00');

        // Pressed again, it is refused and nothing more goes back.
        expect(fn () => wholesaleFeeRefund(RefundRequest::query()->sole()))->toThrow(Exception::class)
            ->and(platformFeeEntries($order))->toHaveCount(2);
    });

    it('gives all of it back with an order that was never delivered, delivery charge and all', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        $order = wholesaleFeeDelivered(wholesaleFeePaid(), kept: null);

        app(RequestUndeliveredRefund::class)->handle($this->admin, $order, 'The business asked for its money back.');

        expect(wholesaleFeeRefunds())->toBe(['5250.00 with 150.00 on 5000.00']);

        wholesaleFeeRefund(RefundRequest::query()->sole());

        expect(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00', 'refunded returned 150.00 on 5000.00'])
            ->and(wholesaleFeeWallet())->toBe('6000.00');
    });

    it('keeps the fee when staff turn the refund down', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        $order = wholesaleFeeDelivered(wholesaleFeePaid(), kept: 6);

        app(DecideRefund::class)->reject(RefundRequest::query()->sole(), $this->admin, 'The courier says all ten were taken.');

        expect(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00'])
            ->and(wholesaleFeeLeft($order))->toBe('150.00');
    });

    it('goes back through the gateway that took it when goods are returned, once the gateway says the money is back', function () {
        wholesaleFeeWorld();
        $order = wholesaleFeePaid('sslcommerz');
        platformFeeShip($order);
        app(RecordDeliveryOutcome::class)->handle($this->admin, $order->refresh(), new DeliveryOutcomeSubmission(outcome: DeliveryOutcome::Delivered));
        $line = $order->items()->sole();
        $return = OrderReturn::create([
            'order_id' => $order->id, 'business_account_id' => $order->business_account_id, 'source' => OrderStatusChangeSource::Staff,
            'status' => ReturnStatus::Received, 'reason' => ReturnReason::Other, 'requested_at' => now(), 'received_at' => now(), 'workflow_version' => 1,
        ]);
        $return->items()->create(['order_item_id' => $line->id, 'quantity' => 4, 'approved_quantity' => 4, 'received_quantity' => 4]);
        app(RefundOrderReturn::class)->handle($this->admin, $return->refresh());
        $refund = RefundRequest::query()->sole();
        // Accepted first; back in the customer's hands when it is asked about later.
        Http::swap(new Factory);
        $asked = 0;
        Http::fake(function (ClientRequest $request) use (&$asked) {
            return Http::response($asked++ === 0
                ? ['APIConnect' => 'DONE', 'status' => 'success', 'refund_ref_id' => 'REF-1']
                : ['APIConnect' => 'DONE', 'status' => 'refunded', 'refund_ref_id' => 'REF-1']);
        });

        app(DecideRefund::class)->approve($refund, $this->admin, 'Agreed with the business.');
        app(ProcessRefund::class)->handle($refund->refresh(), $this->admin, passwordConfirmed: true, twoFactorEnabled: true);
        expect(wholesaleFeeLeft($order))->toBe('150.00');

        app(SettleRefund::class)->handle($refund->refresh());

        expect($refund->refresh()->status->value)->toBe('processed')
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00', 'refunded returned 60.00 on 2000.00'])
            // It went to a card, not to the wallet.
            ->and(PlatformFeeEntry::query()->latest('id')->first()->wallet_transaction_id)->toBeNull();
    });

    it('gives the fee on returned products back with their price, and all of it once all of them are back', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        $this->travelTo(CarbonImmutable::parse('2026-11-01 10:00:00'));
        $order = wholesaleFeePaid();
        platformFeeShip($order);
        app(RecordDeliveryOutcome::class)->handle($this->admin, $order->refresh(), new DeliveryOutcomeSubmission(outcome: DeliveryOutcome::Delivered));

        // Three, then the other seven.
        foreach ([3, 7] as $quantity) {
            $line = $order->items()->sole();
            $return = OrderReturn::create([
                'order_id' => $order->id, 'business_account_id' => $order->business_account_id, 'source' => OrderStatusChangeSource::Staff,
                'status' => ReturnStatus::Received, 'reason' => ReturnReason::Other, 'requested_at' => now(), 'received_at' => now(), 'workflow_version' => 1,
            ]);
            $return->items()->create(['order_item_id' => $line->id, 'quantity' => $quantity, 'approved_quantity' => $quantity, 'received_quantity' => $quantity]);

            app(RefundOrderReturn::class)->handle($this->admin, $return->refresh());
            wholesaleFeeRefund(RefundRequest::query()->latest('id')->firstOrFail());
        }

        expect(wholesaleFeeRefunds())->toBe(['1545.00 with 45.00 on 1500.00', '3605.00 with 105.00 on 3500.00'])
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00', 'refunded returned 45.00 on 1500.00', 'refunded returned 105.00 on 3500.00'])
            // The delivery was made, and stays paid.
            ->and(wholesaleFeeWallet())->toBe('5900.00');
    });

    it('gives back what the order was charged, whatever the rate is by then', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        $order = wholesaleFeePaid();
        platformFeeRate(PlatformFeeCategory::Wholesale, '10');
        wholesaleFeeDelivered($order, kept: 6);

        expect(wholesaleFeeRefunds())->toBe(['2060.00 with 60.00 on 2000.00']);
    });

    it('says nothing of a fee on an order that had none', function () {
        wholesaleFeeWorld('0', '6000.00');
        $order = wholesaleFeeDelivered(wholesaleFeePaid(), kept: 6);

        expect(wholesaleFeeRefunds())->toBe(['2000.00 with  on '])
            ->and(platformFeeEntries($order))->toBe([]);
    });
});
