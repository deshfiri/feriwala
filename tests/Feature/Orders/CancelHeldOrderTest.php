<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Courier\Actions\RecordManualCourierStatusUpdate;
use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\AdvanceOrderFulfilmentStatus;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\WholesaleOrderTracking;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Cancelling an order that is on hold (found 2026-12-16: staff saw Cancel on a
 * held order and it always refused, so the order could only be let go on). A
 * wholesale order is refunded to the business's wallet, its stock goes back on
 * sale once, and nothing is cancelled while a courier holds its parcel.
 */

require_once __DIR__.'/WholesaleOpsFixtures.php';
require_once __DIR__.'/../Courier/ShipmentLabelFixtures.php';
require_once __DIR__.'/../Inventory/PartnerStockLotFixtures.php';

const CANCEL_HELD_REASON = 'The business asked us to cancel it.';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::preventStrayRequests();
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = websiteTestAccount(extra: [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ProductPublishLimit->value => null]);
    $this->stock = wholesaleOpsStock();
});

function cancelHeldPut(Order $order): Order
{
    app(HoldOrder::class)->handle($order, test()->staff, 'Waiting for the business to call back.');

    return $order->refresh();
}

function cancelHeldByStaff(Order $order, string $reason = CANCEL_HELD_REASON): TestResponse
{
    return test()->actingAs(test()->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => $reason]);
}

function cancelHeldWallet(): Wallet
{
    return Wallet::query()->where('business_account_id', test()->account->id)->sole();
}

/** @return array<string, int> */
function cancelHeldShelf(): array
{
    $stock = test()->stock->refresh();

    return ['available' => $stock->available, 'reserved' => $stock->reserved, 'processing' => $stock->processing, 'sold' => $stock->sold];
}

/** A paid purchase from before 2026-12-14, when every one credited the Partner's stock and was also due to ship. */
function cancelHeldLegacy(bool $free = false): Order
{
    $order = wholesaleOpsOrder(test()->account, test()->stock, 2, ['wholesale_destination' => null, ...($free ? ['wholesale_payment_model' => null] : [])]);

    // Before D34 only the delivery was paid for when it was placed, and that could be free.
    if ($free) {
        $order->payment->forceFill(['amount' => Money::fromDecimal('0.00')])->save();
    }

    $order = wholesaleOpsPayOnline($order->refresh());
    $line = $order->items()->sole();

    app(PartnerStock::class)->receive(test()->account, $line->product_id, null, 2, new MovementContext(
        reason: 'Wholesale purchase, before the store-or-deliver choice', sourceType: 'order_item', sourceId: $line->id,
        idempotencyKey: ReversePartnerPurchase::creditKey($line),
    ));

    return $order;
}

/** A customer's order on the business's own website, cash on delivery. */
function cancelHeldCustomerOrder(int $units): Order
{
    $total = (2600 * $units).'.00';
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    websiteTestFee(FeeType::WebsiteDelivery, 0);
    test()->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    $website = Website::factory()->forAccount(test()->account)->active()->create(['sms_verification_enabled' => false]);
    WebsiteProduct::create([
        'website_id' => $website->id, 'business_account_id' => test()->account->id, 'product_id' => test()->stock->product_id,
        'status' => WebsiteProductStatus::Published, 'sync_status' => WebsiteSyncStatus::Pending, 'currency_code' => 'BDT',
        'price' => Money::fromDecimal('2600.00', Currency::BDT), 'published_at' => now(),
    ]);
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    [$order] = app(PlaceWebsiteOrder::class)->handle($website, new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(), reference: 'SF-HELD-'.Str::upper(Str::random(6)), idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+8801712345678'),
        shippingAddress: $address, billingAddress: $address,
        items: [['sku' => test()->stock->product->sku, 'quantity' => $units]], claimedUnitPrices: [$money('2600.00')],
        claimedTotals: ['subtotal' => $money($total), 'discount' => $money('0.00'), 'shipping' => $money('0.00'), 'tax' => $money('0.00'), 'grand_total' => $money($total)],
        paymentMethod: 'cod',
    ));

    return $order->refresh();
}

/** Take a paid order on to packed, with a parcel staff recorded by hand. */
function cancelHeldPacked(Order $order): void
{
    shipmentLabelManual($order, cod: null);

    foreach (['start_processing', 'mark_packed'] as $step) {
        test()->actingAs(test()->staff)->post(route('admin.orders.steps.advance', [$order->public_id, $step]))->assertSessionHasNoErrors();
    }
}

describe('a paid wholesale order on hold', function () {
    it('is cancelled, refunded to the wallet and taken out of the work, once', function () {
        websiteTestWallet($this->account, '0.00');
        $order = cancelHeldPut(wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2)));

        expect($order->stage)->toBe(OrderStage::OnHold)
            ->and(cancelHeldShelf())->toBe(['available' => 48, 'reserved' => 0, 'processing' => 2, 'sold' => 0]);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.cancel', true)->where('can.cancel_refund.amount', '1100.00'));

        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        $order->refresh();
        $refund = RefundRequest::query()->where('payment_id', $order->payment_id)->sole();

        expect($order->status)->toBe(OrderStatus::Refunded)
            ->and($order->stage)->toBe(OrderStage::Cancelled)
            ->and($order->fulfillment_status)->toBe(OrderFulfillmentStatus::Cancelled)
            ->and($order->cancellation_reason)->toBe(CANCEL_HELD_REASON)
            ->and($order->payment->status)->toBe(PaymentStatus::Refunded)
            ->and($refund->status)->toBe(RefundStatus::Processed)
            ->and($refund->decided_by)->toBe($this->staff->id)
            // Paid online: withdrawable money, the delivery charge with it.
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('1100.00')
            ->and(cancelHeldWallet()->platform_credit->toDecimal())->toBe('0.00')
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0])
            ->and($order->statusHistory()->where('source', OrderStatusChangeSource::Staff->value)->pluck('new_status')->map->value->all())
            ->toBe(['refund_pending', 'refunded'])
            ->and(DB::table('audit_logs')->where('action', 'order.wholesale_cancelled_by_staff')->count())->toBe(1);

        // The button pressed twice, or two people at once: nothing more moves.
        [, $again] = app(CancelPaidWholesaleOrder::class)->handleByStaff($order, $this->staff, CANCEL_HELD_REASON);
        cancelHeldByStaff($order)->assertSessionHasErrors('reason');

        expect($again)->toBeFalse()
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('1100.00')
            ->and(RefundRequest::query()->count())->toBe(1)
            ->and(cancelHeldShelf()['available'])->toBe(50);
    });

    it('goes back to the wallet as the money it was paid with', function () {
        // ৳600 that can only be spent here, then ৳900 that can be withdrawn.
        $wallet = websiteTestWallet($this->account, '600.00');
        app(WalletService::class)->credit($wallet, LedgerTransactionType::SalesCredit, Money::fromDecimal('900.00'), new PostingContext(source: 'test', description: 'Sales'));
        $order = cancelHeldPut(wholesaleOpsPayFromWallet(wholesaleOpsOrder($this->account, $this->stock, 2)));

        expect(cancelHeldWallet()->total->toDecimal())->toBe('400.00');

        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        expect(cancelHeldWallet()->total->toDecimal())->toBe('1500.00')
            ->and(cancelHeldWallet()->platform_credit->toDecimal())->toBe('600.00')
            ->and($order->refresh()->status)->toBe(OrderStatus::Refunded);
    });

    it('refunds one the payment itself put on hold, because its stock was gone', function () {
        $order = wholesaleOpsOrder($this->account, $this->stock, 2);
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Released by hand');
        $order = wholesaleOpsPayOnline($order);

        expect($order->status)->toBe(OrderStatus::OnHold)->and($order->paid_at)->toBeNull();

        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            // An account with no wallet yet is given one to be refunded into.
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('1100.00')
            // Nothing was held, so nothing more comes back.
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0]);
    });

    it('gives back only what earlier refunds left, and waits for one still being decided', function () {
        websiteTestWallet($this->account, '0.00');
        $order = cancelHeldPut(wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2)));
        $refund = fn (RefundStatus $status, string $amount) => RefundRequest::query()->create([
            'payment_id' => $order->payment_id, 'business_account_id' => $this->account->id, 'allocation_type' => 'wholesale_goods',
            'amount' => Money::fromDecimal($amount), 'currency_code' => 'BDT', 'refundability' => Refundability::Always,
            'status' => $status, 'reason' => 'One unit arrived damaged.',
        ]);

        $open = $refund(RefundStatus::Requested, '300.00');
        cancelHeldByStaff($order)->assertSessionHasErrors(['reason' => __('orders.wholesale_cancel.refund_open')]);
        expect($order->refresh()->stage)->toBe(OrderStage::OnHold)->and(cancelHeldShelf()['processing'])->toBe(2);

        $open->forceFill(['status' => RefundStatus::Processed, 'processed_at' => now()])->save();
        $order->payment->transitionTo(PaymentStatus::PartiallyRefunded)->save();

        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        expect(cancelHeldWallet()->total->toDecimal())->toBe('800.00')
            ->and($order->refresh()->payment->status)->toBe(PaymentStatus::Refunded);
    });

    it('waits for a refund that is approved or was turned down, and closes once all of it went back', function (RefundStatus $unfinished) {
        websiteTestWallet($this->account, '0.00');
        $order = cancelHeldPut(wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2)));
        $refund = RefundRequest::query()->create([
            'payment_id' => $order->payment_id, 'business_account_id' => $this->account->id, 'allocation_type' => 'wholesale_goods',
            'amount' => Money::fromDecimal('1100.00'), 'currency_code' => 'BDT', 'refundability' => Refundability::Always,
            'status' => $unfinished, 'reason' => 'The business no longer wants it.',
        ]);

        cancelHeldByStaff($order)->assertSessionHasErrors(['reason' => __('orders.wholesale_cancel.refund_open')]);
        expect($order->refresh()->stage)->toBe(OrderStage::OnHold)->and(cancelHeldShelf()['processing'])->toBe(2);

        $refund->forceFill(['status' => RefundStatus::Processed, 'processed_at' => now()])->save();
        $order->payment->transitionTo(PaymentStatus::Refunded)->save();

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.cancel', true)->where('can.cancel_refund', null)->where('can.cancel_without_refund', true));
        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        // Given back once, where it already was: the wallet gets nothing more.
        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('0.00')
            ->and(RefundRequest::query()->count())->toBe(1)
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0]);
    })->with(['approved, not sent' => RefundStatus::Approved, 'turned down by the gateway' => RefundStatus::Failed]);

    it('is closed with no refund when it came to nothing, as an order from before D34 could', function () {
        websiteTestWallet($this->account, '0.00');
        // Only the delivery was paid for when it was placed, and that was free.
        $order = wholesaleOpsOrder($this->account, $this->stock, 1, ['wholesale_payment_model' => null]);
        $order->payment->forceFill(['amount' => Money::fromDecimal('0.00')])->save();
        $order = wholesaleOpsPayOnline($order->refresh());
        cancelHeldPacked($order);
        app(RecordManualCourierStatusUpdate::class)->handle($order->shipments()->sole(), OrderCourierStatus::Cancelled, $this->staff, 'Cancelled with the courier.');

        // As ORD-261026-7E25NJVW stood: it reads Cancelled, is still Paid, and its unit is tied up.
        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($order->stage)->toBe(OrderStage::Cancelled)
            ->and(cancelHeldShelf()['processing'])->toBe(1)
            ->and(Artisan::call('orders:held'))->toBe(0)
            ->and(Artisan::output())->toContain($order->reference)->toContain('nothing paid')->toContain('can be cancelled');

        $this->artisan('orders:held', ['--apply' => true, '--order' => [$order->reference], '--reason' => CANCEL_HELD_REASON])->assertSuccessful();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->cancelled_at)->not->toBeNull()
            ->and($order->cancellation_reason)->toBe(CANCEL_HELD_REASON)
            // Ended: not left reading as on hold, nor as holding stock for the business.
            ->and($order->hold_reason)->toBeNull()
            ->and(app(WholesaleOrderTracking::class)->detail($order)['stock']['state'])->toBe('released')
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0])
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('0.00')
            ->and(RefundRequest::query()->count())->toBe(0);

        // No longer stuck, and a second run moves nothing.
        Artisan::call('orders:held');
        expect(Artisan::output())->not->toContain($order->reference);
        $this->artisan('orders:held', ['--apply' => true, '--order' => [$order->reference], '--reason' => CANCEL_HELD_REASON])->assertFailed();
        expect(cancelHeldShelf()['available'])->toBe(50);
    });

    it('is closed when it is from before the Partner\'s stock kept lots and its units are still on the shelf', function () {
        websiteTestWallet($this->account, '0.00');
        $order = cancelHeldLegacy(free: true);
        cancelHeldPacked($order);
        app(RecordManualCourierStatusUpdate::class)->handle($order->shipments()->sole(), OrderCourierStatus::Cancelled, $this->staff, 'Cancelled with the courier.');
        partnerStockFromBeforeLots();

        // As ORD-261026-7E25NJVW stood on 2026-12-17: its unit was free, and the report said a customer had it.
        Artisan::call('orders:held');
        expect(Artisan::output())->toContain($order->reference)->toContain('nothing paid')->toContain('can be cancelled');

        $this->artisan('orders:held', ['--apply' => true, '--order' => [$order->reference], '--reason' => CANCEL_HELD_REASON])->assertSuccessful();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0])
            ->and(PartnerStockItem::query()->sole()->available)->toBe(0)
            ->and((int) PartnerStockCostLot::query()->sum('remaining_quantity'))->toBe(0)
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('0.00')
            ->and(RefundRequest::query()->count())->toBe(0);
    });

    it('says what can be shown, not that customers have them, when units from before lots are gone', function () {
        $order = cancelHeldPut(cancelHeldLegacy());
        app(StockReservations::class)->reserveFromPartner($this->account, $this->stock->product, null, 1, ReservationKind::CashOnDelivery, 'HELD-BEFORE-LOTS');
        partnerStockFromBeforeLots();

        cancelHeldByStaff($order)->assertSessionHasErrors(['reason' => __('orders.wholesale_cancel.stock_in_use_unproven', ['unused' => 1, 'bought' => 2]).' '.__('orders.wholesale_cancel.stock_in_use_keep')]);
        expect($order->refresh()->stage)->toBe(OrderStage::OnHold);
    });

    it('ends Cancelled, not Refunded, when it was kept at the warehouse and nobody had paid for it', function () {
        $order = cancelHeldPut(cancelHeldLegacy(free: true));
        $this->actingAs($this->staff)->post(route('admin.orders.keep-warehoused', $order->public_id), ['reason' => null])->assertSessionHasNoErrors();
        expect($order->refresh()->status)->toBe(OrderStatus::Stored);

        cancelHeldByStaff($order->refresh())->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(RefundRequest::query()->count())->toBe(0)
            // Back on Banij's shelf, and no longer the business's.
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0])
            ->and(PartnerStockItem::query()->sole()->available)->toBe(0);
    });

    it('is refused while a courier holds its parcel, and cancelled once the parcel is', function () {
        websiteTestWallet($this->account, '0.00');
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2));
        cancelHeldPacked($order);
        cancelHeldPut($order->refresh());

        // First the parcel, then the order (D77): asked beside the parcel itself.
        cancelHeldByStaff($order)->assertSessionHasErrors(['parcel_cancelled' => __('courier.parcel.cancel_first_by_hand')]);
        expect(cancelHeldWallet()->total->toDecimal())->toBe('0.00')->and(cancelHeldShelf()['processing'])->toBe(2);

        app(RecordManualCourierStatusUpdate::class)->handle($order->shipments()->sole(), OrderCourierStatus::Cancelled, $this->staff, 'Cancelled with the courier.');

        // Its parcel cancelled, the order reads Cancelled, yet its money is still here.
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.cancel', true));
        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($order->fulfillment_status)->toBe(OrderFulfillmentStatus::Cancelled)
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('1100.00')
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0]);
    });

    it('is refused once it has left the warehouse', function () {
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2));
        cancelHeldPacked($order);
        $this->post(route('admin.orders.steps.advance', [$order->public_id, 'dispatch']))->assertSessionHasNoErrors();

        expect(fn () => app(CancelPaidWholesaleOrder::class)->handleByStaff($order->refresh(), $this->staff, CANCEL_HELD_REASON))
            ->toThrow(OrderRefused::class, __('orders.wholesale_cancel.already_left'))
            ->and($order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Shipped);
    });

    it('is still only Banij\'s to cancel: the business is sent to support', function () {
        $order = cancelHeldPut(wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2)));

        $this->actingAs($this->account->owner)
            ->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Changed our mind.'])
            ->assertSessionHasErrors();

        expect($order->refresh()->stage)->toBe(OrderStage::OnHold);
    });

    it('takes back a purchase from before the store-or-deliver choice from the Partner\'s stock, unless it was used', function () {
        websiteTestWallet($this->account, '0.00');
        $order = cancelHeldPut(cancelHeldLegacy());
        $sold = app(StockReservations::class)->reserveFromPartner($this->account, $this->stock->product, null, 1, ReservationKind::CashOnDelivery, 'HELD-BY-A-CUSTOMER');

        // How many, and what to do instead: it can be ended as the business's own stock.
        cancelHeldByStaff($order)->assertSessionHasErrors(['reason' => __('orders.wholesale_cancel.stock_in_use_staff', ['used' => 1, 'bought' => 2]).' '.__('orders.wholesale_cancel.stock_in_use_keep')]);
        expect(cancelHeldWallet()->total->toDecimal())->toBe('0.00')->and($order->refresh()->stage)->toBe(OrderStage::OnHold);

        app(StockReservations::class)->release($sold, 'The customer cancelled.');
        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        expect(PartnerStockItem::query()->sole()->available)->toBe(0)
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('1100.00')
            ->and(cancelHeldShelf()['available'])->toBe(50);
    });
});

describe('a paid purchase held before anybody worked on it', function () {
    it('is released back to where it was, and can then be worked on', function () {
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2));
        expect($order->fulfillment_status)->toBe(OrderFulfillmentStatus::PendingReview);
        $stage = $order->stage;

        cancelHeldPut($order);
        $this->actingAs($this->staff)->post(route('admin.orders.hold.release', $order->public_id))->assertSessionHasNoErrors()->assertRedirect();

        expect($order->refresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::PendingReview)
            ->and($order->stage)->toBe($stage)
            ->and($order->held_at)->toBeNull()
            ->and($order->hold_resume)->toBeNull();

        app(AdvanceOrderFulfilmentStatus::class)->handle($order, OrderFulfillmentStatus::SourceAllocationPending, $this->staff);
        expect($order->refresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::SourceAllocationPending);
    });

    it('can be held and released at every step it can be held at', function (OrderFulfillmentStatus $step) {
        expect($step->transitionsTo())->toContain(OrderFulfillmentStatus::OnHold)
            ->and(OrderFulfillmentStatus::OnHold->transitionsTo())->toContain($step);
    })->with(fn () => array_filter(OrderFulfillmentStatus::cases(), fn (OrderFulfillmentStatus $step) => in_array(OrderFulfillmentStatus::OnHold, $step->transitionsTo(), true)));

    it('from before the store-or-deliver choice is ended as Warehoused by staff, with nothing shipped or refunded', function () {
        websiteTestWallet($this->account, '0.00');
        $order = cancelHeldPut(cancelHeldLegacy());
        app(StockReservations::class)->reserveFromPartner($this->account, $this->stock->product, null, 1, ReservationKind::CashOnDelivery, 'HELD-BY-A-CUSTOMER');

        $this->actingAs($this->staff)->getJson(route('admin.orders.quick-view', $order->public_id))
            ->assertJsonPath('order_actions.keep', route('admin.orders.keep-warehoused', $order->public_id));

        $this->post(route('admin.orders.keep-warehoused', $order->public_id), ['reason' => null])->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', __('orders.keep_warehoused.done', ['reference' => $order->reference]));

        $order->refresh();

        expect($order->status)->toBe(OrderStatus::Stored)
            ->and($order->stage)->toBe(OrderStage::Stored)
            ->and($order->held_at)->toBeNull()
            ->and($order->hold_reason)->toBeNull()
            ->and($order->payment->status)->toBe(PaymentStatus::Paid)
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('0.00')
            // The business keeps its units; Banij's own are recorded as sold to it.
            ->and(PartnerStockItem::query()->sole()->available)->toBe(1)
            ->and(cancelHeldShelf())->toBe(['available' => 48, 'reserved' => 0, 'processing' => 0, 'sold' => 2])
            ->and($order->statusHistory()->reorder()->latest('id')->first()->changed_by)->toBe($this->staff->id);

        // Once: it is no longer offered, and a repeat changes nothing.
        $this->getJson(route('admin.orders.quick-view', $order->public_id))->assertJsonPath('order_actions.keep', null);
        $this->post(route('admin.orders.keep-warehoused', $order->public_id))->assertSessionHasNoErrors();
        expect(cancelHeldShelf()['sold'])->toBe(2);
    });

    it('is not ended that way when it was placed with the choice, nor by those who may not move orders', function () {
        $order = cancelHeldPut(wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2)));

        $this->actingAs($this->staff)->getJson(route('admin.orders.quick-view', $order->public_id))->assertJsonPath('order_actions.keep', null);
        $this->post(route('admin.orders.keep-warehoused', $order->public_id))->assertSessionHasErrors(['reason' => __('orders.keep_warehoused.refused')]);
        expect($order->refresh()->stage)->toBe(OrderStage::OnHold);

        $this->actingAs($this->account->owner)->post(route('admin.orders.keep-warehoused', $order->public_id));
        expect($order->refresh()->stage)->toBe(OrderStage::OnHold);
    });

    it('names the customer orders its units are in when it cannot be cancelled', function () {
        $order = cancelHeldPut(cancelHeldLegacy());
        $customers = cancelHeldCustomerOrder(1);
        expect($customers->items()->sole()->stockReservation->isPartnerSourced())->toBeTrue();

        expect(app(CancelPaidWholesaleOrder::class)->blockerForStaff($order))
            ->toContain($customers->reference)->toContain('1 of its 2 units')
            // Every word filled in, in both languages.
            ->not->toMatch('/:[a-z]+/');
    });
});

describe('a paid wholesale order being worked on', function () {
    it('is cancelled by staff until it leaves, where Cancel used to show and refuse', function () {
        websiteTestWallet($this->account, '0.00');
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2));
        $work = app(AdvanceOrderFulfilmentStatus::class);
        foreach ([OrderFulfillmentStatus::SourceAllocationPending, OrderFulfillmentStatus::Processing, OrderFulfillmentStatus::Picking] as $status) {
            $work->handle($order->refresh(), $status, $this->staff);
        }

        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($order->fulfillment_status)->toBe(OrderFulfillmentStatus::Cancelled)
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('1100.00');
    });
});

describe('an unpaid order on hold', function () {
    it('is cancelled with its stock given back and nothing refunded', function () {
        $order = cancelHeldPut(wholesaleOpsOrder($this->account, $this->stock, 2));

        expect($order->status)->toBe(OrderStatus::PaymentPending)->and($order->stage)->toBe(OrderStage::OnHold);

        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment->status)->toBe(PaymentStatus::Cancelled)
            ->and(WalletTransaction::query()->count())->toBe(0)
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0]);
    });

    it('is cancelled when the order\'s own status is what was held', function () {
        // An older hold, whose payment closed while it waited.
        $order = wholesaleOpsOrder($this->account, $this->stock, 2);
        $order->payment->transitionTo(PaymentStatus::Cancelled)->save();
        $order->forceFill(['status' => OrderStatus::OnHold, 'held_at' => now()->subMonths(3), 'hold_reason' => 'Held in an earlier version.'])->save();

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.cancel', true)->where('can.cancel_refund', null));
        cancelHeldByStaff($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(cancelHeldShelf()['available'])->toBe(50);
    });
});

describe('a storefront order on hold', function () {
    beforeEach(function () {
        $this->order = cancelHeldPut(cancelHeldCustomerOrder(2));
    });

    it('is cancelled by staff from the order page, and its units go back on sale', function () {
        expect($this->order->status)->toBe(OrderStatus::OnHold)
            ->and(cancelHeldShelf()['available'])->toBe(48);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $this->order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('store_order.can.cancel', true));
        $this->post(route('admin.store-orders.cancel', $this->order->public_id), ['reason' => CANCEL_HELD_REASON])->assertSessionHasNoErrors();

        expect($this->order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0]);
    });

    it('goes back to being held, with its units set aside again, when the cancellation is taken back', function () {
        $before = cancelHeldShelf();
        app(CancelStoreOrder::class)->handle($this->order, $this->staff, CANCEL_HELD_REASON);

        app(ReinstateCancelledOrder::class)->handle($this->order->refresh(), $this->staff, 'Cancelled by mistake.');

        expect($this->order->refresh()->status)->toBe(OrderStatus::OnHold)
            ->and(cancelHeldShelf())->toBe($before);

        // And cancelled again: back on sale once more, never twice.
        app(CancelStoreOrder::class)->handle($this->order, $this->staff, CANCEL_HELD_REASON);

        expect(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0]);
    });

    it('puts Banij\'s own units back on sale when a confirmed order is cancelled, held or not', function () {
        app(ReleaseOrderHold::class)->handle($this->order, $this->staff);

        // Confirmed: its two units had moved into processing.
        expect($this->order->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and(cancelHeldShelf())->toBe(['available' => 48, 'reserved' => 0, 'processing' => 2, 'sold' => 0]);

        app(CancelStoreOrder::class)->handle($this->order, $this->staff, CANCEL_HELD_REASON);

        expect(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0]);
    });

    it('is not the Partner\'s or the customer\'s to cancel while it is held', function () {
        expect(fn () => app(CancelStoreOrder::class)->handle($this->order, $this->account->owner, CANCEL_HELD_REASON, asPartner: true, source: OrderStatusChangeSource::Account))
            ->toThrow(StoreOrderRefused::class)
            ->and(fn () => app(CancelStoreOrder::class)->byStorefront($this->order))->toThrow(StoreOrderRefused::class)
            ->and($this->order->refresh()->status)->toBe(OrderStatus::OnHold);
    });
});

describe('php artisan orders:held', function () {
    beforeEach(function () {
        websiteTestWallet($this->account, '0.00');
        $this->paid = cancelHeldPut(wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 2)));
        $this->unpaid = cancelHeldPut(wholesaleOpsOrder($this->account, $this->stock, 3));
    });

    it('lists what is stuck and what cancelling would do, and changes nothing', function () {
        // On hold with its parcel still at the courier.
        $booked = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 1));
        shipmentLabelManual($booked, cod: null);
        cancelHeldPut($booked->refresh());
        // Going on as usual: not listed.
        $moving = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 1));
        $shelf = cancelHeldShelf();

        expect(Artisan::call('orders:held'))->toBe(0);
        $output = Artisan::output();
        $row = fn (Order $order) => collect(explode("\n", $output))->first(fn (string $line) => str_contains($line, $order->reference)) ?? '';

        expect($row($this->paid))->toContain('1100.00 to wallet')->toContain('can be cancelled')
            ->and($row($this->unpaid))->toContain('nothing paid')->toContain('can be cancelled')
            ->and($row($booked))->toContain('A courier still holds')
            ->and($output)->not->toContain($moving->reference)
            ->and($output)->toContain('3 order(s) on hold, 2 can be cancelled. Nothing was changed.')
            ->and(cancelHeldShelf())->toBe($shelf)
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('0.00')
            ->and($this->paid->refresh()->stage)->toBe(OrderStage::OnHold);
    });

    it('cancels only the orders named, with a reason, and a second run moves nothing', function () {
        $this->artisan('orders:held', ['--apply' => true, '--reason' => CANCEL_HELD_REASON])->assertFailed();
        $this->artisan('orders:held', ['--apply' => true, '--order' => [$this->paid->reference], '--reason' => 'short'])->assertFailed();
        $this->artisan('orders:held', ['--apply' => true, '--order' => [$this->paid->reference], '--reason' => CANCEL_HELD_REASON, '--as' => 'nobody@example.test'])->assertFailed();
        $this->artisan('orders:held', ['--apply' => true, '--order' => [$this->paid->reference], '--reason' => CANCEL_HELD_REASON, '--as' => $this->account->owner->email])->assertFailed();
        expect($this->paid->refresh()->stage)->toBe(OrderStage::OnHold);

        $this->artisan('orders:held', ['--apply' => true, '--order' => [$this->paid->reference], '--reason' => CANCEL_HELD_REASON, '--as' => $this->staff->email])->assertSuccessful();

        expect($this->paid->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('1100.00')
            // Not named, so not touched.
            ->and($this->unpaid->refresh()->stage)->toBe(OrderStage::OnHold);

        // Again, with the other one: the first is left as it is, the second is cancelled.
        $this->artisan('orders:held', ['--apply' => true, '--order' => [$this->paid->reference, $this->unpaid->reference], '--reason' => CANCEL_HELD_REASON])->assertFailed();

        expect($this->unpaid->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('1100.00')
            ->and(cancelHeldShelf())->toBe(['available' => 50, 'reserved' => 0, 'processing' => 0, 'sold' => 0])
            // Every run that got as far as an order is on record, the refused one too.
            ->and(DB::table('audit_logs')->where('action', 'order.held_repair_run')->count())->toBe(3);
    });

    it('leaves an order that fails half way exactly as it was, and goes on with the rest', function () {
        // The refund fails after the stock and the wallet have already moved.
        $this->mock(ProcessRefund::class)->shouldReceive('apply')->once()->andThrow(new RuntimeException('The refund could not be recorded.'));

        $this->artisan('orders:held', ['--apply' => true, '--order' => [$this->paid->reference, $this->unpaid->reference], '--reason' => CANCEL_HELD_REASON])
            ->expectsOutputToContain('1 cancelled, 1 left as they were.')
            ->assertFailed();

        expect($this->paid->refresh()->stage)->toBe(OrderStage::OnHold)
            ->and($this->paid->cancelled_at)->toBeNull()
            ->and(cancelHeldWallet()->total->toDecimal())->toBe('0.00')
            ->and(RefundRequest::query()->count())->toBe(0)
            ->and($this->unpaid->refresh()->status)->toBe(OrderStatus::Cancelled)
            // The failed one still holds its two units; the other's three are back.
            ->and(cancelHeldShelf())->toBe(['available' => 48, 'reserved' => 0, 'processing' => 2, 'sold' => 0]);
    });
});
