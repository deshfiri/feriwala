<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Documents\BillingDocument;
use App\Domain\Order\Actions\SettleStorefrontProfit;
use App\Domain\Order\Enums\DeliveryChargeStatus;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Order\Queries\StorefrontProfitSummary;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Website\Enums\CredentialScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The Platform fee on Partner Selling (D140), from the order to the money: the
 * rate an order is placed under, what comes off its profit and when, and what is
 * given back when products come back.
 *
 * One unit at ৳1,000 with ৳600 wholesale and ৳100 delivery, cash on delivery at
 * 1%: the customer pays ৳1,100, the fee is ৳10 and the profit ৳390.
 */

beforeEach(fn () => platformFeeWorld());

describe('what an order is placed under', function () {
    it('keeps its rate, the other payment method\'s rate and the amount, on the products alone', function () {
        platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');

        $order = platformFeeOrder();

        // ৳100 of delivery is in the ৳1,100 the customer pays and never in the fee.
        expect($order->total->toDecimal())->toBe('1100.00')
            ->and($order->platformFee->category)->toBe(PlatformFeeCategory::PartnerCod)
            ->and($order->platformFee->payment_method)->toBe('cod')
            ->and($order->platformFee->percent)->toBe('1.00')
            ->and($order->platformFee->rate_version)->toBe(1)
            ->and($order->platformFee->base_amount->toDecimal())->toBe('1000.00')
            ->and($order->platformFee->amount->toDecimal())->toBe('10.00')
            ->and($order->platformFee->other_category)->toBe(PlatformFeeCategory::PartnerOnline)
            ->and($order->platformFee->other_percent)->toBe('2.00')
            ->and($order->platformFee->other_rate_version)->toBe(2)
            ->and($order->platformFee->created_at->equalTo($order->created_at))->toBeTrue();
    });

    it('takes the online rate on an order paid online', function () {
        platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');

        $order = platformFeeOrder('online');

        expect($order->platformFee->category)->toBe(PlatformFeeCategory::PartnerOnline)
            ->and($order->platformFee->percent)->toBe('2.00')
            ->and($order->platformFee->amount->toDecimal())->toBe('20.00')
            ->and($order->platformFee->other_percent)->toBe('1.00');
    });

    it('is worked out after the order\'s discount', function () {
        $order = platformFeeOrder(lines: [[$this->product, 2, '1000.00']], discount: '200.00');

        expect($order->platformFee->base_amount->toDecimal())->toBe('1800.00')
            ->and($order->platformFee->amount->toDecimal())->toBe('18.00');
    });

    it('rounds to the paisa, half away from zero', function () {
        platformFeeRate(PlatformFeeCategory::PartnerCod, '1.25');
        $odd = platformFeeProduct('333.40', '200.00');

        // 1.25% of ৳333.40 is ৳4.1675.
        expect(platformFeeOrder(lines: [[$odd, 1, '333.40']])->platformFee->amount->toDecimal())->toBe('4.17');
    });

    it('is nothing at 0% and nothing while switched off, and the order still says which', function (string $percent, bool $enabled) {
        platformFeeRate(PlatformFeeCategory::PartnerCod, $percent, $enabled);

        $order = platformFeeOrder();
        platformFeeDeliver($order);
        platformFeeSweep();

        expect($order->platformFee->percent)->toBe('0.00')
            ->and($order->platformFee->amount->toDecimal())->toBe('0.00')
            ->and(platformFeeProfit($order)->released_amount->toDecimal())->toBe('400.00')
            ->and(platformFeeEntries($order))->toBe([])
            ->and(app(StorefrontProfitSummary::class)->forOrder($order)['breakdown']['platform_fee'])->toBeNull();
    })->with(['0%' => ['0', true], 'off at 5%' => ['5', false]]);

    it('is for orders placed after a change only: one placed before keeps its rate to the end', function () {
        $before = platformFeeOrder();
        platformFeeRate(PlatformFeeCategory::PartnerCod, '5');
        $after = platformFeeOrder();

        platformFeeDeliver($before);
        platformFeeDeliver($after);
        platformFeeSweep();

        // ৳1,000 − ৳600 − ৳10, and ৳1,000 − ৳600 − ৳50.
        expect(platformFeeProfit($before)->released_amount->toDecimal())->toBe('390.00')
            ->and(platformFeeProfit($after)->released_amount->toDecimal())->toBe('350.00')
            ->and($after->platformFee->rate_version)->toBe(2);
    });

    it('is never in what the customer pays or is shown', function () {
        $with = platformFeeOrder();
        platformFeeRate(PlatformFeeCategory::PartnerCod, '0');
        $without = platformFeeOrder();

        expect($with->total->toDecimal())->toBe($without->total->toDecimal());

        // The customer's own invoice, and what the shop reads to show them their order.
        $this->actingAs($this->admin)->get(route('admin.orders.invoices.print', ['orders' => [$with->public_id]]))
            ->assertOk()
            ->assertSee('1,100.00')
            ->assertDontSee('Platform fee');

        [$credential, $secret] = storefrontCredential($this->website, [CredentialScope::OrdersRead]);
        $read = storefrontCall($credential, $secret, 'orders/'.$with->public_id)->assertOk();

        expect($read->getContent())->not->toContain('platform_fee');
    });

    it('cannot be changed or removed afterwards', function (Closure $change) {
        $order = platformFeeOrder();
        platformFeeDeliver($order);
        platformFeeSweep();

        expect(fn () => DB::transaction($change))->toThrow(QueryException::class)
            ->and($order->platformFee->refresh()->amount->toDecimal())->toBe('10.00')
            ->and(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00']);
    })->with([
        'the order\'s rate' => fn () => DB::table('platform_fees')->update(['percent' => '0.00']),
        'the order\'s record' => fn () => DB::table('platform_fees')->delete(),
        'an amount taken' => fn () => DB::table('platform_fee_entries')->update(['amount' => '1.00']),
        'the record of it' => fn () => DB::table('platform_fee_entries')->delete(),
    ]);
});

describe('what it takes from a cash on delivery sale', function () {
    it('comes off the profit once, 24 hours after delivery, with the payment behind it on record', function () {
        $order = platformFeeDeliver(platformFeeOrder());

        // Worked out at delivery, and nothing taken yet.
        $breakdown = platformFeeProfit($order)->breakdown;
        expect(platformFeeProfit($order)->profit_amount->toDecimal())->toBe('390.00')
            ->and($breakdown['formula_version'])->toBe(StorefrontProfitCalculator::PLATFORM_FEE_FORMULA)
            ->and($breakdown['platform_fee'])->toBe('10.00')
            ->and($breakdown['platform_fee_percent'])->toBe('1.00')
            ->and($breakdown['platform_fee_products'])->toBe('1000.00')
            // Never both.
            ->and($breakdown['cod_charge'])->toBe('0.00')
            // ৳600 wholesale, ৳100 delivery and the fee.
            ->and($breakdown['banij_receivable'])->toBe('710.00')
            ->and(platformFeeEntries($order))->toBe([]);

        platformFeeSweep();
        platformFeeSweep(2);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        $profit = platformFeeProfit($order);
        $entry = PlatformFeeEntry::query()->sole();
        $audit = AuditLog::query()->where('action', 'platform_fee.collected')->sole();

        expect($profit->status)->toBe(StorefrontProfitStatus::Released)
            ->and(platformFeeBalance())->toBe('390.00')
            ->and(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00'])
            ->and($entry->category)->toBe(PlatformFeeCategory::PartnerCod)
            ->and($entry->percent)->toBe('1.00')
            ->and($entry->wallet_transaction_id)->toBe($profit->wallet_transaction_id)
            ->and($entry->subject->is($profit))->toBeTrue()
            ->and($audit->after['order'])->toBe($order->reference)
            ->and($audit->after['amount'])->toBe('10.00');
    });

    it('is on the reduced amount when the customer pays less at the door: all of it off the products', function () {
        // ৳900 of the ৳1,100: ৳200 off, so the products came to ৳800.
        $order = platformFeeDeliver(platformFeeOrder(), fields: ['collectedCod' => platformFeeTaka('900.00'), 'adjustmentReason' => 'The box was dented.']);
        platformFeeSweep();

        // ৳1,000 − ৳600 − ৳8 − ৳200.
        expect(platformFeeProfit($order)->breakdown['platform_fee_products'])->toBe('800.00')
            ->and(platformFeeEntries($order))->toBe(['collected settled 8.00 on 800.00'])
            ->and(platformFeeBalance())->toBe('192.00');
    });

    it('is nothing, never below zero, when the customer was let off more than the products came to', function () {
        $order = platformFeeDeliver(platformFeeOrder(), fields: ['collectedCod' => platformFeeTaka('50.00'), 'adjustmentReason' => 'Most of it was refused.']);
        platformFeeSweep();

        expect(platformFeeProfit($order)->breakdown['platform_fee'])->toBe('0.00')
            ->and(platformFeeEntries($order))->toBe([]);
    });

    it('is in the loss charged for a deep reduction, and on record as taken with it', function () {
        // ৳300 collected: ৳1,000 − ৳600 − ৳2 (1% of ৳200) − ৳800.
        $order = platformFeeDeliver(platformFeeOrder(), fields: ['collectedCod' => platformFeeTaka('300.00'), 'adjustmentReason' => 'Most of it was refused.']);
        platformFeeSweep();
        platformFeeSweep(2);

        $charge = OrderDeliveryCharge::query()->where('order_id', $order->id)->sole();

        expect($charge->amount->toDecimal())->toBe('402.00')
            ->and($charge->status)->toBe(DeliveryChargeStatus::Outstanding)
            ->and(platformFeeEntries($order))->toBe(['collected settled 2.00 on 200.00'])
            ->and(PlatformFeeEntry::query()->sole()->subject->is($charge))->toBeTrue();
    });

    it('is in what the Partner owes for a sale below its wholesale price (D86)', function () {
        $order = platformFeeOrder();
        $this->product->refresh()->forceFill(['wholesale_price' => platformFeeTaka('1000.00')])->save();
        platformFeeDeliver($order);
        platformFeeSweep();

        $payable = PartnerPayable::query()->where('order_id', $order->id)->sole();

        expect($payable->original_amount->toDecimal())->toBe('10.00')
            ->and(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00'])
            ->and(PlatformFeeEntry::query()->sole()->subject->is($payable))->toBeTrue();
    });

    it('is taken on a sale that comes to exactly nothing after it', function () {
        $order = platformFeeOrder();
        $this->product->refresh()->forceFill(['wholesale_price' => platformFeeTaka('990.00')])->save();
        platformFeeDeliver($order);
        platformFeeSweep();

        expect(platformFeeProfit($order)->status_reason)->toBe('zero_profit')
            ->and(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00'])
            ->and(platformFeeBalance())->toBe('0.00');
    });

    it('is on the units kept of a partial delivery', function () {
        $order = platformFeeOrder(lines: [[$this->product, 2, '1000.00']]);
        platformFeeDeliver($order, DeliveryOutcome::PartiallyDelivered, [
            'returnStatus' => ReturnProgress::Pending,
            'keptQuantities' => [$order->items()->sole()->public_id => 1],
        ]);
        platformFeeSweep();

        // One of two kept: ৳1,000 − ৳600 − ৳10.
        expect(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00'])
            ->and(platformFeeBalance())->toBe('390.00');
    });
});

describe('what it takes from an order paid online', function () {
    it('stands beside the payment gateway fee, each on its own line and neither in the other', function () {
        platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');
        $order = platformFeeOrder('online');
        platformFeePay($order);
        platformFeeDeliver($order);
        platformFeeSweep();

        // 2% of the ৳1,000 of products; 3% of the ৳1,100 the customer paid.
        $breakdown = platformFeeProfit($order)->breakdown;
        expect($breakdown['platform_fee'])->toBe('20.00')
            ->and($breakdown['gateway_fee'])->toBe('33.00')
            ->and(platformFeeBalance())->toBe('347.00')
            ->and(platformFeeEntries($order))->toBe(['collected settled 20.00 on 1000.00'])
            ->and(PlatformFeeEntry::query()->sole()->category)->toBe(PlatformFeeCategory::PartnerOnline);
    });

    it('leaves the gateway fee as it was while its own rate is 0%', function () {
        $order = platformFeeOrder('online');
        platformFeePay($order);
        platformFeeDeliver($order);
        platformFeeSweep();

        expect(platformFeeBalance())->toBe('367.00')
            ->and(platformFeeEntries($order))->toBe([]);
    });
});

describe('what is given back', function () {
    it('gives back nothing on an order cancelled before anything was taken', function () {
        $order = platformFeeOrder();
        DB::table('orders')->where('id', $order->id)->update(['cancelled_at' => now()]);
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        platformFeeSweep(3);

        expect(platformFeeEntries($order))->toBe([]);
    });

    it('gives all of it back when every product comes back, once', function () {
        $order = platformFeeDeliver(platformFeeOrder());
        platformFeeSweep();

        platformFeeReturn($order, 1);
        app(SettleStorefrontProfit::class)->sync($order->refresh());
        platformFeeSweep(3);

        $given = PlatformFeeEntry::query()->where('type', PlatformFeeEntry::REFUNDED)->sole();

        expect(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00', 'refunded returned 10.00 on 1000.00'])
            ->and(platformFeeBalance())->toBe('0.00')
            // The debit that took the profit back, less the fee.
            ->and($given->walletTransaction->amount->toDecimal())->toBe('390.00')
            ->and(AuditLog::query()->where('action', 'platform_fee.refunded')->count())->toBe(1);
    });

    it('gives back the share of the products that came back', function () {
        $order = platformFeeDeliver(platformFeeOrder(lines: [[$this->product, 2, '1000.00']]));
        platformFeeSweep();
        expect(platformFeeBalance())->toBe('780.00');

        platformFeeReturn($order, 1);

        // One unit kept: ৳1,000 − ৳600 − ৳10.
        expect(platformFeeEntries($order))->toBe(['collected settled 20.00 on 2000.00', 'refunded returned 10.00 on 1000.00'])
            ->and(platformFeeBalance())->toBe('390.00');
    });

    it('takes nothing on products that came back before the profit was paid', function () {
        $order = platformFeeDeliver(platformFeeOrder(lines: [[$this->product, 2, '1000.00']]));
        platformFeeReturn($order, 1);
        platformFeeSweep();

        expect(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00'])
            ->and(platformFeeBalance())->toBe('390.00');
    });

    it('forgives a loss charged for a sale that is then cancelled, with the fee in it', function () {
        $order = platformFeeOrder();
        $this->product->refresh()->forceFill(['wholesale_price' => platformFeeTaka('1000.00')])->save();
        platformFeeDeliver($order);
        platformFeeSweep();

        DB::table('orders')->where('id', $order->id)->update(['cancelled_at' => now()]);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(platformFeeEntries($order))->toBe(['collected settled 10.00 on 1000.00', 'refunded cancelled 10.00 on 1000.00'])
            ->and(PartnerPayable::query()->where('order_id', $order->id)->sole()->remaining()->toDecimal())->toBe('0.00');
    });

    it('pays its share where taking the profit back does not carry it: a product sold at a loss came back', function () {
        // ৳500 a unit, ৳700 wholesale by the day it is paid.
        $losing = platformFeeProduct('500.00', '450.00');
        $order = platformFeeOrder(lines: [[$this->product, 1, '1000.00'], [$losing, 1, '500.00']]);
        $losing->refresh()->forceFill(['wholesale_price' => platformFeeTaka('700.00')])->save();
        platformFeeDeliver($order);
        platformFeeSweep();

        // ৳1,500 − ৳1,300 − ৳15.
        expect(platformFeeBalance())->toBe('185.00');

        platformFeeReturn($order, 1, $order->items()->where('product_id', $losing->id)->value('id'));
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        expect(platformFeeEntries($order))->toBe(['collected settled 15.00 on 1500.00', 'refunded returned 5.00 on 500.00'])
            ->and(platformFeeBalance())->toBe('190.00')
            ->and(PlatformFeeEntry::query()->where('type', PlatformFeeEntry::REFUNDED)->sole()->walletTransaction->amount->toDecimal())->toBe('5.00');
    });

    it('pays its share of a loss charged for reduced cash as the kind of money it was taken from', function () {
        // Platform credit only: ৳402 of it is charged.
        websiteTestWallet($this->account, '1000.00');
        $order = platformFeeDeliver(platformFeeOrder(), fields: ['collectedCod' => platformFeeTaka('300.00'), 'adjustmentReason' => 'Most of it was refused.']);
        platformFeeSweep();
        expect(platformFeeBalance())->toBe('598.00');

        platformFeeReturn($order, 1);
        app(SettleStorefrontProfit::class)->sync($order->refresh());

        $paid = WalletTransaction::query()->where('idempotency_key', 'like', 'platform-fee-returned:%')->sole();
        $entry = LedgerEntry::query()->where('wallet_transaction_id', $paid->id)->sole();

        expect(platformFeeEntries($order))->toBe(['collected settled 2.00 on 200.00', 'refunded returned 2.00 on 200.00'])
            ->and($paid->amount->toDecimal())->toBe('2.00')
            ->and($paid->type)->toBe(LedgerTransactionType::ReturnAdjustment)
            ->and($entry->balance_type)->toBe(BalanceType::PlatformCredit)
            ->and(platformFeeBalance())->toBe('600.00');
    });
});

describe('an order placed before it', function () {
    it('finishes under the COD fee, on the products and the delivery charge, and is still called that', function () {
        $order = platformFeeForget(platformFeeOrder());
        platformFeeDeliver($order);
        platformFeeSweep();

        // 1% of ৳1,100.
        $breakdown = app(StorefrontProfitSummary::class)->forOrder($order)['breakdown'];
        expect(platformFeeProfit($order)->breakdown['formula_version'])->toBe(StorefrontProfitCalculator::COD_FEE_FORMULA)
            ->and(platformFeeBalance())->toBe('389.00')
            ->and($breakdown['cod_charge']['amount'])->toBe('11.00')
            ->and($breakdown['platform_fee'])->toBeNull()
            ->and($breakdown['platform_fee_percent'])->toBeNull()
            ->and(PlatformFee::query()->count())->toBe(0)
            ->and(PlatformFeeEntry::query()->count())->toBe(0);

        platformFeeReturn($order, 1);
        expect(platformFeeBalance())->toBe('0.00')
            ->and(PlatformFeeEntry::query()->count())->toBe(0);
    });

    it('keeps the figures of a profit already paid when the new rate is set', function () {
        $order = platformFeeForget(platformFeeOrder());
        platformFeeDeliver($order);
        platformFeeSweep();
        $before = platformFeeProfit($order)->only(['breakdown', 'formula_version', 'cod_charge_percent']);

        platformFeeRate(PlatformFeeCategory::PartnerCod, '20');
        app(SettleStorefrontProfit::class)->sync(Order::query()->findOrFail($order->id));

        expect(platformFeeProfit($order)->only(['breakdown', 'formula_version', 'cod_charge_percent']))->toEqual($before)
            ->and(platformFeeBalance())->toBe('389.00');
    });
});

describe('what the Partner and staff are shown', function () {
    it('shows the Partner the rate and the amount, beside the rest of the calculation', function () {
        app(OpenWallet::class)->handle($this->account);
        $order = platformFeeDeliver(platformFeeOrder());

        $this->actingAs($this->account->owner)->get(route('wallet.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('storefront_profits.data.0.breakdown.platform_fee.amount', '10.00')
                ->where('storefront_profits.data.0.breakdown.platform_fee_percent', '1')
                ->where('storefront_profits.data.0.breakdown.platform_fee_products.amount', '1000.00')
                ->where('storefront_profits.data.0.breakdown.cod_charge.amount', '0.00')
                ->where('storefront_profits.data.0.profit.amount', '390.00'));

        $this->actingAs($this->account->owner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('profit.breakdown.platform_fee.amount', '10.00'));
    });

    it('shows an online order both fees, each with its own rate', function () {
        platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');
        $order = platformFeeOrder('online');
        platformFeePay($order);
        platformFeeDeliver($order);

        $this->actingAs($this->account->owner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('profit.breakdown.platform_fee.amount', '20.00')
                ->where('profit.breakdown.platform_fee_percent', '2')
                ->where('profit.breakdown.gateway_fee.amount', '33.00')
                ->where('profit.breakdown.gateway_fee_percent', '3'));
    });

    it('states it on the settlement statement, apart from the payment gateway fee', function () {
        platformFeeRate(PlatformFeeCategory::PartnerOnline, '2');
        $order = platformFeeOrder('online');
        platformFeePay($order);
        platformFeeDeliver($order);

        $rows = collect(app(BillingDocument::class)->settlement(app(StorefrontProfitSummary::class)->forOrder($order), $order, $this->account)['totals'])
            ->mapWithKeys(fn (array $row): array => [$row['label'] => $row['value']]);

        expect($rows['Less: Platform fee (2%)'])->toBe('−20.00')
            ->and($rows['Less: payment gateway fee'])->toBe('−33.00')
            ->and($rows->keys()->filter(fn (string $label): bool => str_contains($label, 'cash on delivery')))->toHaveCount(0);
    });

    it('shows staff the same figures on the order and on the profit', function () {
        $order = platformFeeDeliver(platformFeeOrder());

        $this->actingAs($this->admin)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.storefront_profit.summary.breakdown.platform_fee.amount', '10.00'));
        $this->actingAs($this->admin)->get(route('admin.storefront-profits.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('profits.data.0.platform_fee.amount', '10.00')
                ->where('profits.data.0.platform_fee_percent', '1')
                ->where('profits.data.0.cod_charge', null));
    });
});
