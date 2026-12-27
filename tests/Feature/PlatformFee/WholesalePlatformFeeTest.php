<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\InvoiceLine;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\Models\TaxRule;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wholesale\Models\Cart;
use App\Support\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The Platform fee on wholesale buying (D140), from the cart to the order's payment: part
 * of what the order comes to, worked out on its products after their discount, and taken
 * with their payment, the same however that is made.
 *
 * Ten panjabis at ৳500 and a ৳100 delivery: at 3% the fee is ৳150 and the order ৳5,250.
 */

/** The checkout's own figures, as "products 5000.00, fee 150.00, total 5250.00". */
function wholesaleFeeQuoted(): string
{
    $quote = wholesaleFeeQuote();

    return "products {$quote->platformFee->products->toDecimal()}, fee {$quote->platformFee->amount->toDecimal()}, total {$quote->total->toDecimal()}";
}

describe('what it comes to', function () {
    it('adds the fee to the order and takes it with the payment, the same however that is made', function (string $method, ?string $fromWallet, string $wallet, string $atGateway, string $left) {
        wholesaleFeeWorld(wallet: $wallet);
        wholesaleFeeCart();

        wholesaleFeePlace($method, $fromWallet)->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();

        expect(wholesaleFeeTotals($order))->toBe('products 5000.00, discount 0.00, delivery 100.00, fee 150.00, total 5250.00');

        if ($method !== 'wallet') {
            // Nothing is taken until the gateway says the money is in, and once however often it says so.
            expect($order->payment->amount->toDecimal())->toBe($atGateway)
                ->and(platformFeeEntries($order))->toBe([]);

            wholesaleFeeNotify($order->payment)->assertOk();
            wholesaleFeeNotify($order->payment)->assertOk();
            app(ExpireUnpaidOrders::class)->handle();
        }

        $entry = PlatformFeeEntry::query()->sole();
        $debit = WalletTransaction::query()->where('type', LedgerTransactionType::WholesaleOrderDebit->value)->first();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00'])
            ->and($entry->subject->is($order->payment))->toBeTrue()
            // The wallet's own entry, when the wallet paid all of it or a part.
            ->and($entry->wallet_transaction_id)->toBe($debit?->id)
            ->and(wholesaleFeeWallet())->toBe($left);
    })->with([
        'from the wallet' => ['wallet', null, '6000.00', '', '750.00'],
        'online' => ['sslcommerz', null, '1000.00', '5250.00', '1000.00'],
        'part from the wallet, the rest online' => ['sslcommerz', '2000.00', '2000.00', '3250.00', '0.00'],
    ]);

    it('is worked out on the products after a coupon, never on what they cost before it', function () {
        wholesaleFeeWorld();
        testWholesaleProfitRule();
        wholesaleFeeCart();
        Coupon::create([
            'code' => 'BULK10', 'name' => 'Bulk buyer', 'discount_type' => DiscountType::Percentage, 'value' => 1000,
            'currency_code' => 'BDT', 'applies_to' => CouponScope::WholesaleOrder, 'per_account_limit' => 1,
            'effective_from' => now()->subDay(), 'is_active' => true,
        ]);
        $this->put(route('wholesale.checkout.coupon.apply'), ['code' => 'BULK10'])->assertSessionHasNoErrors();

        // ৳500 off: 3% of ৳4,500.
        expect(wholesaleFeeQuoted())->toBe('products 4500.00, fee 135.00, total 4735.00');

        wholesaleFeePlace()->assertSessionHasNoErrors();

        expect(wholesaleFeeTotals(wholesaleFeeOrder()))->toBe('products 5000.00, discount 500.00, delivery 100.00, fee 135.00, total 4735.00');
    });

    it('is never worked out on delivery or tax, wherever the tax is', function (bool $inclusive, string $expected) {
        wholesaleFeeWorld();
        wholesaleFeeCart();
        TaxRate::factory()->create();
        $inclusive ? TaxRule::factory()->inclusive()->create() : TaxRule::factory()->create();

        expect(wholesaleFeeQuoted())->toBe($expected);
    })->with([
        // 15% of ৳5,100 is ৳765 more to pay, and none of it is in what the fee is on.
        'on top of the price' => [false, 'products 5000.00, fee 150.00, total 6015.00'],
        // ৳5,000 ÷ 1.15 leaves ৳4,347.83 for the products themselves.
        'inside the price' => [true, 'products 4347.83, fee 130.43, total 5230.43'],
    ]);

    it('is rounded to the paisa, once, on all the products together', function (string $percent, string $fee) {
        wholesaleFeeWorld($percent);
        wholesaleFeeCart([[wholesaleFeeProduct('Cap', '33.33'), 1], [wholesaleFeeProduct('Belt', '66.67'), 1], [wholesaleFeeProduct('Socks', '0.50'), 1]]);

        // ৳100.50 of products in three lines.
        expect(wholesaleFeeQuote()->platformFee->amount->toDecimal())->toBe($fee);
    })->with([
        'half a paisa goes up' => ['1', '1.01'],
        'less than half goes down' => ['0.75', '0.75'],
        'the highest rate' => ['20', '20.10'],
    ]);

    it('follows the cart, line by line', function () {
        wholesaleFeeWorld();
        $cart = wholesaleFeeCart();
        expect(wholesaleFeeQuoted())->toBe('products 5000.00, fee 150.00, total 5250.00');

        $this->post(route('wholesale.cart.items.store'), ['product' => $this->scarf->slug, 'quantity' => 2])->assertSessionHasNoErrors();
        expect(wholesaleFeeQuoted())->toBe('products 5600.00, fee 168.00, total 5868.00');

        $this->delete(route('wholesale.cart.items.destroy', $cart->items()->orderBy('id')->firstOrFail()->public_id))->assertSessionHasNoErrors();
        expect(wholesaleFeeQuoted())->toBe('products 600.00, fee 18.00, total 718.00');
    });
});

describe('0%, and switched off', function () {
    it('charges nothing and leaves no line of it anywhere, and still keeps the rate the order was placed at', function (?array $rate) {
        wholesaleFeeWorld('0', '6000.00');

        if ($rate !== null) {
            platformFeeRate(PlatformFeeCategory::Wholesale, ...$rate);
        }

        $order = wholesaleFeePaid();

        expect(wholesaleFeeTotals($order))->toBe('products 5000.00, discount 0.00, delivery 100.00, fee 0.00, total 5100.00')
            ->and(wholesaleFeeWallet())->toBe('900.00')
            ->and(platformFeeEntries($order))->toBe([])
            ->and(PaymentAllocation::query()->where('type', AllocationType::PlatformFee->value)->exists())->toBeFalse()
            ->and(InvoiceLine::query()->where('type', AllocationType::PlatformFee->value)->exists())->toBeFalse()
            ->and($order->platformFee->percent)->toBe('0.00');

        // Set afterwards, it is not this order's.
        platformFeeRate(PlatformFeeCategory::Wholesale, '5');
        wholesaleFeeChange($order, [[$order->items()->firstOrFail(), 11]]);

        expect(wholesaleFeeTotals($order))->toBe('products 5500.00, discount 0.00, delivery 100.00, fee 0.00, total 5600.00');
    })->with([
        'never set' => [null],
        'on, at 0%' => [['0']],
        'off, with a rate waiting' => [['3', false]],
    ]);
});

describe('what is kept', function () {
    it('keeps the rate, its version, the products and the amount with the order, for good', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        $order = wholesaleFeePaid();
        $fee = PlatformFee::query()->sole();

        expect($fee->only(['order_id', 'business_account_id', 'supplier_payable_id', 'payment_method', 'percent', 'rate_version', 'other_category', 'other_percent']))->toBe([
            'order_id' => $order->id, 'business_account_id' => $this->account->id, 'supplier_payable_id' => null,
            'payment_method' => null, 'percent' => '3.00', 'rate_version' => 2, 'other_category' => null, 'other_percent' => null,
        ])
            ->and($fee->category)->toBe(PlatformFeeCategory::Wholesale)
            ->and($fee->base_amount->toDecimal())->toBe('5000.00')
            ->and($fee->amount->toDecimal())->toBe('150.00');

        $audit = AuditLog::query()->where('action', 'platform_fee.collected')->sole();

        expect($audit->after)->toMatchArray(['order' => $order->reference, 'category' => 'wholesale', 'percent' => '3.00', 'products' => '5000.00', 'amount' => '150.00', 'cause' => 'settled'])
            ->and($audit->account_id)->toBe($this->account->id);

        platformFeeRate(PlatformFeeCategory::Wholesale, '9');

        expect(wholesaleFeeTotals($order))->toContain('fee 150.00, total 5250.00')
            ->and($order->refresh()->platformFee->percent)->toBe('3.00');
    });

    it('has a line of its own in the payment and on the invoice, which add up to the order', function (string $method, ?string $fromWallet) {
        wholesaleFeeWorld(wallet: $method === 'wallet' ? '6000.00' : '2000.00');
        wholesaleFeeCart();
        wholesaleFeePlace($method, $fromWallet)->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();

        if ($method !== 'wallet') {
            wholesaleFeeNotify($order->payment)->assertOk();
        }

        $payments = Payment::query()->where('payable_id', $order->id)->pluck('id');
        $lines = PaymentAllocation::query()->whereIn('payment_id', $payments)->get();
        $printed = InvoiceLine::query()->whereIn('invoice_id', Invoice::query()->whereIn('payment_id', $payments)->pluck('id'))->get();
        $sum = fn ($rows, string $of): string => $rows->reduce(fn (Money $total, $row): Money => $total->plus($row->{$of}), Money::zero())->toDecimal();
        $feeOf = fn ($rows) => $rows->filter(fn ($row): bool => ($row->type instanceof AllocationType ? $row->type->value : $row->type) === 'platform_fee')->values();

        expect($sum($lines, 'amount'))->toBe('5250.00')
            ->and($sum($feeOf($lines), 'amount'))->toBe('150.00')
            ->and($feeOf($lines)->pluck('description')->unique()->values()->all())->toBe(['Platform fee (3%)'])
            ->and($feeOf($printed))->not->toBeEmpty()
            ->and($sum(Invoice::query()->whereIn('payment_id', $payments)->get(), 'total'))->toBe('5250.00');
    })->with([
        'from the wallet' => ['wallet', null],
        'online' => ['sslcommerz', null],
        'part from the wallet, the rest online' => ['sslcommerz', '2000.00'],
    ]);

    it('is refused by the database on anything but a wholesale order, and when the total does not carry it', function (Closure $change) {
        wholesaleFeeWorld(wallet: '6000.00');
        $order = wholesaleFeePaid();

        expect(fn () => DB::transaction(fn () => $change($order)))->toThrow(QueryException::class)
            ->and(wholesaleFeeTotals($order))->toContain('fee 150.00, total 5250.00');
    })->with([
        'a fee nothing pays for' => [fn (Order $order) => DB::table('orders')->where('id', $order->id)->update(['platform_fee' => '200.00'])],
        'changed with its total, but by no change of the order' => [fn (Order $order) => DB::table('orders')->where('id', $order->id)->update(['platform_fee' => '200.00', 'total' => '5300.00'])],
        'on a website order' => [fn (Order $order) => DB::table('orders')->where('id', $order->id)->update(['source' => 'website'])],
        'a record that names a way of paying' => [fn (Order $order) => DB::table('platform_fees')->insert([...(array) DB::table('platform_fees')->where('order_id', $order->id)->first(), 'id' => 999, 'public_id' => 'x', 'order_id' => null, 'payment_method' => 'cod'])],
    ]);

    it('is nothing of an order that only sends a Partner their own stock', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        $sent = Order::factory()->create([
            'business_account_id' => $this->account->id, 'source' => 'erp_wholesale', 'ships_partner_stock' => true,
            'subtotal' => platformFeeTaka('0.00'), 'delivery' => platformFeeTaka('100.00'), 'total' => platformFeeTaka('100.00'),
        ]);

        expect($sent->refresh()->platform_fee->toDecimal())->toBe('0.00')
            ->and($sent->platformFee)->toBeNull();
    });
});

describe('an order still awaiting payment when the rate changes', function () {
    it('is not paid at the old rate: it closes, nothing is charged, and it is placed again at the new one', function (Closure $pay) {
        wholesaleFeeWorld(wallet: '6000.00');
        $cart = wholesaleFeeCart();
        wholesaleFeePlace()->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        test()->gateway['status'] = 'PENDING';
        platformFeeRate(PlatformFeeCategory::Wholesale, '4');

        /** @var TestResponse $response */
        $response = $pay($order);
        $response->assertRedirect(route('wholesale.checkout.show'))
            ->assertSessionHasErrors(['platform_fee' => __('orders.refused.platform_fee_changed')]);

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->cancellation_reason)->toBe('The Platform fee changed before it was paid.')
            ->and($order->payment->status)->toBe(PaymentStatus::Cancelled)
            ->and(platformFeeEntries($order))->toBe([])
            ->and(wholesaleFeeWallet())->toBe('6000.00')
            ->and(StockItem::query()->where('product_id', $this->panjabi->id)->sole()->available)->toBe(100)
            ->and($cart->refresh()->items()->sole()->quantity)->toBe(10);

        // The new total, and the order at it.
        expect(wholesaleFeeQuoted())->toBe('products 5000.00, fee 200.00, total 5300.00');
        wholesaleFeePlace('wallet')->assertSessionHasNoErrors();

        expect(wholesaleFeeOrder()->is($order))->toBeFalse()
            ->and(wholesaleFeeTotals(wholesaleFeeOrder()))->toContain('fee 200.00, total 5300.00')
            ->and(wholesaleFeeWallet())->toBe('700.00');
    })->with([
        'going back to the gateway' => [fn (Order $order) => test()->post(route('wholesale.orders.payment.store', $order->public_id))],
        'paying from the wallet instead' => [fn (Order $order) => test()->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'wallet'])],
        'placing the same checkout again' => [fn () => test()->post(route('wholesale.orders.store'), ['fingerprint' => Cart::query()->sole()->confirmed_fingerprint])],
    ]);

    it('gives back what the wallet had set aside for its part of it', function () {
        wholesaleFeeWorld(wallet: '2000.00');
        wholesaleFeeCart();
        wholesaleFeePlace('sslcommerz', '2000.00')->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        $wallet = fn (): Wallet => Wallet::query()->where('business_account_id', $this->account->id)->sole();
        expect($wallet()->reserved->toDecimal())->toBe('2000.00');

        test()->gateway['status'] = 'PENDING';
        platformFeeRate(PlatformFeeCategory::Wholesale, '4');
        $this->post(route('wholesale.orders.payment.store', $order->public_id))->assertSessionHasErrors('platform_fee');

        expect($wallet()->reserved->toDecimal())->toBe('0.00')
            ->and($wallet()->usableBalance()->toDecimal())->toBe('2000.00')
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor($wallet()))->toBe([]);
    });

    it('is honoured at the total its payment page showed, once the money is in', function () {
        wholesaleFeeWorld();
        wholesaleFeeCart();
        wholesaleFeePlace()->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        platformFeeRate(PlatformFeeCategory::Wholesale, '4');

        wholesaleFeeNotify($order->payment)->assertOk();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(wholesaleFeeTotals($order))->toContain('fee 150.00, total 5250.00')
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00']);
    });

    it('stays as it was while the gateway cannot say whether it was paid on the page it opened', function (Closure $pay) {
        wholesaleFeeWorld(wallet: '6000.00');
        wholesaleFeeCart();
        wholesaleFeePlace()->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        test()->gateway['APIConnect'] = 'FAILED';
        platformFeeRate(PlatformFeeCategory::Wholesale, '4');

        $pay($order);

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->payment->status)->toBe(PaymentStatus::Initiated)
            ->and(StockItem::query()->where('product_id', $this->panjabi->id)->sole()->available)->toBe(90)
            ->and(wholesaleFeeWallet())->toBe('6000.00');

        // It had been paid there all along, and the notice arrives.
        wholesaleFeeNotify($order->payment)->assertOk();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00']);
    })->with([
        'going back to the gateway' => [fn (Order $order) => test()->post(route('wholesale.orders.payment.store', $order->public_id))
            ->assertSessionHasErrors(['order' => __('orders.refused.payment_unconfirmed')])],
        'paying from the wallet instead' => [fn (Order $order) => test()->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'wallet'])
            ->assertSessionHasErrors(['order' => __('orders.refused.payment_unconfirmed')])],
        'placing the same checkout again' => [fn (Order $order) => test()->post(route('wholesale.orders.store'), ['fingerprint' => Cart::query()->sole()->confirmed_fingerprint])
            ->assertRedirect(route('wholesale.orders.show', $order->public_id))],
        'paying it in the app' => [function (Order $order) {
            Sanctum::actingAs(test()->account->owner);
            test()->postJson(route('mobile.v1.wholesale.orders.payment.store', $order->public_id))
                ->assertUnprocessable()->assertJsonValidationErrors(['order' => __('orders.refused.payment_unconfirmed')]);
        }],
        'placing it again in the app' => [function (Order $order) {
            Sanctum::actingAs(test()->account->owner);
            test()->postJson(route('mobile.v1.wholesale.orders.store'), ['fingerprint' => Cart::query()->sole()->confirmed_fingerprint])
                ->assertOk()->assertJsonPath('data.id', $order->public_id)
                ->assertJsonPath('redirect_url', null)->assertJsonPath('message', __('orders.refused.payment_unconfirmed'));
        }],
    ]);

    it('is paid and not closed when the gateway says so before its notice arrives', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        wholesaleFeeCart();
        wholesaleFeePlace()->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        $paid = ['status' => 'VALID', 'val_id' => 'val-1', 'tran_id' => $order->payment->reference, 'currency_amount' => '5250.00', 'currency_type' => 'BDT'];
        test()->gateway->exchangeArray([...$paid, 'APIConnect' => 'DONE', 'element' => [$paid]]);
        platformFeeRate(PlatformFeeCategory::Wholesale, '4');

        $this->post(route('wholesale.orders.payment.store', $order->public_id))
            ->assertSessionHasErrors(['payment_method' => __('orders.refused.already_paid_elsewhere')]);

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(wholesaleFeeTotals($order))->toContain('fee 150.00, total 5250.00')
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00'])
            ->and(wholesaleFeeWallet())->toBe('6000.00');
    });

    it('closes when no payment page was ever opened for it, without asking the gateway', function () {
        wholesaleFeeWorld();
        test()->gateway['page'] = '';
        test()->gateway['APIConnect'] = 'FAILED';
        wholesaleFeeCart();
        wholesaleFeePlace()->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        expect($order->payment->status)->toBe(PaymentStatus::Draft);
        platformFeeRate(PlatformFeeCategory::Wholesale, '4');

        $this->post(route('wholesale.orders.payment.store', $order->public_id))
            ->assertSessionHasErrors(['platform_fee' => __('orders.refused.platform_fee_changed')]);

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);
    });

    it('goes on as it was when what it comes to is the same', function (Closure $change) {
        wholesaleFeeWorld();
        wholesaleFeeCart();
        wholesaleFeePlace()->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        $change();

        $this->post(route('wholesale.orders.payment.store', $order->public_id))->assertRedirect('https://pay.test/go');

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending);
    })->with([
        'changed and changed back' => [function () {
            platformFeeRate(PlatformFeeCategory::Wholesale, '4');
            platformFeeRate(PlatformFeeCategory::Wholesale, '3');
        }],
        'another category changed' => [fn () => platformFeeRate(PlatformFeeCategory::PartnerCod, '9')],
    ]);

    it('waits for staff while they have it on hold, and follows the new rate once it may be paid again', function (Closure $pay) {
        wholesaleFeeWorld(wallet: '6000.00');
        wholesaleFeeCart();
        wholesaleFeePlace()->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        $staff = testPlatformStaff(PlatformRole::OrderManager);
        app(HoldOrder::class)->handle($order, $staff, 'The business asked us to wait.');
        $this->travel(3)->days();
        test()->gateway['status'] = 'PENDING';
        platformFeeRate(PlatformFeeCategory::Wholesale, '4');

        // Its time to pay is over, and new time comes when it goes on: nothing closes it now.
        $pay($order);

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->isOnHold())->toBeTrue()
            ->and($order->payment->status)->toBe(PaymentStatus::Initiated)
            ->and(StockItem::query()->where('product_id', $this->panjabi->id)->sole()->available)->toBe(90)
            ->and(wholesaleFeeWallet())->toBe('6000.00');

        app(ReleaseOrderHold::class)->handle($order, $staff);
        $this->post(route('wholesale.orders.payment.store', $order->public_id))
            ->assertSessionHasErrors(['platform_fee' => __('orders.refused.platform_fee_changed')]);

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(platformFeeEntries($order))->toBe([])
            ->and(wholesaleFeeWallet())->toBe('6000.00');
    })->with([
        'going back to the gateway' => [fn (Order $order) => test()->post(route('wholesale.orders.payment.store', $order->public_id))
            ->assertSessionHasErrors(['order' => __('orders.refused.on_hold')])],
        'paying from the wallet instead' => [fn (Order $order) => test()->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'wallet'])
            ->assertSessionHasErrors(['order' => __('orders.refused.on_hold')])],
        'placing the same checkout again' => [fn (Order $order) => test()->post(route('wholesale.orders.store'), ['fingerprint' => Cart::query()->sole()->confirmed_fingerprint])
            ->assertRedirect(route('wholesale.orders.show', $order->public_id))],
        'paying it in the app' => [function (Order $order) {
            Sanctum::actingAs(test()->account->owner);
            test()->postJson(route('mobile.v1.wholesale.orders.payment.store', $order->public_id))
                ->assertUnprocessable()->assertJsonValidationErrors(['order' => __('orders.refused.on_hold')]);
        }],
    ]);

    it('closes unpaid in its own time, and nothing is taken', function () {
        wholesaleFeeWorld();
        wholesaleFeeCart();
        wholesaleFeePlace()->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        test()->gateway['status'] = 'PENDING';

        $this->travelTo($order->payment->expires_at->addMinute());
        app(ExpireUnpaidOrders::class)->handle();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(platformFeeEntries($order))->toBe([]);
    });
});

it('leaves an order from before there was a wholesale fee as it was, whatever is set and changed later', function () {
    wholesaleFeeWorld('0', '6000.00');
    $order = wholesaleFeePaid();
    // As it was placed then: with nothing kept about a fee.
    DB::statement('ALTER TABLE platform_fees DISABLE TRIGGER USER');
    DB::table('platform_fees')->delete();
    DB::statement('ALTER TABLE platform_fees ENABLE TRIGGER USER');
    platformFeeRate(PlatformFeeCategory::Wholesale, '3');

    wholesaleFeeChange($order, [[$order->items()->firstOrFail(), 11]]);

    expect(wholesaleFeeTotals($order))->toBe('products 5500.00, discount 0.00, delivery 100.00, fee 0.00, total 5600.00')
        ->and($order->refresh()->platformFee)->toBeNull();
});

it('can be taken out and put back while no order was placed at a rate, starting over switched off', function () {
    wholesaleFeeWorld('0', '6000.00');
    $order = wholesaleFeePaid();
    platformFeeRate(PlatformFeeCategory::Wholesale, '3');

    platformFeeMigrateAgain('2027_03_27_100000_charge_wholesale_orders_a_platform_fee', function () {
        expect(DB::table('platform_fee_rates')->where('category', 'wholesale')->exists())->toBeFalse()
            ->and(DB::table('platform_fee_rates')->where('category', 'vendor')->exists())->toBeTrue()
            ->and(Schema::hasColumn('orders', 'platform_fee'))->toBeFalse();
    });

    $rate = DB::table('platform_fee_rates')->where('category', 'wholesale')->sole();

    expect([$rate->version, $rate->is_enabled, $rate->percent])->toBe([1, false, '0.00'])
        ->and(wholesaleFeeTotals($order))->toBe('products 5000.00, discount 0.00, delivery 100.00, fee 0.00, total 5100.00');

    // The guard on what may change of an order is back as well.
    expect(fn () => DB::transaction(fn () => DB::table('orders')->where('id', $order->id)->update(['delivery' => '0.00', 'total' => '5000.00'])))->toThrow(QueryException::class);
});

it('cannot be taken out once an order was placed with a fee', function () {
    wholesaleFeeWorld(wallet: '6000.00');
    $order = wholesaleFeePaid();
    $migration = require database_path('migrations/2027_03_27_100000_charge_wholesale_orders_a_platform_fee.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'cannot be taken out of them by a rollback')
        ->and(wholesaleFeeTotals($order))->toContain('fee 150.00, total 5250.00');
});
