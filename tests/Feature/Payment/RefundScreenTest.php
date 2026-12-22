<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Actions\SettleRefund;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\RequestCancelledOrderRefund;
use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Actions\ResendUndeliveredOrder;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Admin → Refunds (D75). Until 2026-12-16 a refund opened by a partial or a failed
 * delivery could be approved nowhere: the customer was never refunded, and the
 * Partner's profit on what was kept waited for ever.
 *
 * The example throughout: 2 × ৳1,300 + ৳120 delivery, paid online. One is kept, so
 * ৳1,300 goes back and the Partner earns on the other.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-01 08:00:00'));
    $this->seed(RolesAndPermissionsSeeder::class);
    FeeRule::query()->where('fee_type', FeeType::WebsiteDelivery->value)->delete();
    websiteTestFee(FeeType::WebsiteDelivery, 12000);

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    $this->product = websiteTestProduct([
        'wholesale_price' => Money::fromDecimal('750.00', Currency::BDT),
        'minimum_selling_price' => Money::fromDecimal('1000.00', Currency::BDT),
        'maximum_selling_price' => Money::fromDecimal('2000.00', Currency::BDT),
        'suggested_selling_price' => Money::fromDecimal('1300.00', Currency::BDT),
    ]);
    $this->warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    $this->shelf = StockItem::create(['warehouse_id' => $this->warehouse->id, 'product_id' => $this->product->id, 'available' => 50]);

    $this->orders = testPlatformStaff(PlatformRole::OrderManager);
    $this->manager = testPlatformStaff(PlatformRole::PaymentManager);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ProductPublishLimit->value => null]);
    $this->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['sms_verification_enabled' => false]);
    WebsiteProduct::create([
        'website_id' => $this->website->id,
        'business_account_id' => $this->account->id,
        'product_id' => $this->product->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('1300.00', Currency::BDT),
        'published_at' => now(),
    ]);
});

function refundScreenTaka(string $amount): Money
{
    return Money::fromDecimal($amount, Currency::BDT);
}

/** Paid through `$gateway` and on its way. EPS takes no refund instructions; SSLCommerz does. */
function refundScreenOrder(string $gateway = 'eps', bool $dispatched = true): Order
{
    Http::fake(fn () => match (true) {
        config('testing.refund_answer') === 'timeout' => throw new ConnectionException('cURL error 28: timed out'),
        config('testing.refund_answer') !== null => Http::response(...config('testing.refund_answer')),
        default => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']),
    });
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website->refresh(), new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-RF-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => test()->product->sku, 'quantity' => 2]],
        claimedUnitPrices: [refundScreenTaka('1300.00')],
        claimedTotals: [
            'subtotal' => refundScreenTaka('2600.00'),
            'discount' => refundScreenTaka('0.00'),
            'shipping' => refundScreenTaka('120.00'),
            'tax' => refundScreenTaka('0.00'),
            'grand_total' => refundScreenTaka('2720.00'),
        ],
        paymentMethod: 'online',
    ));

    $payment = $order->refresh()->payment;
    $payment->transitionTo(PaymentStatus::Initiated)->save();
    $payment->transitionTo(PaymentStatus::Paid);
    $payment->forceFill(['completed_at' => now(), 'gateway' => $gateway, 'gateway_reference' => 'gw-'.Str::random(8), 'gateway_settlement_reference' => 'BANK-'.Str::random(6)])->save();
    app(ConfirmOrderPayment::class)->handle($payment->refresh());

    if ($dispatched) {
        foreach ($order->refresh()->items()->with('stockReservation')->get() as $line) {
            if ($line->stockReservation?->status === StockReservationStatus::Active) {
                app(StockReservations::class)->commit($line->stockReservation);
            }
        }

        Shipment::create([
            'order_id' => $order->id,
            'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->firstOrFail()->id,
            'warehouse_id' => test()->warehouse->id,
            'status' => OrderCourierStatus::Assigned,
            'tracking_number' => 'RF-'.Str::upper(Str::random(8)),
            'currency_code' => 'BDT',
            'delivery_charge' => refundScreenTaka('120.00'),
        ]);
    }

    foreach ($dispatched ? [OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit] : [] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
    }

    return $order->refresh();
}

/** One of the two was kept: ৳1,300 is to go back. */
function refundScreenPartial(Order $order): RefundRequest
{
    app(RecordDeliveryOutcome::class)->handle(test()->orders, $order, new DeliveryOutcomeSubmission(
        outcome: DeliveryOutcome::PartiallyDelivered,
        returnStatus: ReturnProgress::Pending,
        responsibility: ChargeResponsibility::Banij,
        keptQuantities: [$order->items()->sole()->public_id => 1],
    ));

    return RefundRequest::query()->where('payment_id', $order->payment_id)->sole();
}

/** Never delivered, and the customer wants everything back. */
function refundScreenUndelivered(Order $order): RefundRequest
{
    app(RecordDeliveryOutcome::class)->handle(test()->orders, $order, new DeliveryOutcomeSubmission(
        outcome: DeliveryOutcome::FailedDelivery,
        returnStatus: ReturnProgress::Pending,
        responsibility: ChargeResponsibility::Banij,
    ));
    app(RequestUndeliveredRefund::class)->handle(test()->orders, $order->refresh(), 'The customer no longer wants it.');

    return RefundRequest::query()->where('payment_id', $order->payment_id)->sole();
}

function refundScreenDecide(RefundRequest $refund, string $decision = 'approve', ?string $note = null): TestResponse
{
    return test()->actingAs(test()->manager)->post(route('admin.refunds.decide', $refund->public_id), ['decision' => $decision, 'note' => $note]);
}

/** Recorded by somebody who has just confirmed their password. */
function refundScreenRecord(RefundRequest $refund, array $data = ['how' => 'Sent by bKash to the customer.']): TestResponse
{
    return test()->actingAs(test()->manager)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.refunds.record', $refund->public_id), $data);
}

/** Sent through the gateway by somebody who has just confirmed their password. */
function refundScreenSend(RefundRequest $refund): TestResponse
{
    return test()->actingAs(test()->manager)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.refunds.process', $refund->public_id), ['confirm' => '1']);
}

/** What SSLCommerz answers from here on; null when it answers nothing, 'timeout' when it never does. */
function refundScreenAnswers(array|string|null $answer): void
{
    if ($answer === 'timeout') {
        config(['testing.refund_answer' => 'timeout']);

        return;
    }

    config(['testing.refund_answer' => $answer === null ? ['', 503] : [['APIConnect' => 'DONE', ...$answer]]]);
}

/** The kind of message shown on top after the last answer, if any. */
function refundScreenToast(): ?string
{
    foreach (['error', 'warning', 'success'] as $type) {
        if (session()->has($type)) {
            return $type;
        }
    }

    return null;
}

function refundScreenProfit(Order $order): PartnerStorefrontProfit
{
    return PartnerStorefrontProfit::query()->where('order_id', $order->id)->sole();
}

describe('from asked for to given back', function () {
    it('approves a partial delivery\'s refund, records it given back by hand, and pays the Partner for what was kept', function () {
        $order = refundScreenOrder('eps');
        $refund = refundScreenPartial($order);
        $this->travelTo(now()->addHours(25));
        app(ReleaseDueStorefrontProfits::class)->handle();
        expect(refundScreenProfit($order)->status_reason)->toBe('refund_open');

        refundScreenDecide($refund)->assertSessionHasNoErrors();

        // Approved is not given back: the money has not moved, and the profit still waits.
        expect($refund->refresh()->status)->toBe(RefundStatus::Approved)
            ->and($refund->decided_by)->toBe($this->manager->id)
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Paid);

        // EPS cannot be told to refund, so it is given back by hand and recorded.
        $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()])->get(route('admin.refunds.show', $refund->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.send', false)->where('can.record', true)->where('refund.payment.method', 'EPS'));

        refundScreenRecord($refund, ['how' => 'Sent by bKash to the customer.', 'reference' => 'TRX-9001'])->assertSessionHasNoErrors();

        expect($refund->refresh()->status)->toBe(RefundStatus::Processed)
            ->and($refund->hand_note)->toBe('Sent by bKash to the customer.')
            ->and($refund->sent_by)->toBe($this->manager->id)
            ->and($refund->gateway_refund_reference)->toBe('TRX-9001')
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::PartiallyRefunded);

        app(ReleaseDueStorefrontProfits::class)->handle();
        expect(refundScreenProfit($order)->status->value)->toBe('released');

        // Recorded once: the second person is told, on a page whose form is gone.
        refundScreenRecord($refund);
        expect(refundScreenToast())->toBe('error')
            ->and(RefundRequest::query()->count())->toBe(1);

        // The other item arrives: the same count confirmed asks for nothing more.
        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->admin, $return, [$return->items()->sole()->public_id => ['restock' => 1, 'damaged' => 0]]);
        expect(RefundRequest::query()->count())->toBe(1);
    });

    it('sends it through a gateway that takes refunds, and does not let it be recorded instead', function () {
        $refund = refundScreenPartial(refundScreenOrder('sslcommerz'));
        refundScreenDecide($refund)->assertSessionHasNoErrors();

        $page = fn () => $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()])->get(route('admin.refunds.show', $refund->public_id));
        $page()->assertInertia(fn (Assert $shown) => $shown->where('can.send', true)->where('can.record', false));
        refundScreenRecord($refund)->assertSessionHasErrors(['how' => __('refunds.refused.send_instead')]);

        refundScreenAnswers(['status' => 'success', 'refund_ref_id' => 'REF-77']);
        refundScreenSend($refund)->assertSessionHasNoErrors();
        expect(refundScreenToast())->toBe('success');

        // Taken by the gateway, not confirmed: nothing more may be done with it by hand.
        expect($refund->refresh()->status)->toBe(RefundStatus::Approved)
            ->and($refund->gateway_refund_reference)->toBe('REF-77')
            ->and($refund->sent_by)->toBe($this->manager->id);
        $page()->assertInertia(fn (Assert $shown) => $shown
            ->where('refund.in_flight', true)->where('refund.status_label', __('refunds.in_flight'))
            ->where('can.send', false)->where('can.record', false));
        refundScreenRecord($refund);
        expect(refundScreenToast())->toBe('error')->and($refund->refresh()->status)->toBe(RefundStatus::Approved);

        // Nor sent a second time from a page opened before.
        refundScreenSend($refund);
        expect(refundScreenToast())->toBe('error')->and($refund->refresh()->gateway_refund_reference)->toBe('REF-77');
        $this->actingAs($this->manager)->get(route('admin.refunds.index', ['status' => 'to_send']))
            ->assertInertia(fn (Assert $shown) => $shown->has('refunds.data', 0)->where('totals.to_send.count', 0));
    });

    it('follows a refund the gateway turned down once and then took, so nobody pays it again', function () {
        $refund = refundScreenPartial(refundScreenOrder('sslcommerz'));
        refundScreenDecide($refund);

        refundScreenAnswers(['status' => 'failed', 'errorReason' => 'Insufficient balance']);
        refundScreenSend($refund);
        expect($refund->refresh()->status)->toBe(RefundStatus::Failed)->and(refundScreenToast())->toBe('error');

        refundScreenAnswers(['status' => 'success', 'refund_ref_id' => 'REF-2']);
        refundScreenSend($refund);

        expect($refund->refresh()->status)->toBe(RefundStatus::Approved)
            ->and($refund->isInFlight())->toBeTrue()
            ->and($refund->failure_reason)->toBeNull()
            ->and(app(SettleRefund::class)->pending())->toHaveCount(1);
        refundScreenRecord($refund);
        expect($refund->refresh()->status)->toBe(RefundStatus::Approved);
    });

    it('reads a refusal of the gateway as one, so the refund can be given back another way', function (string $refusal) {
        $refund = refundScreenPartial(refundScreenOrder('sslcommerz'));
        refundScreenDecide($refund);
        refundScreenAnswers(['APIConnect' => $refusal]);
        refundScreenSend($refund);

        expect($refund->refresh()->status)->toBe(RefundStatus::Failed)
            ->and($refund->failure_reason)->toContain($refusal)
            ->and(refundScreenToast())->toBe('error')
            ->and($refund->canBeRejected())->toBeTrue();

        refundScreenRecord($refund, ['how' => 'Refunded in the SSLCommerz panel.'])->assertSessionHasNoErrors();
        expect($refund->refresh()->status)->toBe(RefundStatus::Processed);
    })->with(['INACTIVE', 'INVALID_REQUEST', 'FAILED']);

    it('says so when the gateway never answers, and lets it be sent again at once', function () {
        $refund = refundScreenPartial(refundScreenOrder('sslcommerz'));
        refundScreenDecide($refund);
        refundScreenAnswers('timeout');
        refundScreenSend($refund)->assertRedirect();

        expect(refundScreenToast())->toBe('warning')->and($refund->refresh()->status)->toBe(RefundStatus::Approved);

        refundScreenAnswers(['status' => 'success', 'refund_ref_id' => 'REF-9']);
        refundScreenSend($refund);
        expect($refund->refresh()->isInFlight())->toBeTrue();
    });

    it('asks again for a cancelled order whose refund was refused', function () {
        $order = refundScreenOrder(dispatched: false);
        app(CancelStoreOrder::class)->handle($order, $this->orders, 'The customer changed their mind.');
        $refund = RefundRequest::query()->sole();
        $page = fn (RefundRequest $shown) => $this->actingAs($this->manager)->get(route('admin.refunds.show', $shown->public_id));
        $reopen = fn () => $this->actingAs($this->manager)->post(route('admin.refunds.reopen', $refund->public_id));

        $page($refund)->assertInertia(fn (Assert $shown) => $shown->where('can.reopen', false));
        refundScreenDecide($refund, 'reject', 'Rejected by mistake.');
        $page($refund)->assertInertia(fn (Assert $shown) => $shown->where('can.reopen', true));

        $reopen()->assertRedirect(route('admin.refunds.show', RefundRequest::query()->latest('id')->first()->public_id));
        $reopen();

        // One new request, for everything, however often it is pressed.
        expect(RefundRequest::query()->count())->toBe(2)
            ->and(RefundRequest::query()->latest('id')->first()->amount->toDecimal())->toBe('2720.00');
        $page($refund)->assertInertia(fn (Assert $shown) => $shown->where('can.reopen', false));
    });

    it('leaves a refund being sent alone, and lets it be sent again once the gateway did not answer', function () {
        $refund = refundScreenPartial(refundScreenOrder('sslcommerz'));
        refundScreenDecide($refund);
        $refund->refresh()->forceFill(['submitted_at' => now()])->save();

        refundScreenAnswers(['status' => 'success', 'refund_ref_id' => 'REF-3']);
        refundScreenSend($refund)->assertSessionHasErrors(['confirm' => __('refunds.refused.being_sent')]);

        refundScreenAnswers(null);
        $this->travelTo(now()->addMinutes(3));
        refundScreenSend($refund);
        expect(refundScreenToast())->toBe('warning')->and($refund->refresh()->status)->toBe(RefundStatus::Approved);
        $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()])->get(route('admin.refunds.show', $refund->public_id))
            ->assertInertia(fn (Assert $shown) => $shown->where('refund.unanswered', true)->where('can.send', true)->where('can.record', false)->where('can.reject', false));

        refundScreenAnswers(['status' => 'success', 'refund_ref_id' => 'REF-3']);
        refundScreenSend($refund);
        expect($refund->refresh()->gateway_refund_reference)->toBe('REF-3');
    });

    it('takes an approval back until the money is sent', function () {
        $refund = refundScreenPartial(refundScreenOrder());
        refundScreenDecide($refund);

        // Never by a colleague refusing it at the same moment, whose page still says it waits.
        refundScreenDecide($refund, 'reject', 'We should not refund this.');
        expect(refundScreenToast())->toBe('error')->and($refund->refresh()->status)->toBe(RefundStatus::Approved);

        refundScreenDecide($refund, 'withdraw', 'Approved by mistake.')->assertSessionHasNoErrors();
        expect($refund->refresh()->status)->toBe(RefundStatus::Rejected);

        refundScreenRecord($refund);
        expect($refund->refresh()->status)->toBe(RefundStatus::Rejected);
    });

    it('receives the parcel of an undelivered order after its refund, and bills its return', function () {
        $order = refundScreenOrder();
        $refund = refundScreenUndelivered($order);
        refundScreenDecide($refund);
        refundScreenRecord($refund);
        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Refunded);

        $return = CourierReturn::query()->where('order_id', $order->id)->sole();
        app(ReceiveCourierReturn::class)->handle($this->admin, $return, [$return->items()->sole()->public_id => ['restock' => 2, 'damaged' => 0]]);

        expect($return->refresh()->status->value)->toBe('received')
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Refunded)
            ->and($this->shelf->refresh()->available)->toBe(50)
            ->and(OrderDeliveryCharge::query()->where('order_id', $order->id)->where('kind', 'return_charge')->count())->toBe(1);
    });

    it('keeps an undelivered order where it is while a refund the gateway turned down can still be paid', function () {
        $order = refundScreenOrder('sslcommerz');
        $refund = refundScreenUndelivered($order);
        refundScreenDecide($refund);
        refundScreenAnswers(['status' => 'failed', 'errorReason' => 'Insufficient balance']);
        refundScreenSend($refund);

        expect(OrderUndeliveredRefund::query()->sole()->status)->toBe(UndeliveredRefundStatus::Failed)
            ->and(app(ResendUndeliveredOrder::class)->refusal($order->refresh()))->not->toBeNull()
            ->and(app(RequestUndeliveredRefund::class)->refusal($order))->toBe(__('undelivered.refused.refund_open'));
        // Nothing to decide about the order: its refund is what waits.
        $this->actingAs($this->admin)->get(route('admin.orders.undelivered.index'))->assertInertia(fn (Assert $shown) => $shown
            ->where('orders.data.0.state', 'refund_requested'));

        refundScreenDecide($refund, 'withdraw', 'The customer wants the order after all.')->assertSessionHasNoErrors();
        expect(app(ResendUndeliveredOrder::class)->refusal($order->refresh()))->toBeNull();
    });

    it('refunds a cancelled paid order, and the order ends as refunded', function () {
        $order = refundScreenOrder(dispatched: false);
        app(CancelStoreOrder::class)->handle($order, $this->orders, 'The customer changed their mind.');

        $refund = RefundRequest::query()->where('payment_id', $order->payment_id)->sole();
        expect($order->refresh()->status)->toBe(OrderStatus::RefundPending)
            ->and($refund->amount->toDecimal())->toBe('2720.00')
            ->and(Artisan::call('refunds:missing'))->toBe(0)
            ->and(Artisan::output())->not->toContain($order->reference);

        $this->actingAs($this->admin)->get(route('admin.refunds.show', $refund->public_id))
            ->assertInertia(fn (Assert $shown) => $shown->where('refund.kind', 'cancelled'));
        refundScreenDecide($refund);
        refundScreenRecord($refund);

        // Cancelled again from a tab left open: already done, not refused.
        expect(app(CancelStoreOrder::class)->byStorefront($order->refresh())[1])->toBeFalse();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($order->statusHistory()->get()->last()->changed_by)->toBe($this->manager->id);
    });

    it('finds orders cancelled before refunds were opened for them, and opens only the ones named', function () {
        $cancelled = function (): Order {
            $order = refundScreenOrder(dispatched: false);
            $this->partialMock(RequestCancelledOrderRefund::class, fn ($mock) => $mock->shouldReceive('handle')->andReturnNull());
            app(CancelStoreOrder::class)->handle($order, $this->orders, 'The customer changed their mind.');
            $this->app->forgetInstance(RequestCancelledOrderRefund::class);

            return $order->refresh();
        };
        [$first, $second] = [$cancelled(), $cancelled()];

        expect(Artisan::call('refunds:missing'))->toBe(0)
            ->and(Artisan::output())->toContain($first->reference)->toContain($second->reference)->toContain('2 (5440.00)')
            ->and(Artisan::call('refunds:missing', ['--apply' => true]))->toBe(1)
            ->and(RefundRequest::query()->count())->toBe(0);

        Artisan::call('refunds:missing', ['--apply' => true, '--order' => [$first->reference]]);
        Artisan::call('refunds:missing', ['--apply' => true, '--order' => [$first->reference]]);

        expect(RefundRequest::query()->sole()->payment_id)->toBe($first->payment_id);
    });

    it('refunds an undelivered order in full, and the order ends as refunded', function () {
        $order = refundScreenOrder();
        $refund = refundScreenUndelivered($order);
        expect($refund->amount->toDecimal())->toBe('2720.00');

        refundScreenDecide($refund)->assertSessionHasNoErrors();
        refundScreenRecord($refund)->assertSessionHasNoErrors();

        expect($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Refunded)
            ->and($order->payment->refresh()->status)->toBe(PaymentStatus::Refunded)
            ->and(OrderUndeliveredRefund::query()->sole()->status)->toBe(UndeliveredRefundStatus::Completed);
    });

    it('rejects with a reason, and the undelivered order can go on', function () {
        $refund = refundScreenUndelivered(refundScreenOrder());

        refundScreenDecide($refund, 'reject')->assertSessionHasErrors('note');
        refundScreenDecide($refund, 'reject', 'No')->assertSessionHasErrors('note');
        expect($refund->refresh()->status)->toBe(RefundStatus::Requested);

        refundScreenDecide($refund, 'reject', 'The customer changed their mind.')->assertSessionHasNoErrors();

        expect($refund->refresh()->status)->toBe(RefundStatus::Rejected)
            ->and(OrderUndeliveredRefund::query()->sole()->status)->toBe(UndeliveredRefundStatus::Rejected);

        // Decided once, whoever asks again.
        refundScreenDecide($refund);
        expect(refundScreenToast())->toBe('error')->and($refund->refresh()->status)->toBe(RefundStatus::Rejected);
    });

    it('never approves more than the payment still holds, nor money Banij does not have', function () {
        $order = refundScreenOrder();
        $refund = refundScreenPartial($order);
        RefundRequest::factory()->status(RefundStatus::Approved)->create([
            'payment_id' => $order->payment_id, 'business_account_id' => $order->business_account_id,
            'allocation_type' => AllocationType::DeliveryCharge, 'refundability' => Refundability::Always,
            'currency_code' => 'BDT', 'amount' => refundScreenTaka('2000.00'),
        ]);

        refundScreenDecide($refund)->assertSessionHasErrors('note');
        expect($refund->refresh()->status)->toBe(RefundStatus::Requested);
    });

    it('keeps one transaction number to one refund', function () {
        $first = refundScreenPartial(refundScreenOrder());
        $second = refundScreenPartial(refundScreenOrder());
        refundScreenDecide($first);
        refundScreenDecide($second);

        refundScreenRecord($first, ['how' => 'Sent by bKash to the customer.', 'reference' => 'TRX-1'])->assertSessionHasNoErrors();
        refundScreenRecord($second, ['how' => 'Sent by bKash to the customer.', 'reference' => 'TRX-1'])
            ->assertSessionHasErrors(['how' => __('refunds.refused.reference_used')]);
        refundScreenRecord($second)->assertSessionHasNoErrors();

        // No number given: none is shown.
        $this->actingAs($this->manager)->get(route('admin.refunds.show', $second->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('refund.refund_reference', null)->where('refund.hand_note', 'Sent by bKash to the customer.'));
    });
});

describe('from the order', function () {
    it('leads staff from the order to its refund until the money is back', function () {
        $order = refundScreenOrder();
        $refund = refundScreenPartial($order);
        $page = fn (User $reader) => $this->actingAs($reader)->get(route('admin.orders.show', $order->public_id));

        $page($this->admin)->assertInertia(fn (Assert $shown) => $shown
            ->has('waiting_refunds', 1)
            ->where('waiting_refunds.0.state', 'requested')
            ->where('waiting_refunds.0.amount.amount', '1300.00')
            ->where('waiting_refunds.0.url', route('admin.refunds.show', $refund->public_id)));
        // Told that it waits, without a way in they do not have.
        $page($this->orders)->assertInertia(fn (Assert $shown) => $shown->has('waiting_refunds', 1)->where('waiting_refunds.0.url', null));

        refundScreenDecide($refund);
        $page($this->admin)->assertInertia(fn (Assert $shown) => $shown->where('waiting_refunds.0.state', 'approved'));

        refundScreenRecord($refund)->assertSessionHasNoErrors();
        $page($this->admin)->assertInertia(fn (Assert $shown) => $shown->has('waiting_refunds', 0));
    });

    it('keeps the rule on fees for a fee', function () {
        $order = refundScreenOrder();
        $fee = RefundRequest::factory()->status(RefundStatus::Requested)->create([
            'payment_id' => $order->payment_id, 'business_account_id' => $order->business_account_id,
            'allocation_type' => AllocationType::RegistrationFee, 'refundability' => Refundability::Always,
            'currency_code' => 'BDT', 'amount' => refundScreenTaka('100.00'),
        ]);

        refundScreenDecide($fee)->assertSessionHasErrors('note');
        expect($fee->refresh()->status)->toBe(RefundStatus::Requested);
    });
});

describe('who may', function () {
    it('finds a refund by its order\'s reference spaced out or without dashes, and by its short code in small letters', function () {
        refundScreenPartial(refundScreenOrder());
        $failed = refundScreenOrder('sslcommerz');
        $refund = refundScreenUndelivered($failed);

        foreach ([strtolower(str_replace('-', ' ', $failed->reference)), str_replace('-', '', $failed->reference), 'rfd '.strtolower(substr($refund->public_id, -8))] as $search) {
            $this->actingAs($this->admin)->get(route('admin.refunds.index', ['search' => $search]))
                ->assertInertia(fn (Assert $page) => $page->has('refunds.data', 1)->where('refunds.data.0.id', $refund->public_id));
        }
    });

    it('shows every refund and what it is for, and finds one by its order', function () {
        $partial = refundScreenOrder();
        refundScreenPartial($partial);
        $failed = refundScreenOrder('sslcommerz');
        $refund = refundScreenUndelivered($failed);

        $list = fn (array $query = []) => $this->actingAs($this->admin)->get(route('admin.refunds.index', $query));

        $list(['status' => 'requested'])->assertInertia(fn (Assert $page) => $page
            ->component('admin/refunds/index')
            ->has('refunds.data', 2)
            ->where('refunds.data.0.kind', 'partial_delivery')
            ->where('refunds.data.0.order.reference', $partial->reference)
            ->where('refunds.data.1.kind', 'undelivered')
            ->where('refunds.data.1.method', 'SSLCommerz')
            ->where('totals.requested.count', 2)
            ->where('totals.requested.amount.amount', '4020.00')
            ->where('totals.to_send.count', 0));

        $list(['search' => $failed->reference])->assertInertia(fn (Assert $page) => $page->has('refunds.data', 1)->where('refunds.data.0.id', $refund->public_id));
        // As the bell names it.
        $list(['search' => 'RFD-'.substr($refund->public_id, -8)])->assertInertia(fn (Assert $page) => $page->has('refunds.data', 1)->where('refunds.data.0.id', $refund->public_id));

        refundScreenDecide($refund);
        $list(['status' => 'to_send'])->assertInertia(fn (Assert $page) => $page->has('refunds.data', 1)->where('refunds.data.0.id', $refund->public_id)->where('totals.to_send.count', 1));

        // The Payment Manager gives it back, so reads whom to, without links they may not open.
        $this->actingAs($this->manager)->get(route('admin.refunds.show', $refund->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('refund.customer.name', 'Ayesha Rahman')
            ->where('refund.order.url', null)
            ->where('refund.business.url', null));

        $this->actingAs($this->admin)->get(route('admin.refunds.show', $refund->public_id))->assertInertia(fn (Assert $page) => $page
            ->component('admin/refunds/show')
            ->where('refund.customer.name', 'Ayesha Rahman')
            ->where('refund.payment.paid.amount', '2720.00')
            ->where('refund.payment.remaining.amount', '2720.00')
            ->has('refund.steps', 2));
    });

    it('is closed to staff who may not see payments, and to a business', function () {
        $refund = refundScreenPartial(refundScreenOrder());

        foreach ([testPlatformStaff(PlatformRole::ContentManager), $this->account->owner] as $outsider) {
            expect($this->actingAs($outsider)->get(route('admin.refunds.index'))->status())->not->toBe(200)
                ->and($this->actingAs($outsider)->get(route('admin.refunds.show', $refund->public_id))->status())->not->toBe(200)
                ->and($this->actingAs($outsider)->post(route('admin.refunds.decide', $refund->public_id), ['decision' => 'approve'])->status())->not->toBe(200);
        }

        expect($refund->refresh()->status)->toBe(RefundStatus::Requested);
    });

    it('asks for a password and two-factor before any money is recorded as given back', function () {
        $refund = refundScreenPartial(refundScreenOrder());
        refundScreenDecide($refund);

        $this->flushSession();
        $this->actingAs($this->manager)->post(route('admin.refunds.record', $refund->public_id), ['how' => 'Sent by bKash to the customer.'])
            ->assertRedirect(route('password.confirm'));

        refundScreenRecord($refund, ['how' => 'bKash'])->assertSessionHasErrors('how');
        expect($refund->refresh()->status)->toBe(RefundStatus::Approved);
    });

    it('tells the staff who see refunds that one is waiting', function () {
        $refund = refundScreenPartial(refundScreenOrder());

        $notice = $this->manager->notifications()->get()->where('data.event', 'queue.refund_request')->sole();
        expect($notice->data['reference'])->toBe('RFD-'.strtoupper(substr($refund->public_id, -8)));
    });
});
