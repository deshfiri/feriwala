<?php

use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\Models\TaxRule;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerDirection;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Domain\Wholesale\Models\Cart;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * Where the Platform fee on wholesale buying is shown (D140): the cart, the checkout, the
 * order wherever it is read, its invoice, the wallet and the app. Every one of them says
 * the same figures, and none has a line where there is no fee.
 *
 * Ten panjabis at ৳500 and a ৳100 delivery: at 3% the fee is ৳150 and the order ৳5,250.
 */

/** A page as the Partner, or as staff, opens it. */
function wholesaleFeePage(string $who, string $route, mixed ...$parameters): Assert
{
    return Assert::fromTestResponse(
        test()->actingAs($who === 'staff' ? test()->staff : test()->account->owner)->get(route($route, $parameters))->assertOk(),
    );
}

/** @return array<string, mixed> what a page asks for by itself; the Partner's answers are kept under `data` */
function wholesaleFeeAnswer(string $who, string $method, string $route, mixed $parameters, array $body = []): array
{
    return test()->actingAs($who === 'staff' ? test()->staff : test()->account->owner)
        ->json($method, route($route, $parameters), $body)->assertOk()->json($who === 'staff' ? null : 'data');
}

/** A fee as a page has it, as "3% 150.00"; null when it has none. */
function wholesaleFeeShown(?array $line): ?string
{
    return $line === null ? null : "{$line['percent']}% {$line['amount']['amount']}";
}

/** The wallet's newest movement in one direction. */
function wholesaleFeeMovement(LedgerDirection $direction): WalletTransaction
{
    return WalletTransaction::query()->where('direction', $direction->value)->latest('id')->firstOrFail();
}

describe('before there is an order', function () {
    it('is under the cart\'s subtotal, with what the two come to', function () {
        wholesaleFeeWorld();
        wholesaleFeeCart();

        wholesaleFeePage('partner', 'wholesale.cart.show')
            ->where('cart.subtotal.amount', '5000.00')
            ->where('cart.platform_fee.percent', '3')
            ->where('cart.platform_fee.amount.amount', '150.00')
            ->where('cart.total_so_far.amount', '5150.00');
    });

    it('is on every line the cart\'s subtotal counts, ready to buy or not', function () {
        wholesaleFeeWorld();
        wholesaleFeeCart([[$this->panjabi, 10], [$this->scarf, 1]]);
        // The scarf is now sold by the five at least: counted, but not to be ordered like this.
        $this->scarf->forceFill(['min_order_quantity' => 5])->save();

        wholesaleFeePage('partner', 'wholesale.cart.show')
            ->where('cart.has_problems', true)
            ->where('cart.subtotal.amount', '5300.00')
            ->where('cart.platform_fee.amount.amount', '159.00')
            ->where('cart.total_so_far.amount', '5459.00');
    });

    it('leaves tax inside the prices out of the cart\'s fee, as the checkout does', function () {
        wholesaleFeeWorld();
        wholesaleFeeCart();
        TaxRate::factory()->create();
        TaxRule::factory()->inclusive()->create();

        // ৳5,000 ÷ 1.15 leaves ৳4,347.83 for the products themselves.
        foreach (['wholesale.cart.show' => 'cart', 'wholesale.checkout.show' => 'checkout'] as $route => $page) {
            wholesaleFeePage('partner', $route)->where("{$page}.platform_fee.amount.amount", '130.43');
        }
    });

    it('is on the checkout, and in what each way to pay takes', function () {
        wholesaleFeeWorld(wallet: '2000.00');
        wholesaleFeeCart();

        wholesaleFeePage('partner', 'wholesale.checkout.show')
            ->where('checkout.delivery.amount', '100.00')
            ->where('checkout.platform_fee.percent', '3')
            ->where('checkout.platform_fee.amount.amount', '150.00')
            ->where('checkout.total.amount', '5250.00')
            // Everything in the wallet, and the rest online.
            ->where('checkout.wallet_part.wallet.amount', '2000.00')
            ->where('checkout.wallet_part.online.amount', '3250.00');
    });

    it('brings a buyer whose order was closed for a new rate back to the checkout, with the reason and the new total', function () {
        wholesaleFeeWorld();
        wholesaleFeeCart();
        wholesaleFeePlace()->assertSessionHasNoErrors();
        $order = wholesaleFeeOrder();
        platformFeeRate(PlatformFeeCategory::Wholesale, '4');

        $page = Assert::fromTestResponse(
            $this->actingAs($this->account->owner)->followingRedirects()->post(route('wholesale.orders.payment.store', $order->public_id))->assertOk(),
        );

        $page->component('wholesale/checkout')
            ->where('errors.platform_fee', __('orders.refused.platform_fee_changed'))
            ->where('checkout.pending_order', null)
            // 4% of ৳5,000.
            ->where('checkout.platform_fee.amount.amount', '200.00')
            ->where('checkout.total.amount', '5300.00');
    });
});

describe('on the order', function () {
    it('is the same line wherever the order\'s charges are listed', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        $order = wholesaleFeePaid();
        $line = ['percent' => '3', 'amount' => $order->platform_fee->jsonSerialize()];

        wholesaleFeePage('partner', 'wholesale.orders.show', $order->public_id)
            ->where('order.totals.platform_fee', $line)
            ->where('order.totals.total.amount', '5250.00')
            // What the editor starts from.
            ->where('editor.amend.totals.platform_fee', $line);

        wholesaleFeePage('staff', 'admin.orders.show', $order->public_id)
            ->where('order.totals.platform_fee', $line)
            ->where('revision.amend.totals.platform_fee', $line);

        expect(wholesaleFeeAnswer('staff', 'GET', 'admin.orders.quick-view', $order->public_id)['order']['totals']['platform_fee'])->toBe($line)
            ->and(wholesaleFeeAnswer('partner', 'GET', 'orders.quick-view', ['wholesale', $order->public_id])['totals'])->toBe([
                ['label' => 'Subtotal', 'amount' => $order->subtotal->jsonSerialize(), 'grand' => false],
                ['label' => 'Discount', 'amount' => $order->discount->jsonSerialize(), 'grand' => false],
                ['label' => 'Delivery', 'amount' => $order->delivery->jsonSerialize(), 'grand' => false],
                ['label' => 'Platform fee (3%)', 'amount' => $order->platform_fee->jsonSerialize(), 'grand' => false],
                ['label' => 'Total', 'amount' => $order->total->jsonSerialize(), 'grand' => true],
            ]);
    });

    it('is worked out for a change before anything is saved', function (string $who, string $route) {
        wholesaleFeeWorld(wallet: '9000.00');
        $order = wholesaleFeePaid();
        platformFeeRate(PlatformFeeCategory::Wholesale, '10');

        $preview = wholesaleFeeAnswer($who, 'POST', $route, $order->public_id, [
            'base_revision' => 0,
            'idempotency_key' => 'preview-1',
            'lines' => [['id' => $order->items()->sole()->public_id, 'sku' => null, 'quantity' => 12, 'unit_price' => null]],
        ]);

        // 3% of ৳6,000, the rate the order was placed at.
        expect(wholesaleFeeShown($preview['totals']['platform_fee']))->toBe('3% 180.00')
            ->and($preview['totals']['total']['amount'])->toBe('6280.00')
            ->and($preview['settlement']['additional']['amount'])->toBe('1030.00')
            ->and(wholesaleFeeTotals($order))->toContain('fee 150.00, total 5250.00');
    })->with([
        'by the business' => ['partner', 'wholesale.orders.lines.preview'],
        'by staff' => ['staff', 'admin.orders.amendment-preview'],
    ]);

    it('is in the order\'s history, before and after a change', function () {
        wholesaleFeeWorld(wallet: '9000.00');
        $order = wholesaleFeePaid();
        wholesaleFeeChange($order, [[$order->items()->sole(), 12]]);

        $changes = $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))->assertOk()
            ->inertiaProps('revision.history.0.changes');

        expect($changes)->toBe([
            ['field' => 'subtotal', 'before' => '৳5,000.00', 'after' => '৳6,000.00'],
            ['field' => 'platform_fee', 'before' => '৳150.00', 'after' => '৳180.00'],
            ['field' => 'total', 'before' => '৳5,250.00', 'after' => '৳6,280.00'],
        ]);
    });

    it('is on the printed invoice, last before the total, in the reader\'s language', function (string $locale, string $label) {
        wholesaleFeeWorld(wallet: '6000.00');
        $order = wholesaleFeePaid();
        $this->staff->forceFill(['locale' => $locale])->save();

        $page = $this->actingAs($this->staff)->withSession(['locale' => $locale])
            ->get(route('admin.orders.invoices.print', ['orders' => [$order->public_id]]))->assertOk();

        $page->assertSeeInOrder(['৳5,000.00', '৳100.00', $label, '৳150.00', '৳5,250.00']);
    })->with([
        'in English' => ['en', 'Platform fee (3%)'],
        'in Bangla' => ['bn', 'প্ল্যাটফর্ম ফি (3%)'],
    ]);
});

describe('where its money is', function () {
    it('says how much of what the wallet paid and got back is the fee', function () {
        wholesaleFeeWorld(wallet: '6000.00');
        $order = wholesaleFeePaid();
        wholesaleFeeChange($order, [[$order->items()->sole(), 5]]);
        $paid = wholesaleFeeMovement(LedgerDirection::Debit);
        $back = wholesaleFeeMovement(LedgerDirection::Credit);

        // Five of them at ৳500, and 3% of that.
        expect([$paid->amount->toDecimal(), $back->amount->toDecimal()])->toBe(['5250.00', '2575.00']);

        foreach ([[$paid, '150.00'], [$back, '75.00']] as [$movement, $fee]) {
            wholesaleFeePage('partner', 'wallet.transactions.show', $movement->public_id)->where('transaction.platform_fee.amount', $fee);
            wholesaleFeePage('staff', 'admin.wallets.transactions.show', $movement->wallet->public_id, $movement->public_id)->where('transaction.platform_fee.amount', $fee);

            Sanctum::actingAs($this->account->owner);
            $this->getJson(route('mobile.v1.wallet.transactions.show', $movement->public_id))->assertOk()->assertJsonPath('data.platform_fee.amount', $fee);
        }
    });

    it('says only the wallet\'s own share when a gateway paid the rest', function () {
        wholesaleFeeWorld(wallet: '2000.00');
        wholesaleFeeCart();
        wholesaleFeePlace('sslcommerz', '2000.00')->assertSessionHasNoErrors();
        wholesaleFeeNotify(wholesaleFeeOrder()->payment)->assertOk();

        // ৳2,000 of ৳5,250 paid 57.14 of the 150.00.
        wholesaleFeePage('partner', 'wallet.transactions.show', wholesaleFeeMovement(LedgerDirection::Debit)->public_id)
            ->where('transaction.amount.amount', '2000.00')
            ->where('transaction.platform_fee.amount', '57.14');
    });

    it('says each entry\'s own share when money comes back as the two kinds it was paid with', function () {
        // ৳100 that can only be spent in Banij, and ৳5,150 that can be withdrawn.
        wholesaleFeeWorld(wallet: '100.00');
        app(WalletService::class)->credit(
            Wallet::query()->sole(), LedgerTransactionType::OrderRefundCredit, platformFeeTaka('5150.00'),
            new PostingContext(source: 'test', description: 'Withdrawable money'), BalanceType::Withdrawable,
        );
        $order = wholesaleFeePaid();

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Ordered the wrong size.'])->assertSessionHasNoErrors();

        $credits = WalletTransaction::query()->where('payment_id', $order->payment_id)->where('direction', LedgerDirection::Credit->value)->orderBy('id')->get();
        $shown = $credits->map(fn (WalletTransaction $credit): string => $credit->amount->toDecimal().' with '
            .$this->actingAs($this->account->owner)->get(route('wallet.transactions.show', $credit->public_id))->assertOk()->inertiaProps('transaction.platform_fee.amount'));

        // 150 × 100 ÷ 5,250 = 2.857: what is under 0.01 goes with the larger entry.
        expect($shown->all())->toBe(['100.00 with 2.85', '5150.00 with 147.15'])
            ->and(platformFeeEntries($order))->toBe(['collected settled 150.00 on 5000.00', 'refunded cancelled 2.85 on 95.00', 'refunded cancelled 147.15 on 4905.00'])
            ->and(wholesaleFeeWallet())->toBe('5250.00')
            ->and(app(VerifyLedgerIntegrity::class)->problemsFor(Wallet::query()->sole()))->toBe([]);
    });

    it('says nothing of it on a movement that has none of it', function () {
        wholesaleFeeWorld(wallet: '6000.00');

        // The money the wallet was opened with.
        wholesaleFeePage('partner', 'wallet.transactions.show', wholesaleFeeMovement(LedgerDirection::Credit)->public_id)
            ->where('transaction.platform_fee', null);
    });

    it('tells staff how much of a refund it is', function (string $percent, ?string $fee, string $amount) {
        wholesaleFeeWorld($percent, '6000.00');
        $order = wholesaleFeePaid();
        platformFeeShip($order);
        app(RecordDeliveryOutcome::class)->handle($this->staff, $order->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::PartiallyDelivered,
            keptQuantities: [$order->items()->sole()->public_id => 6],
        ));

        $refund = $this->actingAs($this->staff)->get(route('admin.refunds.show', RefundRequest::query()->sole()->public_id))->assertOk()->inertiaProps('refund');

        // Four that were not kept, at ৳500.
        expect($refund['amount']['amount'])->toBe($amount)
            ->and($refund['platform_fee']['amount'] ?? null)->toBe($fee);
    })->with([
        'with a fee' => ['3', '60.00', '2060.00'],
        'without one' => ['0', null, '2000.00'],
    ]);
});

it('is in the app\'s cart, checkout and order, with the same figures', function () {
    wholesaleFeeWorld(wallet: '6000.00');
    wholesaleFeeCart();
    Sanctum::actingAs($this->account->owner);

    $this->getJson(route('mobile.v1.wholesale.cart.show'))->assertOk()
        ->assertJsonPath('data.subtotal.amount', '5000.00')
        ->assertJsonPath('data.platform_fee.percent', '3')
        ->assertJsonPath('data.platform_fee.amount.amount', '150.00')
        ->assertJsonPath('data.total_so_far.amount', '5150.00');

    $checkout = $this->getJson(route('mobile.v1.wholesale.checkout.show'))->assertOk()
        ->assertJsonPath('data.platform_fee.percent', '3')
        ->assertJsonPath('data.platform_fee.amount.amount', '150.00')
        ->assertJsonPath('data.total.amount', '5250.00');

    $this->postJson(route('mobile.v1.wholesale.checkout.confirmation.store'), ['payment_method' => 'wallet', 'fingerprint' => $checkout->json('data.fingerprint')])->assertOk();
    $this->postJson(route('mobile.v1.wholesale.orders.store'), ['fingerprint' => $checkout->json('data.fingerprint')])->assertSuccessful();

    $this->getJson(route('mobile.v1.wholesale.orders.show', wholesaleFeeOrder()->public_id))->assertOk()
        ->assertJsonPath('data.totals.platform_fee.percent', '3')
        ->assertJsonPath('data.totals.platform_fee.amount.amount', '150.00')
        ->assertJsonPath('data.totals.total.amount', '5250.00');

    // Changing the cart answers with the fee on what is in it then.
    $this->postJson(route('mobile.v1.wholesale.cart.items.store'), ['product' => $this->scarf->slug, 'quantity' => 2])->assertSuccessful()
        ->assertJsonPath('data.platform_fee.amount.amount', '18.00')
        ->assertJsonPath('data.total_so_far.amount', '618.00');
});

it('tells the app when the rate changed before payment, and has the new total ready to order again', function (Closure $goOn) {
    wholesaleFeeWorld();
    wholesaleFeeCart();
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();
    test()->gateway['status'] = 'PENDING';
    platformFeeRate(PlatformFeeCategory::Wholesale, '4');
    Sanctum::actingAs($this->account->owner);

    /** @var TestResponse $answer */
    $answer = $goOn($order);
    $answer->assertUnprocessable()->assertJsonValidationErrors(['platform_fee' => __('orders.refused.platform_fee_changed')]);
    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);

    $this->getJson(route('mobile.v1.wholesale.checkout.show'))->assertOk()
        ->assertJsonPath('data.platform_fee.amount.amount', '200.00')
        ->assertJsonPath('data.total.amount', '5300.00');
})->with([
    'placing the same checkout again' => [fn () => test()->postJson(route('mobile.v1.wholesale.orders.store'), ['fingerprint' => Cart::query()->sole()->confirmed_fingerprint])],
    'paying the order again' => [fn (Order $order) => test()->postJson(route('mobile.v1.wholesale.orders.payment.store', $order->public_id))],
]);

it('has no line anywhere while there is no fee', function (?array $rate) {
    wholesaleFeeWorld('0', '6000.00');

    if ($rate !== null) {
        platformFeeRate(PlatformFeeCategory::Wholesale, ...$rate);
    }

    wholesaleFeeCart();
    Sanctum::actingAs($this->account->owner);
    $this->getJson(route('mobile.v1.wholesale.cart.show'))->assertOk()->assertJsonPath('data.platform_fee', null)->assertJsonPath('data.total_so_far.amount', '5000.00');
    $this->getJson(route('mobile.v1.wholesale.checkout.show'))->assertOk()->assertJsonPath('data.platform_fee', null);

    wholesaleFeePage('partner', 'wholesale.cart.show')->where('cart.platform_fee', null)->where('cart.total_so_far.amount', '5000.00');
    wholesaleFeePage('partner', 'wholesale.checkout.show')->where('checkout.platform_fee', null)->where('checkout.total.amount', '5100.00');

    wholesaleFeePlace('wallet')->assertSessionHasNoErrors();
    $order = Order::query()->sole();

    wholesaleFeePage('partner', 'wholesale.orders.show', $order->public_id)->where('order.totals.platform_fee', null);
    wholesaleFeePage('partner', 'wallet.transactions.show', wholesaleFeeMovement(LedgerDirection::Debit)->public_id)->where('transaction.platform_fee', null);
    wholesaleFeePage('staff', 'admin.orders.show', $order->public_id)->where('order.totals.platform_fee', null);

    expect(wholesaleFeeAnswer('staff', 'GET', 'admin.orders.quick-view', $order->public_id)['order']['totals']['platform_fee'])->toBeNull()
        ->and(array_column(wholesaleFeeAnswer('partner', 'GET', 'orders.quick-view', ['wholesale', $order->public_id])['totals'], 'label'))->toBe(['Subtotal', 'Discount', 'Delivery', 'Total']);

    $this->actingAs($this->staff)->get(route('admin.orders.invoices.print', ['orders' => [$order->public_id]]))->assertOk()->assertDontSee('Platform fee');
})->with([
    'never set' => [null],
    'on, at 0%' => [['0.00']],
    'switched off, whatever its rate' => [['3', false]],
]);
