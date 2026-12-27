<?php

use App\Domain\Billing\Jobs\SettleGatewayNotification;
use App\Domain\Order\Actions\InitiateOrderPayment;
use App\Domain\Order\Actions\ReleaseCollectableReceivables;
use App\Domain\Order\Enums\ReceivableCollectionStatus;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderPlatformReceivable;
use App\Domain\Order\Models\OrderReceivableCollection;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/*
 * The Platform fee on an order paid to the Partner's own payment gateway (D36,
 * D140). Banij never holds that money, so there is no profit of its to take a fee
 * from: the fee is added to what the Partner owes Banij for the order, and is
 * taken from the Wallet with the rest of it.
 *
 * Two units at ৳2,600 with ৳60 delivery, which are ৳2,500 each to Banij. At 2%
 * the fee is ৳104 on ৳5,200 of products, so the Partner owes ৳5,000 + ৳60 + ৳104.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-01 08:00:00'));
    partnerCheckoutWorld();
    $this->staff = $this->admin;
});

/** Money the Partner has put in their Wallet. */
function ownGatewayFeeTopUp(string $amount): void
{
    $wallet = Wallet::query()->where('business_account_id', test()->account->id)->first()
        ?? app(OpenWallet::class)->handle(test()->account);

    app(WalletService::class)->credit($wallet, LedgerTransactionType::TopUpCredit, platformFeeTaka($amount), new PostingContext(
        source: 'test',
        description: 'Topped up',
        idempotencyKey: 'own-gateway-fee-top-up:'.Str::random(12),
    ));
}

/** Two units, which the customer has paid the Partner for at the Partner's own gateway. */
function ownGatewayFeeOrder(): Order
{
    $order = partnerCheckoutPlace();
    app(InitiateOrderPayment::class)->handle($order);
    $payment = $order->payment()->firstOrFail();
    SettleGatewayNotification::dispatchSync($payment->id, partnerCheckoutPays($payment), 'ipn');

    return $order->refresh();
}

/**
 * What the Partner owes Banij for the order: each part, and the whole of it.
 *
 * @return array<string, string>
 */
function ownGatewayFeeOwed(Order $order): array
{
    $receivable = OrderPlatformReceivable::query()->where('order_id', $order->id)->sole();

    return [
        ...$receivable->lines->mapWithKeys(fn ($line): array => [$line->component->value => $line->line_amount->toDecimal()])->all(),
        'all of it' => $receivable->total->toDecimal(),
    ];
}

it('is part of what the Partner owes Banij, and is taken from the Wallet with it, once', function () {
    platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');
    ownGatewayFeeTopUp('6000.00');

    $order = ownGatewayFeeOrder();
    $collection = OrderReceivableCollection::query()->where('order_id', $order->id)->sole();
    $entry = PlatformFeeEntry::query()->where('platform_fee_id', $order->platformFee->id)->sole();

    expect(ownGatewayFeeOwed($order))->toBe([
        'product_recovery' => '5000.00',
        'delivery_charge' => '60.00',
        'platform_fee' => '104.00',
        'all of it' => '5164.00',
    ])
        ->and($collection->status)->toBe(ReceivableCollectionStatus::Collected)
        ->and(platformFeeBalance())->toBe('836.00')
        ->and(platformFeeEntries($order))->toBe(['collected receivable 104.00 on 5200.00'])
        ->and($entry->wallet_transaction_id)->toBe($collection->wallet_transaction_id)
        ->and($entry->subject->is($collection))->toBeTrue();

    // The gateway tells us again, and the sweep looks again.
    app(ReleaseCollectableReceivables::class)->forPayment($order->payment);
    app(ReleaseCollectableReceivables::class)->forAccount($this->account->id);

    expect(platformFeeBalance())->toBe('836.00')
        ->and(platformFeeEntries($order))->toHaveCount(1);
});

it('is taken only when the Wallet covers the whole of what is owed', function () {
    platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');
    ownGatewayFeeTopUp('5100.00');

    // Enough for the products and the delivery, but not for the fee too.
    $order = ownGatewayFeeOrder();

    expect(platformFeeEntries($order))->toBe([])
        ->and(platformFeeBalance())->toBe('5100.00');

    ownGatewayFeeTopUp('64.00');

    expect(platformFeeEntries($order))->toBe(['collected receivable 104.00 on 5200.00'])
        ->and(platformFeeBalance())->toBe('0.00');
});

it('is not taken again when the order is delivered, and is in the profit the Partner is shown', function () {
    platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');
    ownGatewayFeeTopUp('6000.00');
    $order = ownGatewayFeeOrder();

    platformFeeDeliver($order);
    platformFeeSweep();

    $profit = platformFeeProfit($order);

    // The customer paid ৳5,260: less ৳3,000 at wholesale, ৳60 delivery and the ৳104 fee.
    expect($profit->status)->toBe(StorefrontProfitStatus::ReportedOnly)
        ->and($profit->profit_amount->toDecimal())->toBe('2096.00')
        ->and(platformFeeEntries($order))->toBe(['collected receivable 104.00 on 5200.00'])
        ->and(platformFeeBalance())->toBe('836.00');
});

it('adds nothing, and says nothing, while the online rate is 0%', function () {
    ownGatewayFeeTopUp('6000.00');

    $order = ownGatewayFeeOrder();

    expect(ownGatewayFeeOwed($order))->toBe([
        'product_recovery' => '5000.00',
        'delivery_charge' => '60.00',
        'all of it' => '5060.00',
    ])
        ->and(platformFeeEntries($order))->toBe([])
        ->and(platformFeeBalance())->toBe('940.00');
});

it('is still to come in the report until the Wallet covers what is owed, then collected, once each', function () {
    platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');
    ownGatewayFeeTopUp('5100.00');
    $toCome = [
        'partner_online' => '0.00 - 0.00 = 0.00, 104.00 to come',
        'total' => '0.00 - 0.00 = 0.00, 104.00 to come',
    ];

    // Placed, and the customer yet to pay the Partner.
    $order = partnerCheckoutPlace();
    app(InitiateOrderPayment::class)->handle($order);
    // Fixed as the order was placed: a later rate is not its own.
    platformFeeRate(PlatformFeeCategory::PartnerOnline, '9');
    expect(feeReportFigures())->toBe($toCome);

    // Paid, and the Wallet short of what is owed.
    $payment = $order->payment()->firstOrFail();
    SettleGatewayNotification::dispatchSync($payment->id, partnerCheckoutPays($payment), 'ipn');
    expect(feeReportFigures())->toBe($toCome)
        ->and(feeReportRecords())->toBe(["pending 104.00 on {$order->reference}"]);

    ownGatewayFeeTopUp('64.00');
    $collected = [
        'partner_online' => '104.00 - 0.00 = 104.00, 0.00 to come',
        'total' => '104.00 - 0.00 = 104.00, 0.00 to come',
    ];
    expect(feeReportFigures())->toBe($collected)
        ->and(feeReportRecords())->toBe(["collected 104.00 on {$order->reference}"]);

    platformFeeDeliver($order->refresh());
    platformFeeSweep();
    expect(feeReportFigures())->toBe($collected);
});
