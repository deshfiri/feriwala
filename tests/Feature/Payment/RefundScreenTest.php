<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Domain\Order\Models\Order;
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
use Illuminate\Http\Client\Factory;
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
    $warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => $this->product->id, 'available' => 50]);

    $this->orders = testPlatformStaff(PlatformRole::OrderManager);
    $this->manager = testPlatformStaff(PlatformRole::PaymentManager);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->account = websiteTestAccount(extra: [PackageFeature::DropshippingEnabled->value => '1', PackageFeature::ProductPublishLimit->value => null]);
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
function refundScreenOrder(string $gateway = 'eps'): Order
{
    Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']));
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

    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit] as $step) {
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

        // Recorded once.
        refundScreenRecord($refund)->assertSessionHasErrors('how');
    });

    it('sends it through a gateway that takes refunds, and does not let it be recorded instead', function () {
        $refund = refundScreenPartial(refundScreenOrder('sslcommerz'));
        refundScreenDecide($refund)->assertSessionHasNoErrors();

        $page = fn () => $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()])->get(route('admin.refunds.show', $refund->public_id));
        $page()->assertInertia(fn (Assert $shown) => $shown->where('can.send', true)->where('can.record', false));
        refundScreenRecord($refund)->assertSessionHasErrors(['how' => __('refunds.refused.send_instead')]);

        Http::swap(new Factory);
        Http::fake(fn () => Http::response(['APIConnect' => 'DONE', 'status' => 'success', 'refund_ref_id' => 'REF-77']));
        $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.refunds.process', $refund->public_id), ['confirm' => '1'])->assertSessionHasNoErrors();

        // Taken by the gateway, not confirmed: nothing more may be done with it by hand.
        expect($refund->refresh()->status)->toBe(RefundStatus::Approved)
            ->and($refund->gateway_refund_reference)->toBe('REF-77')
            ->and($refund->sent_by)->toBe($this->manager->id);
        $page()->assertInertia(fn (Assert $shown) => $shown
            ->where('refund.in_flight', true)->where('refund.status_label', __('refunds.in_flight'))
            ->where('can.send', false)->where('can.record', false));
        refundScreenRecord($refund)->assertSessionHasErrors(['how' => __('refunds.refused.in_flight')]);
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
        refundScreenDecide($refund)->assertSessionHasErrors('note');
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
        $this->actingAs($this->manager)->get(route('admin.refunds.show', $refund->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('security.password_confirmed', false));

        refundScreenRecord($refund, ['how' => 'bKash'])->assertSessionHasErrors('how');
        expect($refund->refresh()->status)->toBe(RefundStatus::Approved);
    });

    it('tells the staff who see refunds that one is waiting', function () {
        $refund = refundScreenPartial(refundScreenOrder());

        $notice = $this->manager->notifications()->get()->where('data.event', 'queue.refund_request')->sole();
        expect($notice->data['reference'])->toBe('RFD-'.strtoupper(substr($refund->public_id, -8)));
    });
});
