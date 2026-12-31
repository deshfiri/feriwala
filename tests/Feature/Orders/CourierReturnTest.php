<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\VerificationCodes;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\ConfirmCodOrder;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Actions\ResendUndeliveredOrder;
use App\Domain\Order\Actions\SendCodConfirmationCode;
use App\Domain\Order\Actions\TrackCourierReturn;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Queries\StoreOrderTimeline;
use App\Domain\Order\Queries\WebsiteOrderPayload;
use App\Domain\Order\StuckOrderThresholds;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;

/*
 * A parcel coming back from the courier undelivered (return to origin): it is
 * expected in Returns as soon as the order fails, comes back or is cancelled
 * at the courier, and staff receive it line by line into stock or damaged
 * stock. Nothing about money moves here.
 *
 * The world is the case fixture's: a Partner selling from 30 units of their
 * own stock at ৳2,600, ৳80 delivery.
 */

beforeEach(function () {
    caseTestSetUp();
});

/** An order for `$quantity`, confirmed, its stock committed, and handed to a courier. */
function courierReturnShipped(?WebsiteProduct $selection = null, int $quantity = 3, bool $withShipment = true, string $method = 'cod'): Order
{
    $selection ??= test()->selection;
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    $subtotal = bcmul('2600.00', (string) $quantity, 2);

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website, new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-RTO-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => $selection->product->sku, 'quantity' => $quantity]],
        claimedUnitPrices: [$money('2600.00')],
        claimedTotals: [
            'subtotal' => $money($subtotal),
            'discount' => $money('0.00'),
            'shipping' => $money('80.00'),
            'tax' => $money('0.00'),
            'grand_total' => $money(bcadd($subtotal, '80.00', 2)),
        ],
        paymentMethod: $method,
    ));

    if ($method === 'online') {
        $payment = $order->refresh()->payment;
        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'sp-'.Str::random(8)])->save();
        app(ConfirmOrderPayment::class)->handle($payment->refresh());
    } else {
        $code = app(VerificationCodes::class)->issue(SendCodConfirmationCode::PURPOSE, $order->public_id);
        app(ConfirmCodOrder::class)->handle($order, $code);
    }

    foreach ($order->refresh()->items()->with('stockReservation')->get() as $line) {
        if ($line->stockReservation->status === StockReservationStatus::Active) {
            app(StockReservations::class)->commit($line->stockReservation);
        }
    }

    if ($withShipment) {
        Shipment::create([
            'order_id' => $order->id,
            'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->firstOrFail()->id,
            'warehouse_id' => test()->warehouse->id,
            'status' => OrderCourierStatus::Assigned,
            'tracking_number' => 'RTO-'.Str::upper(Str::random(8)),
            'currency_code' => 'BDT',
            'delivery_charge' => $money('80.00'),
            'cod_amount' => $money('0.00'),
        ]);
    }

    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
    }

    return $order->refresh();
}

/** A product of Banij's own on the warehouse's shelf, so an order for it can be sent again. */
function courierReturnFromWarehouse(): WebsiteProduct
{
    $selection = WebsiteProduct::create([
        'website_id' => test()->website->id,
        'business_account_id' => test()->account->id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00'),
        'published_at' => now(),
    ]);
    StockItem::create(['warehouse_id' => test()->warehouse->id, 'product_id' => $selection->product_id, 'available' => 10]);

    return $selection;
}

/** Banij's own gateway is set up, so an order can be paid online. */
function courierReturnTakesOnlinePayment(): void
{
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
    Http::fake(fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']));
}

function courierReturnReceive(Order $order, int $units): void
{
    $return = courierReturnFor($order);

    app(ReceiveCourierReturn::class)->handle(test()->orderManager, $return, courierReturnCounts($return, $units, 0));
}

function courierReturnMove(Order $order, OrderDeliveryStatus $to): void
{
    app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), $to, test()->orderManager, 'Customer was not at home.');
}

function courierReturnFor(Order $order): CourierReturn
{
    return CourierReturn::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
}

/** @return array<string, array{restock: int, damaged: int}> */
function courierReturnCounts(CourierReturn $return, int $restock, int $damaged): array
{
    $line = $return->items()->firstOrFail();

    return [$line->public_id => ['restock' => $restock, 'damaged' => $damaged]];
}

describe('expecting the parcel back', function () {
    it('waits in Returns for the parcel as soon as a dispatched order fails delivery', function () {
        $order = courierReturnShipped();

        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);

        $return = courierReturnFor($order);
        expect($return->status)->toBe(CourierReturnStatus::WaitingForParcel)
            ->and($return->reason)->toBe('failed_delivery')
            ->and($return->reference)->toBe('RTO-'.$order->reference)
            ->and($return->items)->toHaveCount(1)
            ->and($return->items->first()->quantity_sent)->toBe(3);

        $this->actingAs($this->orderManager)->get(route('admin.cases.index', ['type' => 'courier_return']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/cases/index')
                ->where('counts.courier_return', ['total' => 1, 'actionable' => 1])
                ->has('cases.data', 1)
                ->where('cases.data.0.kind', 'courier_return')
                ->where('cases.data.0.reference', $return->reference)
                ->where('cases.data.0.quantity', 3)
                ->where('cases.data.0.next_action.key', 'receive_parcel'));
    });

    it('keeps one parcel expected while the order moves on to coming back and returned, with the latest reason', function () {
        $order = courierReturnShipped();

        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        courierReturnMove($order, OrderDeliveryStatus::ReturnRequested);
        courierReturnMove($order, OrderDeliveryStatus::Returned);

        expect(CourierReturn::query()->where('order_id', $order->id)->count())->toBe(1)
            ->and(courierReturnFor($order)->reason)->toBe('returned');
    });

    it('expects the goods back from an order cancelled after the courier was booked', function () {
        $order = courierReturnShipped();
        $order->refresh()->moveDeliveryTo(OrderDeliveryStatus::FailedDelivery, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);

        courierReturnMove($order, OrderDeliveryStatus::Cancelled);

        expect(courierReturnFor($order)->reason)->toBe('cancelled');
    });

    it('expects nothing from an order that was never handed to a courier, or that was delivered', function () {
        $neverBooked = courierReturnShipped(withShipment: false);
        courierReturnMove($neverBooked, OrderDeliveryStatus::FailedDelivery);

        $delivered = courierReturnShipped();
        foreach ([OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered] as $step) {
            $delivered->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }
        // A customer's return after delivery is a return case (D35), not a parcel the courier failed to deliver.
        courierReturnMove($delivered, OrderDeliveryStatus::ReturnRequested);

        expect(CourierReturn::query()->count())->toBe(0);
    });

    it('stops expecting it when the order goes out again or is delivered after all, and expects the next failure afresh', function () {
        $order = courierReturnShipped();
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        $first = courierReturnFor($order);

        app(TrackCourierReturn::class)->handle($order->refresh(), OrderDeliveryStatus::CourierAssigned);

        expect($first->refresh()->status)->toBe(CourierReturnStatus::Cancelled)
            ->and($first->cancel_reason)->toBe('sent_again');

        app(TrackCourierReturn::class)->handle($order->refresh(), OrderDeliveryStatus::FailedDelivery);
        $second = courierReturnFor($order);

        expect($second->id)->not->toBe($first->id)
            ->and($second->reference)->toBe('RTO-'.$order->reference.'-2');

        app(TrackCourierReturn::class)->handle($order->refresh(), OrderDeliveryStatus::Delivered);

        expect($second->refresh()->cancel_reason)->toBe('delivered');
    });
});

describe('receiving the parcel', function () {
    it('puts good units back into the Partner\'s own stock and sets damaged ones apart, once', function () {
        $order = courierReturnShipped();
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        $return = courierReturnFor($order);
        $line = $return->items()->firstOrFail();

        $stock = $this->stock->refresh();
        [$available, $damaged] = [$stock->available, $stock->damaged];
        expect($stock->processing)->toBe(3);

        $this->actingAs($this->orderManager)
            ->post(route('admin.cases.courier-returns.receipt', $return->public_id), [
                'lines' => [['id' => $line->public_id, 'restock' => 2, 'damaged' => 1]],
                'damage_responsibility' => 'partner',
            ])
            ->assertSessionHasNoErrors();

        // The Partner's own unit, damaged on the Partner's account: no charge on top of the loss.
        expect(OrderDeliveryCharge::query()->where('order_id', $order->id)->count())->toBe(0);

        $stock = $this->stock->refresh();
        expect($stock->processing)->toBe(0)
            ->and($stock->available)->toBe($available + 2)
            ->and($stock->damaged)->toBe($damaged + 1)
            ->and($return->refresh()->status)->toBe(CourierReturnStatus::Received)
            ->and($return->received_by)->toBe($this->orderManager->id)
            ->and($line->refresh()->restocked_quantity)->toBe(2)
            ->and($line->damaged_quantity)->toBe(1);

        // Sent twice: nothing moves twice.
        app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 2, 1), null, ChargeParty::Partner);

        expect($this->stock->refresh()->available)->toBe($available + 2)
            ->and($this->stock->damaged)->toBe($damaged + 1);
    });

    it('puts units drawn from the warehouse back on the warehouse\'s shelf', function () {
        $selection = WebsiteProduct::create([
            'website_id' => $this->website->id,
            'business_account_id' => $this->account->id,
            'product_id' => websiteTestProduct()->id,
            'status' => WebsiteProductStatus::Published,
            'sync_status' => WebsiteSyncStatus::Pending,
            'currency_code' => 'BDT',
            'price' => Money::fromDecimal('2600.00'),
            'published_at' => now(),
        ]);
        $shelf = StockItem::create(['warehouse_id' => $this->warehouse->id, 'product_id' => $selection->product_id, 'available' => 10]);

        $order = courierReturnShipped($selection, 2);
        expect($shelf->refresh()->processing)->toBe(2);

        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        $return = courierReturnFor($order);
        app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 2, 0));

        expect($shelf->refresh()->processing)->toBe(0)
            ->and($shelf->available)->toBe(10);
    });

    it('refuses more units than went out, and asks for a note when some did not come back', function () {
        $order = courierReturnShipped();
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        $return = courierReturnFor($order);

        expect(fn () => app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 3, 1)))
            ->toThrow(ReturnRefused::class, 'More units');

        expect(fn () => app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 2, 0)))
            ->toThrow(ReturnRefused::class, 'Add a note');

        expect($return->refresh()->status)->toBe(CourierReturnStatus::WaitingForParcel)
            ->and($this->stock->refresh()->processing)->toBe(3);

        app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 2, 0), 'One unit lost by the courier.');

        expect($return->refresh()->received_note)->toBe('One unit lost by the courier.')
            ->and($this->stock->refresh()->processing)->toBe(1);
    });

    it('is not for staff who may only look at returns, and moves no money', function () {
        $order = courierReturnShipped();
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        $return = courierReturnFor($order);
        $charges = OrderDeliveryCharge::query()->count();

        $looker = caseTestStaffWith([PermissionCatalogue::name(PermissionModule::ReturnCase, PermissionAction::View)]);

        $this->actingAs($looker)->get(route('admin.cases.courier-returns.show', $return->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/cases/courier-return')
                ->where('courier_return.lines.0.source', 'partner')
                ->where('can.receive', false));

        $this->actingAs($looker)
            ->post(route('admin.cases.courier-returns.receipt', $return->public_id), [
                'lines' => [['id' => $return->items()->firstOrFail()->public_id, 'restock' => 3, 'damaged' => 0]],
            ])
            ->assertForbidden();

        app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 3, 0));

        expect(OrderDeliveryCharge::query()->count())->toBe($charges)
            ->and($return->refresh()->status)->toBe(CourierReturnStatus::Received);
    });

    it('shows each item with its product\'s photo, and none when the product has no photo', function () {
        $order = courierReturnShipped();
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        $return = courierReturnFor($order);
        $show = fn () => $this->actingAs($this->orderManager)->get(route('admin.cases.courier-returns.show', $return->public_id))->assertOk();

        $show()->assertInertia(fn (Assert $page) => $page->where('courier_return.lines.0.image', null));

        ProductMedia::create([
            'product_id' => $order->items()->firstOrFail()->product_id,
            'type' => ProductMedia::TYPE_IMAGE,
            'disk' => 'public',
            'path' => 'catalog/products/returned-parcel.png',
            'mime_type' => 'image/png',
            'size_bytes' => 100,
            'position' => 1,
        ]);

        $show()->assertInertia(fn (Assert $page) => $page
            ->where('courier_return.lines.0.image.url', fn (string $url) => str_ends_with($url, '/catalog/products/returned-parcel.png')));
    });

    it('does not send the Partner\'s own units out again once their parcel was counted back in', function () {
        $order = courierReturnShipped();
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        $return = courierReturnFor($order);
        app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 3, 0));
        $before = $this->stock->refresh()->buckets();
        $refusal = __('undelivered.refused.partner_units_back', ['sku' => $order->items()->firstOrFail()->sku]);

        expect(app(ResendUndeliveredOrder::class)->refusal($order->refresh()))->toBe($refusal)
            ->and(fn () => app(ResendUndeliveredOrder::class)->handle($this->orderManager, $order->refresh(), Money::zero(Currency::BDT), null, [], 'The customer asked for it again.'))
            ->toThrow(InvalidArgumentException::class, $refusal)
            ->and($this->stock->refresh()->buckets())->toBe($before);
    });

    it('cannot receive a parcel that is no longer coming back', function () {
        $order = courierReturnShipped();
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        $return = courierReturnFor($order);
        app(TrackCourierReturn::class)->handle($order->refresh(), OrderDeliveryStatus::CourierAssigned);

        expect(fn () => app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 3, 0)))
            ->toThrow(ReturnRefused::class, 'no longer waiting');
    });
});

/*
 * A failed delivery waits for its parcel (D55, amended 2026-12-14): receiving
 * it here confirms the return, which is when the courier's return charge is
 * due — to whoever was chosen when the delivery failed, else to the one
 * chosen on receipt.
 */
describe('confirming the return on receipt', function () {
    it('bills the return charge once the parcel is back, to whoever was chosen when it failed', function () {
        $order = courierReturnShipped();

        $failed = app(RecordDeliveryOutcome::class)->handle($this->orderManager, $order->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            returnStatus: ReturnProgress::Pending,
            responsibility: ChargeResponsibility::Partner,
        ));

        $kinds = fn () => OrderDeliveryCharge::query()->where('order_id', $order->id)->where('entry_type', 'charge')->where('status', '<>', 'reversed')->pluck('kind')->map(fn ($kind) => $kind->value)->all();

        expect($failed->return_status)->toBe(ReturnProgress::Pending)
            ->and($kinds())->not->toContain(DeliveryChargeKind::ReturnCharge->value);

        $return = courierReturnFor($order);
        app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 3, 0));

        $latest = OrderDeliveryOutcome::query()->where('order_id', $order->id)->orderByDesc('revision')->first();

        expect($latest->return_status)->toBe(ReturnProgress::Confirmed)
            ->and($latest->responsibility)->toBe(ChargeResponsibility::Partner)
            ->and($kinds())->toContain(DeliveryChargeKind::ReturnCharge->value);
    });

    it('asks who pays the return charge when nobody was chosen when it failed', function () {
        $order = courierReturnShipped();

        // The customer paid the courier the whole delivery charge: nothing was due then.
        app(RecordDeliveryOutcome::class)->handle($this->orderManager, $order->refresh(), new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::FailedDelivery,
            deliveryChargeCollected: Money::fromDecimal('80.00', Currency::BDT),
            returnStatus: ReturnProgress::Pending,
        ));

        $return = courierReturnFor($order);

        $this->actingAs($this->orderManager)
            ->get(route('admin.cases.courier-returns.show', $return->public_id))
            ->assertInertia(fn ($page) => $page->where('return_charge_needs_party', true));

        expect(fn () => app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 3, 0)))
            ->toThrow(ReturnRefused::class);

        expect($return->refresh()->status)->toBe(CourierReturnStatus::WaitingForParcel);

        app(ReceiveCourierReturn::class)->handle($this->orderManager, $return, courierReturnCounts($return, 3, 0), null, null, ChargeResponsibility::Banij);

        expect(OrderDeliveryOutcome::query()->where('order_id', $order->id)->orderByDesc('revision')->first()->responsibility)->toBe(ChargeResponsibility::Banij)
            ->and($return->refresh()->status)->toBe(CourierReturnStatus::Received);
    });
});

describe('what the order reads as once its parcel is back', function () {
    it('is Returned, and no longer stuck, once a failed cash on delivery parcel is received', function () {
        $order = courierReturnShipped();
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);

        $this->travel(5)->days();
        expect($order->refresh()->stage)->toBe(OrderStage::DeliveryFailed)
            ->and(app(StuckOrderThresholds::class)->counts()['stages']['delivery_failed'] ?? 0)->toBe(1);

        courierReturnReceive($order, 3);

        $this->travel(20)->days();
        expect($order->refresh()->stage)->toBe(OrderStage::Returned)
            ->and(app(StuckOrderThresholds::class)->stuckFor($order))->toBeNull()
            ->and(app(StuckOrderThresholds::class)->scope(Order::query())->whereKey($order->id)->exists())->toBeFalse()
            // Only the words change: what may be done next, and that nothing is owed, do not.
            ->and($order->delivery_status)->toBe(OrderDeliveryStatus::FailedDelivery)
            ->and(OrderPaymentState::forOrder($order))->toBe(OrderPaymentState::NothingToPay);
    });

    it('is never shown as having reached the customer', function () {
        $order = courierReturnShipped();
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        courierReturnReceive($order, 3);
        $order->refresh();

        $lastDone = fn (array $steps) => collect($steps)->where('state', 'done')->pluck('key')->last();
        $timeline = app(StoreOrderTimeline::class)->for($order);

        expect($lastDone($timeline['steps']))->toBe('shipped')
            ->and($timeline['exception'])->toBe('returned_to_origin')
            ->and($lastDone(app(WebsiteOrderPayload::class)->for($order)['tracking']['steps']))->toBe('shipped');

        // A return or an exchange is for goods the customer had.
        $this->actingAs($this->orderManager)->get(route('admin.orders.show', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('order.stage', 'returned')->where('open_case_url', null));
    });

    it('stays Delivery failed while Banij holds the customer\'s money, until it is refunded', function () {
        courierReturnTakesOnlinePayment();
        $order = courierReturnShipped(method: 'online');
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        courierReturnReceive($order, 3);

        $this->travel(5)->days();
        expect($order->refresh()->stage)->toBe(OrderStage::DeliveryFailed)
            ->and(app(StuckOrderThresholds::class)->stuckFor($order))->toBe(5);

        $refund = app(RequestUndeliveredRefund::class)->handle($this->orderManager, $order, 'Customer cancelled')->refundRequest;
        $refund->transitionTo(RefundStatus::Approved)->save();
        $refund->transitionTo(RefundStatus::Processed)->save();

        expect($order->refresh()->stage)->toBe(OrderStage::Returned)
            ->and(app(StuckOrderThresholds::class)->stuckFor($order))->toBeNull();
    });

    it('goes on when it is sent again, and a second failure waits for its own parcel', function () {
        $order = courierReturnShipped(courierReturnFromWarehouse(), 2);
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        courierReturnReceive($order, 2);
        expect($order->refresh()->stage)->toBe(OrderStage::Returned);

        $this->travel(1)->hours();
        app(ResendUndeliveredOrder::class)->handle($this->orderManager, $order, Money::zero(Currency::BDT), null, [], 'Customer confirmed by phone');
        expect($order->refresh()->stage)->not->toBeIn([OrderStage::Returned, OrderStage::DeliveryFailed]);

        $this->travel(1)->hours();
        $order->refresh()->moveDeliveryTo(OrderDeliveryStatus::Shipped, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
        courierReturnMove($order, OrderDeliveryStatus::FailedDelivery);
        expect($order->refresh()->stage)->toBe(OrderStage::DeliveryFailed);

        courierReturnReceive($order, 2);
        expect($order->refresh()->stage)->toBe(OrderStage::Returned);
    });

    it('puts right the orders whose parcel was received before this', function () {
        $received = courierReturnShipped();
        courierReturnMove($received, OrderDeliveryStatus::FailedDelivery);
        courierReturnReceive($received, 3);
        $waiting = courierReturnShipped();
        courierReturnMove($waiting, OrderDeliveryStatus::FailedDelivery);
        DB::table('orders')->where('id', $received->id)->update(['stage' => 'delivery_failed']);

        (require database_path('migrations/2027_04_03_100000_show_a_failed_order_as_returned_once_its_parcel_is_back.php'))->up();

        expect($received->refresh()->stage)->toBe(OrderStage::Returned)
            ->and($waiting->refresh()->stage)->toBe(OrderStage::DeliveryFailed);
    });
});
