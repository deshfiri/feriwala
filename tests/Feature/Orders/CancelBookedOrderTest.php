<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Courier\Actions\ApplyCourierStatus;
use App\Domain\Courier\Actions\ApplySteadfastStatus;
use App\Domain\Courier\Actions\CreateShipmentFromAllocations;
use App\Domain\Courier\Enums\CourierBookingStatus;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Enums\ShipmentStatusChangeSource;
use App\Domain\Courier\Models\CourierBookingAttempt;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\CommitPartnerStockAtDispatch;
use App\Domain\Order\Actions\GiveBackOrderStock;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Domain\Order\Actions\ResendUndeliveredOrder;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Domain\Order\Queries\PurchaseUnitsInUse;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Cancelling an order whose parcel is booked with a courier (found 2026-12-17).
 *
 * Staff cancelled the parcel with the courier, and Banij still refused: "A
 * courier still holds this order's parcel". The booking was written down when it
 * was made and never ended, so the answer was the same for ever.
 *
 * Every kind of order Banij books is taken through a booking here the way staff
 * do it, then cancelled. Each time the money goes back once, the units go back
 * once, and nothing is cancelled behind a courier's back. Nothing reaches a
 * courier: every answer is faked.
 */

require_once __DIR__.'/WholesaleOpsFixtures.php';
require_once __DIR__.'/../Courier/ShipmentLabelFixtures.php';

const BOOKED_REASON = 'The customer called and does not want it any more.';

/** Every kind of order a courier is booked for, paid for each way it can be. */
const BOOKED_KINDS = [
    'a wholesale order paid online',
    'a wholesale order paid from the wallet',
    'a storefront order, cash on delivery',
    'a storefront order paid online',
    'a storefront order of the Partner\'s own stock',
];

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::preventStrayRequests();
    shipmentLabelEnableSteadfast();
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    websiteTestFee(FeeType::WebsiteDelivery, 0);
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ProductPublishLimit->value => null]);
    $this->stock = wholesaleOpsStock();
    $this->steadfast = 'pending';

    Http::fake([
        SHIPMENT_LABEL_STEADFAST.'/create_order' => fn ($request) => Http::response([
            'status' => 200, 'message' => 'Consignment has been created successfully.',
            'consignment' => ['consignment_id' => 1424107, 'invoice' => $request['invoice'], 'tracking_code' => '15BAEB8A', 'status' => 'in_review'],
        ]),
        'https://sandbox.sslcommerz.com/*' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']),
        // What Steadfast says when it is asked about the parcel; null when it cannot be reached.
        SHIPMENT_LABEL_STEADFAST.'/status_by_invoice/*' => fn () => test()->steadfast === null
            ? Http::response('down', 500)
            : Http::response(['status' => 200, 'delivery_status' => test()->steadfast]),
    ]);
});

function bookedStorefrontOrder(string $method): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12, Road 5', 'area' => 'Mirpur 10', 'city' => 'Dhaka', 'district' => 'Dhaka', 'postcode' => '1216', 'country' => 'BD'];
    test()->account->forceFill(['account_type' => AccountType::NonConditional])->save();

    $website = Website::query()->where('business_account_id', test()->account->id)->first()
        ?? Website::factory()->forAccount(test()->account)->active()->create(['sms_verification_enabled' => false, 'contact_phone' => '01911111111']);
    WebsiteProduct::query()->firstOrCreate(['website_id' => $website->id, 'product_id' => test()->stock->product_id], [
        'business_account_id' => test()->account->id, 'status' => WebsiteProductStatus::Published, 'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT', 'price' => $money('2600.00'), 'published_at' => now(),
    ]);

    [$order] = app(PlaceWebsiteOrder::class)->handle($website, new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(), reference: 'SF-BOOK-'.Str::upper(Str::random(6)), idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+8801712345678'),
        shippingAddress: $address, billingAddress: $address,
        items: [['sku' => test()->stock->product->sku, 'quantity' => 2]], claimedUnitPrices: [$money('2600.00')],
        claimedTotals: ['subtotal' => $money('5200.00'), 'discount' => $money('0.00'), 'shipping' => $money('0.00'), 'tax' => $money('0.00'), 'grand_total' => $money('5200.00')],
        paymentMethod: $method,
    ));

    return $order->refresh();
}

/** An order of `$kind`, worked on by staff until it is booked and in Processing. */
function bookedOrder(string $kind, bool $processing = true): Order
{
    websiteTestWallet(test()->account, $kind === 'a wholesale order paid from the wallet' ? '5000.00' : '0.00');

    $order = match ($kind) {
        'a wholesale order paid online' => wholesaleOpsPayOnline(wholesaleOpsOrder(test()->account, test()->stock, 2)),
        'a wholesale order paid from the wallet' => wholesaleOpsPayFromWallet(wholesaleOpsOrder(test()->account, test()->stock, 2)),
        'a storefront order, cash on delivery' => bookedStorefrontOrder('cod'),
        'a storefront order paid online' => wholesaleOpsPayOnline(bookedStorefrontOrder('online')),
        'a storefront order of the Partner\'s own stock' => (function () {
            wholesaleOpsPayOnline(wholesaleOpsOrder(test()->account, test()->stock, 5, ['wholesale_destination' => WholesaleDestination::Warehouse]));

            return bookedStorefrontOrder('cod');
        })(),
    };

    if ($order->source === OrderSource::Website && $order->status === OrderStatus::PendingConfirmation) {
        bookedStep($order, 'confirm');
    }

    // Booked while Confirmed, and only then in Processing (D50).
    test()->actingAs(test()->staff)->post(route('admin.orders.courier-booking.store', $order->public_id))->assertSessionHasNoErrors();

    if ($processing) {
        bookedStep($order, 'start_processing');
    }

    expect($order->refresh()->shipments()->sole()->status)->toBe(OrderCourierStatus::Assigned)
        ->and($order->stage)->toBe($processing ? OrderStage::Processing : OrderStage::Confirmed);

    return $order;
}

function bookedStep(Order $order, string $step): void
{
    $route = $order->source === OrderSource::Website ? 'admin.store-orders.advance' : 'admin.orders.steps.advance';

    test()->actingAs(test()->staff)->post(route($route, [$order->public_id, $step]))->assertSessionHasNoErrors();
    $order->refresh();
}

/** The courier says the parcel is cancelled, as its own message does. */
function bookedCourierCancels(Order $order): void
{
    app(ApplySteadfastStatus::class)->handle($order->shipments()->sole(), 'cancelled', ShipmentStatusChangeSource::Webhook);
    test()->steadfast = 'cancelled';
    $order->refresh();
}

/** @param array<string, mixed> $more */
function bookedCancel(Order $order, array $more = []): TestResponse
{
    $route = $order->source === OrderSource::Website ? 'admin.store-orders.cancel' : 'admin.orders.cancellation.store';

    return test()->actingAs(test()->staff)->from(route('admin.orders.show', $order->public_id))->post(route($route, $order->public_id), ['reason' => BOOKED_REASON, ...$more]);
}

/** Where every unit is: Banij's shelf, then the Partner's own. */
function bookedShelf(): array
{
    $stock = test()->stock->refresh();
    $own = PartnerStockItem::query()->first();

    return [
        'banij' => [$stock->available, $stock->reserved, $stock->processing, $stock->sold],
        'partner' => $own === null ? null : [$own->available, $own->reserved, $own->processing, $own->sold],
    ];
}

/** The order ended, its money went back once, and its units are on sale once. */
function bookedExpectCancelled(Order $order, string $kind): void
{
    $order->refresh();
    $wallet = Wallet::query()->where('business_account_id', test()->account->id)->sole()->total->toDecimal();

    expect($order->cancelled_at)->not->toBeNull()
        ->and($order->cancellation_reason)->toBe(BOOKED_REASON)
        ->and($order->stage)->toBe(OrderStage::Cancelled)
        ->and(OrderRevisionEligibility::hasLiveCourierBooking($order))->toBeFalse()
        ->and(CourierReturn::query()->where('order_id', $order->id)->where('status', CourierReturnStatus::WaitingForParcel->value)->count())->toBe(0);

    match ($kind) {
        'a wholesale order paid online' => expect($order->status)->toBe(OrderStatus::Refunded)
            ->and($wallet)->toBe('1100.00')
            ->and($order->fulfillment_status)->toBe(OrderFulfillmentStatus::Cancelled)
            ->and(bookedShelf())->toBe(['banij' => [50, 0, 0, 0], 'partner' => null]),
        'a wholesale order paid from the wallet' => expect($order->status)->toBe(OrderStatus::Refunded)
            ->and($wallet)->toBe('5000.00')
            ->and(bookedShelf())->toBe(['banij' => [50, 0, 0, 0], 'partner' => null]),
        'a storefront order, cash on delivery' => expect($order->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment->status)->toBe(PaymentStatus::Cancelled)
            ->and(RefundRequest::query()->count())->toBe(0)
            ->and(bookedShelf())->toBe(['banij' => [50, 0, 0, 0], 'partner' => null]),
        // The customer's money waits in Refunds for staff to decide (D75).
        'a storefront order paid online' => expect($order->status)->toBe(OrderStatus::RefundPending)
            ->and(RefundRequest::query()->where('payment_id', $order->payment_id)->sole()->status)->toBe(RefundStatus::Requested)
            ->and(bookedShelf())->toBe(['banij' => [50, 0, 0, 0], 'partner' => null]),
        // Five bought and kept at Banij Warehouse: all five are the Partner's to sell again.
        'a storefront order of the Partner\'s own stock' => expect($order->status)->toBe(OrderStatus::Cancelled)
            ->and(bookedShelf())->toBe(['banij' => [45, 0, 0, 5], 'partner' => [5, 0, 0, 0]]),
    };
}

describe('once the courier has cancelled the parcel', function () {
    it('is cancelled by staff, with its money and its stock back once', function (string $kind) {
        $order = bookedOrder($kind);
        bookedCourierCancels($order);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where($order->source === OrderSource::Website ? 'store_order.can.cancel' : 'can.cancel', true));

        bookedCancel($order)->assertSessionHasNoErrors();
        bookedExpectCancelled($order, $kind);

        // Pressed twice, or by two people: nothing moves again.
        bookedCancel($order);
        bookedExpectCancelled($order, $kind);
    })->with(BOOKED_KINDS);
});

/** Nothing about the order, its money, its stock or its parcel changed. */
function bookedExpectUntouched(Order $order, array $shelf, OrderStatus $status): void
{
    expect($order->refresh()->status)->toBe($status)
        ->and($order->cancelled_at)->toBeNull()
        ->and($order->shipments()->sole()->status)->toBe(OrderCourierStatus::Assigned)
        ->and(RefundRequest::query()->count())->toBe(0)
        ->and(CourierReturn::query()->count())->toBe(0)
        ->and(bookedShelf())->toBe($shelf);
}

describe('while the courier still has the parcel', function () {
    it('is refused, with the courier named and nothing changed', function (string $kind) {
        $order = bookedOrder($kind);
        $shelf = bookedShelf();
        $status = $order->status;

        bookedCancel($order)->assertSessionHasErrors(['parcel_cancelled' => __('courier.parcel.cancel_first', ['courier' => 'Steadfast Courier'])]);

        bookedExpectUntouched($order, $shelf, $status);
    })->with(BOOKED_KINDS);

    it('is cancelled once staff say they cancelled the parcel there, and the parcel says who said so', function (string $kind) {
        $order = bookedOrder($kind);

        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasNoErrors();

        bookedExpectCancelled($order, $kind);
        $parcel = $order->shipments()->sole();

        expect($parcel->status)->toBe(OrderCourierStatus::Cancelled)
            ->and($parcel->cancelled_by)->toBe($this->staff->id)
            ->and($parcel->cancellation_reason)->toBe(__('courier.parcel.cancelled_by_staff', ['reason' => BOOKED_REASON]))
            ->and(DB::table('audit_logs')->where('action', 'shipment.status_advanced')->where('actor_id', $this->staff->id)->count())->toBe(1);
    })->with(BOOKED_KINDS);

    it('needs nobody\'s word when Steadfast itself says it is cancelled, its message having gone missing', function (string $kind) {
        $order = bookedOrder($kind);
        $this->steadfast = 'cancelled';

        bookedCancel($order)->assertSessionHasNoErrors();

        bookedExpectCancelled($order, $kind);
        expect($order->shipments()->sole()->cancelled_by)->toBeNull();
    })->with(BOOKED_KINDS);

    it('does not wait for a courier that cannot be reached', function () {
        $order = bookedOrder('a wholesale order paid online');
        $this->steadfast = null;

        bookedCancel($order)->assertSessionHasErrors('parcel_cancelled');
        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasNoErrors();

        bookedExpectCancelled($order, 'a wholesale order paid online');
    });

    it('is never cancelled once the courier says it was delivered, whatever anybody says', function (string $says) {
        $order = bookedOrder('a storefront order, cash on delivery');
        $shelf = bookedShelf();
        $this->steadfast = $says;

        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasErrors(['parcel_cancelled' => __('courier.parcel.already_left', ['courier' => 'Steadfast Courier'])]);

        bookedExpectUntouched($order, $shelf, OrderStatus::Processing);
    })->with(['delivered', 'delivered_approval_pending', 'partial_delivered', 'partial_delivered_approval_pending']);

    it('is cancelled when it is packed or on hold too', function (string $kind, string $where) {
        $order = bookedOrder($kind);

        if ($where === 'packed') {
            bookedStep($order, 'mark_packed');
            expect($order->stage)->toBe(OrderStage::Packed);
        } else {
            $this->actingAs($this->staff)->post(route('admin.orders.hold', $order->public_id), ['reason' => 'The customer asked us to wait.'])->assertSessionHasNoErrors();
            expect($order->refresh()->stage)->toBe(OrderStage::OnHold);
        }

        bookedCancel($order)->assertSessionHasErrors('parcel_cancelled');
        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasNoErrors();

        bookedExpectCancelled($order, $kind);
    })->with(BOOKED_KINDS)->with(['packed', 'on hold']);

    it('is not cancelled once it has been handed over', function (string $kind) {
        $order = bookedOrder($kind);
        bookedStep($order, 'mark_packed');
        bookedStep($order, 'dispatch');

        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasErrors();

        expect($order->refresh()->cancelled_at)->toBeNull()
            ->and($order->shipments()->sole()->status)->not->toBe(OrderCourierStatus::Cancelled);
    })->with(BOOKED_KINDS);

    it('leaves the parcel as it was when the order is refused for another reason', function () {
        // One of its units is already in a customer's order, so the purchase cannot be taken back.
        $order = bookedOrder('a wholesale order paid online');
        $line = $order->items()->sole();
        app(PartnerStock::class)->receive($this->account, $line->product_id, null, 2, new MovementContext(
            reason: 'Bought before the store-or-deliver choice', sourceType: 'order_item', sourceId: $line->id, idempotencyKey: ReversePartnerPurchase::creditKey($line),
        ));
        app(StockReservations::class)->reserveFromPartner($this->account, $this->stock->product, null, 1, ReservationKind::CashOnDelivery, 'A-CUSTOMER');

        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasErrors('reason');

        expect($order->refresh()->cancelled_at)->toBeNull()
            ->and($order->shipments()->sole()->status)->toBe(OrderCourierStatus::Assigned)
            ->and($order->delivery_status)->toBe(OrderDeliveryStatus::CourierAssigned)
            ->and(CourierReturn::query()->count())->toBe(0);
    });
});

describe('whose it is to cancel', function () {
    it('is not the business\'s once its wholesale parcel is booked, even while it is only Confirmed', function () {
        $order = bookedOrder('a wholesale order paid online', processing: false);
        $owner = $this->account->owner;

        $this->actingAs($owner)->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.cancel', false)->where('can.cancel_refunds', false));
        $this->actingAs($owner)->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Changed our mind.'])->assertSessionHasErrors();

        expect(CancelPaidWholesaleOrder::cancellable($order->refresh()))->toBeFalse()
            ->and(fn () => app(CancelPaidWholesaleOrder::class)->handle($order, $owner, 'Changed our mind.'))->toThrow(OrderRefused::class, __('orders.wholesale_cancel.courier_booked_business'))
            ->and($order->refresh()->status)->toBe(OrderStatus::Paid);

        // Staff can, the parcel first.
        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasNoErrors();
        bookedExpectCancelled($order, 'a wholesale order paid online');
    });

    it('is not the Partner\'s or the customer\'s once a storefront parcel is booked', function () {
        $order = bookedOrder('a storefront order, cash on delivery', processing: false);
        $owner = $this->account->owner;

        $this->actingAs($owner)->get(route('store-orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.cancel', false));
        $this->actingAs($owner)->post(route('store-orders.cancel', $order->public_id), ['reason' => 'Changed our mind.'])
            ->assertSessionHasErrors(['reason' => __('store_orders.refused.courier_booked')]);

        expect(fn () => app(CancelStoreOrder::class)->byStorefront($order->refresh()))->toThrow(StoreOrderRefused::class, __('store_orders.refused.courier_booked'))
            ->and($order->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($order->shipments()->sole()->status)->toBe(OrderCourierStatus::Assigned);

        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasNoErrors();
        bookedExpectCancelled($order, 'a storefront order, cash on delivery');
    });

    it('is still the business\'s and the Partner\'s before anything is booked', function () {
        websiteTestWallet($this->account, '0.00');
        $wholesale = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2));
        $store = bookedStorefrontOrder('cod');
        $owner = $this->account->owner;

        $this->actingAs($owner)->post(route('wholesale.orders.cancellation.store', $wholesale->public_id), ['reason' => 'Changed our mind.'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('store-orders.cancel', $store->public_id), ['reason' => 'Changed our mind.'])->assertSessionHasNoErrors();

        expect($wholesale->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($store->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(bookedShelf()['banij'])->toBe([50, 0, 0, 0]);
    });

    it('is nobody\'s without the right to change orders', function () {
        $order = bookedOrder('a wholesale order paid online');

        $this->actingAs(testPlatformStaff(PlatformRole::ReportViewer))
            ->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => BOOKED_REASON, 'parcel_cancelled' => true])
            ->assertForbidden();

        expect($order->refresh()->shipments()->sole()->status)->toBe(OrderCourierStatus::Assigned);
    });
});

describe('units that come back once', function () {
    it('closes the parcel Returns was waiting for, so it cannot be received as well', function () {
        $order = bookedOrder('a wholesale order paid online');
        bookedCourierCancels($order);
        $return = CourierReturn::query()->sole();
        expect($return->status)->toBe(CourierReturnStatus::WaitingForParcel);

        bookedCancel($order)->assertSessionHasNoErrors();

        expect($return->refresh()->status)->toBe(CourierReturnStatus::Cancelled)
            ->and($return->cancel_reason)->toBe(CourierReturn::CANCELLED_WITH_ORDER)
            ->and(fn () => app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2]]))->toThrow(ReturnRefused::class)
            ->and(bookedShelf()['banij'])->toBe([50, 0, 0, 0]);
        $this->actingAs($this->staff)->get(route('admin.cases.courier-returns.show', $return->public_id))->assertOk();
    });

    it('waits for the parcel when the courier still has the goods, then counts it in', function () {
        $order = bookedOrder('a wholesale order paid online');
        bookedCourierCancels($order);

        bookedCancel($order, ['goods_with_courier' => true])->assertSessionHasNoErrors();

        // The money is back at once; the units are not here yet.
        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and(Wallet::query()->where('business_account_id', $this->account->id)->sole()->total->toDecimal())->toBe('1100.00')
            ->and(bookedShelf()['banij'])->toBe([48, 0, 2, 0]);

        $return = CourierReturn::query()->sole();
        expect($return->status)->toBe(CourierReturnStatus::WaitingForParcel);

        // One good, one damaged on the way.
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 1, 'damaged' => 1]], damageResponsibility: ChargeParty::Banij);

        expect(bookedShelf()['banij'])->toBe([49, 0, 0, 0])
            ->and($this->stock->refresh()->damaged)->toBe(1)
            ->and($order->refresh()->status)->toBe(OrderStatus::Refunded);
    });

    it('says so for a parcel staff cancel there and then, too', function () {
        $order = bookedOrder('a storefront order, cash on delivery');

        bookedCancel($order, ['parcel_cancelled' => true, 'goods_with_courier' => true])->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(bookedShelf()['banij'])->toBe([48, 0, 2, 0]);
        $return = CourierReturn::query()->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2]]);
        expect(bookedShelf()['banij'])->toBe([50, 0, 0, 0]);
    });

    it('puts nothing back again for a parcel already received', function (string $kind) {
        $order = bookedOrder($kind);
        bookedCourierCancels($order);
        $return = CourierReturn::query()->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2]]);
        expect(bookedShelf()['banij'])->toBe([50, 0, 0, 0]);
        // Another order's units are in processing: never mistaken for these.
        wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 3));
        expect(bookedShelf()['banij'])->toBe([47, 0, 3, 0]);

        bookedCancel($order)->assertSessionHasNoErrors();

        expect($order->refresh()->cancelled_at)->not->toBeNull()
            ->and(bookedShelf()['banij'])->toBe([47, 0, 3, 0])
            ->and($return->refresh()->status)->toBe(CourierReturnStatus::Received);
    })->with(['a wholesale order paid online', 'a storefront order, cash on delivery', 'a storefront order paid online']);
});

/*
 * Orders cancelled before that: their units went back on sale, and the parcel
 * the courier had cancelled was left waiting in Returns (2026-12-17).
 */
describe('an order cancelled before its parcel was closed with it', function () {
    it('counts nothing in again when its parcel is received, closes it, and says so', function (string $kind) {
        $order = bookedOrder($kind);
        bookedCourierCancels($order);
        bookedCancel($order)->assertSessionHasNoErrors();
        $return = CourierReturn::query()->sole();
        $return->forceFill(['status' => CourierReturnStatus::WaitingForParcel, 'cancelled_at' => null, 'cancel_reason' => null])->save();
        // Another order's units are in processing: never mistaken for these.
        wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 3));
        expect(bookedShelf()['banij'])->toBe([47, 0, 3, 0]);

        $received = $this->actingAs($this->staff)
            ->post(route('admin.cases.courier-returns.receipt', $return->public_id), ['lines' => [['id' => $return->items()->sole()->public_id, 'restock' => 2, 'damaged' => 0]]])
            ->assertSessionHasNoErrors();

        expect(bookedShelf()['banij'])->toBe([47, 0, 3, 0]);
        $received->assertInertiaFlash('toast.message', __('cases.flash.courier_return_closed'));
        expect($return->refresh()->status)->toBe(CourierReturnStatus::Cancelled)
            ->and($return->cancel_reason)->toBe(CourierReturn::CANCELLED_WITH_ORDER)
            ->and($return->received_at)->toBeNull();
    })->with(['a wholesale order paid online', 'a storefront order, cash on delivery', 'a storefront order paid online']);

    it('counts a Vendor\'s units in once, too', function () {
        websiteTestWallet($this->account, '0.00');
        $offer = supplierTestOffer(Supplier::factory()->create(['status' => SupplierStatus::Approved]), $this->stock->product, preferred: true);
        $shelf = fn () => array_filter($offer->stock()->sole()->buckets());
        $hold = fn (int $units, string $reference) => app(StockReservations::class)->reserveFromSupplier($offer, $units, ReservationKind::OnlinePayment, $reference, $this->account);
        // Held at the Vendor, as checkout holds a product a Vendor supplies.
        $order = wholesaleOpsOrder($this->account, $this->stock, 2);
        $line = $order->items()->sole();
        app(StockReservations::class)->release($line->stockReservation, 'Held at the Vendor instead.');
        $pdo = DB::connection()->getPdo();
        $pdo->exec('ALTER TABLE order_items DISABLE TRIGGER USER');
        DB::table('order_items')->where('id', $line->id)->update(['stock_reservation_id' => $hold(2, $order->reference.'-V1')->id]);
        $pdo->exec('ALTER TABLE order_items ENABLE TRIGGER USER');
        $order = wholesaleOpsPayOnline($order->refresh());
        $vendorHold = $line->refresh()->stockReservation;
        $vendorHold->status === StockReservationStatus::Active && app(StockReservations::class)->commit($vendorHold);
        Shipment::create([
            'order_id' => $order->id, 'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->value('id'),
            'warehouse_id' => $this->stock->warehouse_id, 'status' => OrderCourierStatus::Assigned, 'tracking_number' => 'VENDOR-1',
            'currency_code' => 'BDT', 'delivery_charge' => Money::fromDecimal('80.00', Currency::BDT),
        ]);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);
        $order->moveCourierTo(OrderCourierStatus::Assigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);
        expect($shelf())->toBe(['available' => 8, 'processing' => 2]);

        bookedCancel($order->refresh(), ['parcel_cancelled' => true])->assertSessionHasNoErrors();
        expect($shelf())->toBe(['available' => 10]);
        $return = CourierReturn::query()->sole();
        $return->forceFill(['status' => CourierReturnStatus::WaitingForParcel, 'cancelled_at' => null, 'cancel_reason' => null])->save();
        app(StockReservations::class)->commit($hold(3, 'ANOTHER-ORDER'));

        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2]]);

        expect($shelf())->toBe(['available' => 7, 'processing' => 3])
            ->and($return->refresh()->status)->toBe(CourierReturnStatus::Cancelled);
    });

    it('sends a Vendor\'s units out again once their parcel was counted back in', function () {
        websiteTestWallet($this->account, '0.00');
        $offer = supplierTestOffer(Supplier::factory()->create(['status' => SupplierStatus::Approved]), $this->stock->product, preferred: true);
        $shelf = fn () => array_filter($offer->stock()->sole()->buckets());
        $order = wholesaleOpsOrder($this->account, $this->stock, 2);
        $line = $order->items()->sole();
        app(StockReservations::class)->release($line->stockReservation, 'Held at the Vendor instead.');
        $pdo = DB::connection()->getPdo();
        $pdo->exec('ALTER TABLE order_items DISABLE TRIGGER USER');
        DB::table('order_items')->where('id', $line->id)->update(['stock_reservation_id' => app(StockReservations::class)->reserveFromSupplier($offer, 2, ReservationKind::OnlinePayment, $order->reference.'-V1', $this->account)->id]);
        $pdo->exec('ALTER TABLE order_items ENABLE TRIGGER USER');
        $order = wholesaleOpsPayOnline($order->refresh());
        // Payment holds it for a look (the stand-in hold is named apart from the line); staff let it go on.
        $this->actingAs($this->staff)->post(route('admin.orders.hold.release', $order->public_id))->assertSessionHasNoErrors();
        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($line->refresh()->stockReservation->status)->toBe(StockReservationStatus::Committed);
        Shipment::create([
            'order_id' => $order->id, 'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->value('id'),
            'warehouse_id' => $this->stock->warehouse_id, 'status' => OrderCourierStatus::Assigned, 'tracking_number' => 'VENDOR-2',
            'currency_code' => 'BDT', 'delivery_charge' => Money::fromDecimal('80.00', Currency::BDT),
        ]);
        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped] as $step) {
            $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
        }
        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::FailedDelivery, $this->staff, 'Nobody was home.');
        $return = CourierReturn::query()->sole();
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2]]);
        expect($shelf())->toBe(['available' => 10]);

        $this->travel(1)->hours();
        app(ResendUndeliveredOrder::class)->handle($this->staff, $order->refresh(), Money::zero(Currency::BDT), null, [], 'The customer asked for it again.');

        expect($shelf())->toBe(['available' => 8, 'processing' => 2])
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::CourierAssigned);
    });

    it('waits for no parcel when the courier cancels it only after the units went back', function () {
        $order = bookedOrder('a storefront order, cash on delivery');
        app(GiveBackOrderStock::class)->handle($order, $this->staff, BOOKED_REASON);
        expect(bookedShelf()['banij'])->toBe([50, 0, 0, 0]);

        bookedCourierCancels($order);

        expect($order->delivery_status)->toBe(OrderDeliveryStatus::Cancelled)
            ->and(CourierReturn::query()->count())->toBe(0);
    });
});

describe('a booking the courier never confirmed', function () {
    beforeEach(function () {
        websiteTestWallet($this->account, '0.00');
        $this->order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2));
        $this->attempt = fn (CourierBookingStatus $status, $started) => CourierBookingAttempt::query()->create([
            'order_id' => $this->order->id, 'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Steadfast->value)->value('id'),
            'attempted_by' => $this->staff->id, 'status' => $status, 'idempotency_key' => (string) Str::uuid(), 'started_at' => $started,
        ]);
    });

    it('is checked by staff in the courier\'s panel first', function (CourierBookingStatus $status) {
        $attempt = ($this->attempt)($status, now()->subMinutes(30));

        bookedCancel($this->order)->assertSessionHasErrors(['parcel_cancelled' => __('courier.parcel.check_first')]);
        expect($this->order->refresh()->cancelled_at)->toBeNull()->and($attempt->refresh()->status)->toBe($status);

        bookedCancel($this->order, ['parcel_cancelled' => true])->assertSessionHasNoErrors();
        bookedExpectCancelled($this->order, 'a wholesale order paid online');
        expect($attempt->refresh()->status)->toBe(CourierBookingStatus::Failed);
    })->with(['its answer was lost' => CourierBookingStatus::Uncertain, 'it stopped half way' => CourierBookingStatus::Pending]);

    it('is left alone while it is being made', function () {
        ($this->attempt)(CourierBookingStatus::Pending, now()->subSeconds(20));

        bookedCancel($this->order, ['parcel_cancelled' => true])->assertSessionHasErrors(['parcel_cancelled' => __('courier.parcel.being_booked')]);

        expect($this->order->refresh()->cancelled_at)->toBeNull();
    });

    it('does not stand in the way when it simply failed', function () {
        ($this->attempt)(CourierBookingStatus::Failed, now()->subMinutes(5));

        bookedCancel($this->order)->assertSessionHasNoErrors();
        bookedExpectCancelled($this->order, 'a wholesale order paid online');
    });
});

describe('the other couriers', function () {
    it('cancels with each of them, on their word or on staff\'s', function (CourierProviderCode $code, string $cancelled, string $collected) {
        websiteTestWallet($this->account, '0.00');
        CourierProvider::query()->where('code', $code->value)->update(['is_enabled' => true]);
        $make = function () use ($code): Order {
            $order = bookedStorefrontOrder('cod');

            if ($order->status === OrderStatus::PendingConfirmation) {
                bookedStep($order, 'confirm');
            }

            app(CreateShipmentFromAllocations::class)->handle(
                $order, $code, Money::fromDecimal('80.00', Currency::BDT), [['weight' => '1.0']], test()->staff, 'TRK-'.Str::upper(Str::random(6)), Money::fromDecimal('5200.00', Currency::BDT),
            );

            return $order->refresh();
        };

        // The courier's own message.
        $order = $make();
        app(ApplyCourierStatus::class)->handle($order->shipments()->sole(), $code, $cancelled, ShipmentStatusChangeSource::Webhook);
        bookedCancel($order)->assertSessionHasNoErrors();
        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)->and(bookedShelf()['banij'])->toBe([50, 0, 0, 0]);

        // It cannot be asked, so staff say.
        $order = $make();
        bookedCancel($order)->assertSessionHasErrors(['parcel_cancelled' => __('courier.parcel.cancel_first', ['courier' => $code->label()])]);
        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasNoErrors();
        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)->and(bookedShelf()['banij'])->toBe([50, 0, 0, 0]);

        // Collected already, though nobody marked it shipped here.
        $order = $make();
        app(ApplyCourierStatus::class)->handle($order->shipments()->sole(), $code, $collected, ShipmentStatusChangeSource::Webhook);
        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasErrors(['parcel_cancelled' => __('courier.parcel.already_left', ['courier' => $code->label()])]);
        expect($order->refresh()->cancelled_at)->toBeNull();
    })->with([
        'Pathao' => [CourierProviderCode::Pathao, 'order.pickup-cancelled', 'order.picked'],
        'Carrybee' => [CourierProviderCode::Carrybee, 'order.pickup-cancelled', 'order.in-transit'],
        'RedX' => [CourierProviderCode::Redx, 'cancelled', 'picked-up'],
    ]);

    it('cancels with a parcel staff recorded by hand', function () {
        websiteTestWallet($this->account, '0.00');
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2));
        shipmentLabelManual($order, cod: null);

        // No courier's panel to send anybody to.
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.cancel_parcel.live', true)->where('can.cancel_parcel.courier', null)->where('can.cancel_parcel.asks', false));
        bookedCancel($order)->assertSessionHasErrors(['parcel_cancelled' => __('courier.parcel.cancel_first_by_hand')]);
        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasNoErrors();

        bookedExpectCancelled($order, 'a wholesale order paid online');
    });
});

describe('what staff are shown', function () {
    it('names the parcel before it is cancelled, and says when only the parcel has ended', function (string $kind) {
        $order = bookedOrder($kind);
        $page = fn () => test()->actingAs(test()->staff)->get(route('admin.orders.show', $order->public_id));
        $committed = $kind !== 'a storefront order of the Partner\'s own stock';

        $page()->assertInertia(fn (Assert $page) => $page
            ->where('can.cancel_parcel.live', true)->where('can.cancel_parcel.asks', true)->where('can.cancel_parcel.courier', 'Steadfast Courier')
            ->where('can.cancel_parcel.tracking', '15BAEB8A')->where('can.cancel_parcel.goods', $committed)->where('can.parcel_ended', false));
        $this->getJson(route('admin.orders.quick-view', $order->public_id))->assertJsonPath('cancel_parcel.live', true);

        bookedCourierCancels($order);

        $page()->assertInertia(fn (Assert $page) => $page
            ->where('can.parcel_ended', true)
            ->where('can.cancel_parcel', $committed ? ['live' => false, 'unsure' => false, 'courier' => 'Steadfast Courier', 'tracking' => '15BAEB8A', 'status' => 'Cancelled', 'asks' => false, 'goods' => true] : null));
        $this->getJson(route('admin.orders.quick-view', $order->public_id))->assertJsonPath('order_actions.cancel', fn (?string $url) => $url !== null);

        bookedCancel($order)->assertSessionHasNoErrors();
        $page()->assertInertia(fn (Assert $page) => $page->where('can.parcel_ended', false)->where('can.cancel_parcel', null));
        // It could not go on: its parcel can never be booked again.
        $this->getJson(route('admin.orders.quick-view', $order->public_id))->assertJsonPath('order_actions.reinstate', null);
    })->with(BOOKED_KINDS);

    it('cannot be brought back, as no parcel could be booked for it', function () {
        $order = bookedOrder('a storefront order, cash on delivery');
        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasNoErrors();

        expect(fn () => app(ReinstateCancelledOrder::class)->handle($order->refresh(), $this->staff, 'The customer wants it after all.'))
            ->toThrow(StoreOrderRefused::class, __('orders.reinstate.parcel_cancelled'))
            ->and(bookedShelf()['banij'])->toBe([50, 0, 0, 0]);
    });

    it('can still be brought back when no courier was booked', function () {
        websiteTestWallet($this->account, '0.00');
        $order = bookedStorefrontOrder('cod');
        bookedCancel($order)->assertSessionHasNoErrors();

        app(ReinstateCancelledOrder::class)->handle($order->refresh(), $this->staff, 'The customer wants it after all.');

        expect($order->refresh()->status)->not->toBe(OrderStatus::Cancelled);
    });

    it('asks where the goods are of one brought back before it was paid, once a courier is booked', function () {
        websiteTestWallet($this->account, '0.00');
        $order = bookedStorefrontOrder('online');
        bookedCancel($order)->assertSessionHasNoErrors();
        app(ReinstateCancelledOrder::class)->handle($order->refresh(), $this->staff, 'The customer wants it after all.');
        $order = wholesaleOpsPayOnline($order->refresh());
        $this->post(route('admin.orders.courier-booking.store', $order->public_id))->assertSessionHasNoErrors();

        $this->getJson(route('admin.orders.quick-view', $order->public_id))->assertJsonPath('cancel_parcel.goods', true);
    });

    it('names an order brought back among those a purchase\'s units went to', function () {
        websiteTestWallet($this->account, '0.00');
        $purchase = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 5, ['wholesale_destination' => WholesaleDestination::Warehouse]));
        $order = bookedStorefrontOrder('cod');
        bookedCancel($order)->assertSessionHasNoErrors();
        expect(app(PurchaseUnitsInUse::class)->sentence($purchase->refresh()))->not->toContain($order->reference);

        app(ReinstateCancelledOrder::class)->handle($order->refresh(), $this->staff, 'The customer wants it after all.');

        expect(app(PurchaseUnitsInUse::class)->sentence($purchase))->toContain($order->reference);
    });
});

it('ends a storefront order being picked, or given to a courier, by way of On hold', function (OrderStatus $at) {
    $order = bookedOrder('a storefront order, cash on delivery');
    bookedCourierCancels($order);

    foreach ($at === OrderStatus::Picking ? [OrderStatus::ReadyForFulfillment, OrderStatus::Picking] : [OrderStatus::ReadyForFulfillment, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::CourierAssigned] as $step) {
        $order->refresh()->moveTo($step, new StatusChange(reason: 'Moved by the test.'), OrderStatusChangeSource::Staff);
    }

    $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))->assertInertia(fn (Assert $page) => $page->where('store_order.can.cancel', true));
    bookedCancel($order)->assertSessionHasNoErrors();

    bookedExpectCancelled($order, 'a storefront order, cash on delivery');
    expect($order->hold_resume)->toBe(['track' => 'status', 'value' => $at->value]);
})->with([OrderStatus::Picking, OrderStatus::CourierAssigned]);

/*
 * Found by the review of this change (2026-12-17): the unusual ways in.
 */
describe('the unusual ways in', function () {
    it('is still not the customer\'s or the Partner\'s once the courier has cancelled the parcel', function () {
        $order = bookedOrder('a storefront order, cash on delivery', processing: false);
        bookedCourierCancels($order);
        $return = CourierReturn::query()->sole();
        $shelf = bookedShelf();

        expect(CancelStoreOrder::mayBeCancelledByPartner($order))->toBeFalse()
            ->and(fn () => app(CancelStoreOrder::class)->byStorefront($order))->toThrow(StoreOrderRefused::class)
            ->and(fn () => app(CancelStoreOrder::class)->handle($order, $this->account->owner, 'Changed our mind.', asPartner: true))->toThrow(StoreOrderRefused::class)
            ->and($order->refresh()->cancelled_at)->toBeNull()
            // Only staff know where the goods are: they are still expected back.
            ->and($return->refresh()->status)->toBe(CourierReturnStatus::WaitingForParcel)
            ->and(bookedShelf())->toBe($shelf);
    });

    it('is not cancelled after it went out and came to nothing, whatever the courier calls it then', function (bool $byCourier) {
        $order = bookedOrder('a wholesale order paid online');
        bookedStep($order, 'mark_packed');
        bookedStep($order, 'dispatch');
        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::FailedDelivery, $this->staff, 'Nobody at the address.');
        // Steadfast has no "collected", so its parcel still reads as booked.
        expect($order->shipments()->sole()->status)->toBe(OrderCourierStatus::Assigned);

        if ($byCourier) {
            bookedCourierCancels($order);
        }

        bookedCancel($order, ['parcel_cancelled' => true])->assertSessionHasErrors();

        // Its money goes back through the undelivered refund (D56), once the parcel is back.
        expect($order->refresh()->cancelled_at)->toBeNull()
            ->and(CancelPaidWholesaleOrder::cancellableByStaff($order))->toBeFalse()
            ->and(Wallet::query()->where('business_account_id', $this->account->id)->sole()->total->toDecimal())->toBe('0.00')
            ->and(RefundRequest::query()->count())->toBe(0);
    })->with(['the courier cancels it' => true, 'staff say they did' => false]);

    it('puts units back once for an order whose first cancellation was undone', function (string $then) {
        websiteTestWallet($this->account, '0.00');
        $order = bookedStorefrontOrder('cod');
        bookedStep($order, 'confirm');
        bookedCancel($order)->assertSessionHasNoErrors();
        app(ReinstateCancelledOrder::class)->handle($order->refresh(), $this->staff, 'The customer wants it after all.');
        // Taken again by a second hold.
        foreach ($order->refresh()->items as $item) {
            $again = StockReservation::query()->where('reference', 'like', $order->reference.'-L%-R%')->sole();
            $again->status === StockReservationStatus::Active && app(StockReservations::class)->commit($again);
        }
        expect(bookedShelf()['banij'])->toBe([48, 0, 2, 0]);
        $this->actingAs($this->staff)->post(route('admin.orders.courier-booking.store', $order->public_id))->assertSessionHasNoErrors();
        bookedCourierCancels($order);
        $return = CourierReturn::query()->sole();
        $receive = fn () => app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2]]);
        // Another order's units, never to be mistaken for these.
        wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 4));

        match ($then) {
            'received first' => [$receive(), bookedCancel($order)->assertSessionHasNoErrors()],
            'cancelled first' => bookedCancel($order)->assertSessionHasNoErrors(),
            'cancelled, received later' => [bookedCancel($order, ['goods_with_courier' => true])->assertSessionHasNoErrors(), $receive()],
        };

        expect($order->refresh()->cancelled_at)->not->toBeNull()
            ->and(bookedShelf()['banij'])->toBe([46, 0, 4, 0]);
    })->with(['received first', 'cancelled first', 'cancelled, received later']);

    it('leaves a Partner\'s own units that went with the parcel to its return', function () {
        $order = bookedOrder('a storefront order of the Partner\'s own stock');
        app(CommitPartnerStockAtDispatch::class)->handle($order->refresh());
        bookedCourierCancels($order);
        $return = CourierReturn::query()->sole();
        expect(bookedShelf()['partner'])->toBe([3, 0, 2, 0]);

        app(GiveBackOrderStock::class)->handle($order, $this->staff, BOOKED_REASON);

        expect($return->refresh()->status)->toBe(CourierReturnStatus::WaitingForParcel);
        app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2]]);
        expect(bookedShelf()['partner'])->toBe([5, 0, 0, 0]);
    });

    it('believes staff about the goods of an unpaid order, too', function (bool $withCourier) {
        $order = wholesaleOpsOrder($this->account, $this->stock, 2);
        app(StockReservations::class)->commit($order->items()->with('stockReservation')->sole()->stockReservation);
        // From before a wholesale order had to be paid to be booked (D34): written as it was then.
        Shipment::create([
            'order_id' => $order->id, 'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->value('id'),
            'warehouse_id' => $this->stock->warehouse_id, 'status' => OrderCourierStatus::Assigned, 'tracking_number' => 'OLD-1',
            'currency_code' => 'BDT', 'delivery_charge' => Money::fromDecimal('80.00', Currency::BDT),
        ]);
        $order->moveDeliveryTo(OrderDeliveryStatus::CourierAssigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);
        $order->moveCourierTo(OrderCourierStatus::Assigned, new StatusChange(reason: 'Booked by the test.'), OrderStatusChangeSource::Staff);
        $order->refresh();

        bookedCancel($order, ['parcel_cancelled' => true, 'goods_with_courier' => $withCourier])->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(CourierReturn::query()->sole()->status)->toBe($withCourier ? CourierReturnStatus::WaitingForParcel : CourierReturnStatus::Cancelled)
            ->and(bookedShelf()['banij'])->toBe($withCourier ? [48, 0, 2, 0] : [50, 0, 0, 0]);
    })->with(['still with the courier' => true, 'in the warehouse' => false]);

    it('puts units back where staff picked them from, once, whichever way they come back', function (string $then) {
        websiteTestWallet($this->account, '0.00');
        $other = wholesaleOpsWarehouse();
        $there = StockItem::create(['warehouse_id' => $other->id, 'product_id' => $this->stock->product_id]);
        app(StockLedger::class)->move($there, null, StockBucket::Available, 10, StockMovementType::Adjustment);
        $shelves = fn () => [bookedShelf()['banij'], (fn (StockItem $item) => [$item->available, $item->reserved, $item->processing, $item->sold])($there->refresh())];
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2));
        app(AllocateOrderLineSource::class)->handle($order->items()->sole(), AllocationSourceType::Warehouse, $other->public_id, $this->staff, 'Closer to the customer.');
        // The hold moved to the picked warehouse (2026-12-17, #151).
        expect($shelves())->toBe([[50, 0, 0, 0], [8, 0, 2, 0]]);

        $this->actingAs($this->staff)->post(route('admin.orders.courier-booking.store', $order->public_id))->assertSessionHasNoErrors();
        bookedCourierCancels($order);
        $return = CourierReturn::query()->sole();
        $receive = fn () => app(ReceiveCourierReturn::class)->handle($this->staff, $return, [$return->items()->sole()->public_id => ['restock' => 2]]);

        match ($then) {
            'received first' => [$receive(), bookedCancel($order)->assertSessionHasNoErrors()],
            'cancelled first' => bookedCancel($order)->assertSessionHasNoErrors(),
            'cancelled, received later' => [bookedCancel($order, ['goods_with_courier' => true])->assertSessionHasNoErrors(), $receive()],
        };

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($shelves())->toBe([[50, 0, 0, 0], [10, 0, 0, 0]])
            ->and(Wallet::query()->where('business_account_id', $this->account->id)->sole()->total->toDecimal())->toBe('1100.00');
    })->with(['received first', 'cancelled first', 'cancelled, received later']);
});
