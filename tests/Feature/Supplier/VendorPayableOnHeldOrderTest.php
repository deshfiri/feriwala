<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Supplier\Actions\EvaluateSupplierPayableEligibility;
use App\Domain\Supplier\Actions\HoldSupplierPayable;
use App\Domain\Supplier\Actions\ReleaseSupplierPayableHold;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableChangeSource;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use App\Notifications\Supplier\SupplierPayableSettled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/*
 * A paid order whose stock was gone is put on hold, and what Banij owes its vendor with
 * it. Letting the order go on left the vendor's payment on hold for good, and took the
 * vendor's units from Banij's own warehouse, or refused to go on where Banij has none
 * (found 2026-12-28).
 */

const HELD_VENDOR_REASON = 'The order went on, so this payment is no longer on hold.';

beforeEach(fn () => heldVendorWorld());

/** Staff let the order go on, from its page. */
function heldVendorLetGo(Order $order): TestResponse
{
    return test()->actingAs(test()->staff)->post(route('admin.orders.hold.release', $order->public_id), ['reason' => 'The stock was found on the shelf.']);
}

function heldVendorLine(Product $product): OrderItem
{
    return wholesaleFeeOrder()->items()->where('product_id', $product->id)->sole();
}

/** Staff give a line of the order another source, for all of it unless said. */
function heldVendorPick(Product $product, SupplierOffer|Warehouse $source, ?int $quantity = null): OrderItemAllocation
{
    return app(AllocateOrderLineSource::class)->handle(
        heldVendorLine($product),
        $source instanceof Warehouse ? AllocationSourceType::Warehouse : AllocationSourceType::SupplierOffer,
        $source->public_id, test()->staff, 'It has them ready.', quantity: $quantity,
    );
}

/** @return array<string, int> what Banij's own warehouse holds of a product, the figures that are not zero */
function heldVendorShelf(Product $product, ?Warehouse $warehouse = null): array
{
    $stock = StockItem::query()->where('product_id', $product->id)->where('warehouse_id', ($warehouse ?? test()->warehouse)->id)->sole();

    return array_filter($stock->buckets());
}

/** @return array<string, int> what the vendor holds of its scarves, the figures that are not zero */
function heldVendorStock(?SupplierOffer $offer = null): array
{
    return array_filter(($offer ?? test()->offer)->stock->refresh()->buckets());
}

describe('the vendor\'s payment', function () {
    it('comes off hold when staff let the order go on, with the customer\'s payment noted on it', function () {
        $order = heldVendorPaid($this->panjabi);
        $payable = SupplierPayable::query()->sole();
        expect($order->status)->toBe(OrderStatus::OnHold)
            ->and($payable->status)->toBe(PayableStatus::OnHold)
            ->and($payable->payment_settled_at)->toBeNull();

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        $change = $payable->refresh()->statusHistory->last();
        $audit = AuditLog::query()->where('action', 'supplier_payable.hold_released')->sole();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($payable->status)->toBe(PayableStatus::Pending)
            ->and($payable->held_at)->toBeNull()
            ->and($payable->hold_reason)->toBeNull()
            ->and($payable->payment_settled_at?->toDateTimeString())->toBe($order->paid_at?->toDateTimeString())
            ->and($change?->previous_status)->toBe(PayableStatus::OnHold)
            ->and($change?->changed_by)->toBe($this->staff->id)
            ->and($change?->source)->toBe(PayableChangeSource::Staff)
            ->and($audit->actor_id)->toBe($this->staff->id)
            ->and($audit->auditable_id)->toBe($payable->id)
            // Its goods are not with Banij yet: nothing is paid before they are approved.
            ->and(SupplierLedgerEntry::query()->count())->toBe(0);

        // The vendor reads why, and never what staff wrote on the order.
        $this->actingAs($this->supplier, 'supplier')->get(route('supplier.payables.show', $payable->public_id))
            ->assertInertia(fn ($page) => $page
                ->where('payable.status', 'pending')
                ->where('payable.history.2.reason', HELD_VENDOR_REASON)
                ->missing('payable.history.3'));
    });

    it('is paid when Banij approves the goods afterwards, which leave the vendor\'s stock', function () {
        heldVendorLetGo(heldVendorPaid())->assertSessionHasNoErrors();

        heldVendorCheck(heldVendorCollected());

        expect(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::Settled)
            ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00'])
            ->and(heldVendorStock())->toBe(['available' => 6, 'sold' => 4]);
    });

    it('is paid as the order goes on for what Banij approved while it was on hold, once', function (int $approved, string $amount) {
        $order = heldVendorPaid($this->panjabi);
        $commitment = heldVendorCollected();
        heldVendorCheck($commitment, $approved);
        // Approved, and not paid: it waits for the order.
        expect(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::OnHold)
            ->and(SupplierLedgerEntry::query()->count())->toBe(0);
        Notification::fake();

        heldVendorLetGo($order)->assertSessionHasNoErrors();
        app(ReleaseSupplierPayableHold::class)->handle($order->refresh(), $this->staff);

        expect(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::Settled)
            ->and($commitment->refresh()->status)->toBe(FulfilmentCommitmentStatus::Completed)
            ->and(vendorFeeStatement($this->supplier))->toBe(["settlement_credit +{$amount}"])
            ->and(SupplierPurchaseInvoice::query()->sole()->total->toDecimal())->toBe($amount);
        Notification::assertSentToTimes($this->supplier, SupplierPayableSettled::class, 1);
    })->with([
        'all of them' => [4, '800.00'],
        'three of the four' => [3, '600.00'],
    ]);

    it('stays closed when Banij approved none of the goods while the order was on hold', function () {
        $order = heldVendorPaid($this->panjabi);
        heldVendorCheck(heldVendorCollected(), approved: 0);

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::Cancelled)
            ->and(SupplierLedgerEntry::query()->count())->toBe(0);
    });

    it('is earned by delivery once off hold, for one made under the older rule', function () {
        $order = heldVendorPaid($this->panjabi);
        supplierTestOldEarningRule(heldVendorLine($this->scarf));
        heldVendorLetGo($order)->assertSessionHasNoErrors();
        $payable = SupplierPayable::query()->sole();
        expect($payable->status)->toBe(PayableStatus::Pending);

        app(EvaluateSupplierPayableEligibility::class)->markDelivered($payable);

        expect($payable->refresh()->status)->toBe(PayableStatus::Eligible);
    });

    it('comes off hold with a storefront order too', function () {
        $order = Order::factory()->fromStorefront()->create(['status' => OrderStatus::Confirmed]);
        $line = $order->items()->create([
            'line_number' => 1, 'product_id' => $this->scarf->id, 'sku' => $this->scarf->sku, 'product_name' => $this->scarf->name, 'quantity' => 4,
            'currency_code' => 'BDT', 'unit_price' => platformFeeTaka('300.00'), 'line_subtotal' => platformFeeTaka('1200.00'), 'line_total' => platformFeeTaka('1200.00'),
        ]);
        $payable = app(AllocateOrderLineSource::class)->handle($line, AllocationSourceType::SupplierOffer, $this->offer->public_id, $this->staff, 'From the vendor.')->payable;
        app(HoldOrder::class)->handle($order, $this->staff, 'Waiting for its stock.');
        app(HoldSupplierPayable::class)->handle($order, 'Waiting for its stock.');

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($payable->refresh()->status)->toBe(PayableStatus::Pending);
    });

    it('ends with the order when staff cancel it instead', function () {
        $order = heldVendorPaid();

        $this->actingAs($this->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'The business asked us to cancel it.'])
            ->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::Cancelled);
    });
});

it('tells the vendor only of a payment that stands', function () {
    $order = heldVendorPaid($this->panjabi);
    heldVendorCheck(heldVendorCollected());
    Notification::fake();

    // What let the order go on fails afterwards, and takes the payment with it.
    expect(fn () => DB::transaction(function () use ($order) {
        app(ReleaseOrderHold::class)->handle($order, $this->staff);
        throw new RuntimeException('The rest of it failed.');
    }))->toThrow(RuntimeException::class);

    expect(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::OnHold)
        ->and(SupplierLedgerEntry::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

describe('the vendor\'s line', function () {
    it('is set aside at the vendor again, never from Banij\'s own stock', function (int $banijHas) {
        StockItem::query()->where('product_id', $this->scarf->id)->update(['available' => $banijHas]);
        $order = heldVendorPaid();
        expect(heldVendorStock())->toBe(['available' => 10]);

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        $line = heldVendorLine($this->scarf);
        $hold = OrderLineReservation::current($line);

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(heldVendorStock())->toBe(['available' => 6, 'processing' => 4])
            ->and(heldVendorShelf($this->scarf))->toBe(array_filter(['available' => $banijHas]))
            ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 90, 'processing' => 10])
            ->and($hold?->status)->toBe(StockReservationStatus::Committed)
            ->and($hold !== null && $line->tookReservation($hold, $order))->toBeTrue()
            ->and(OrderHoldReservation::query()->where('order_item_id', $line->id)->sole()->purpose)->toBe(OrderHoldReservation::PAYMENT_HELD);
    })->with(['Banij has some of its own' => [100], 'Banij has none' => [0]]);

    it('is not taken from Banij\'s stock for a purchase kept at Banij Warehouse either', function () {
        $this->cart->forceFill(['destination' => WholesaleDestination::Warehouse])->save();
        $order = heldVendorPaid();

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Stored)
            ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 90, 'sold' => 10])
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 100])
            ->and(heldVendorStock())->toBe(['available' => 6, 'processing' => 4]);
    });

    it('needs nothing set aside once its goods are with Banij', function () {
        $order = heldVendorPaid();
        $commitment = heldVendorCollected();
        // The vendor has sold the rest since.
        $this->offer->stock->update(['quantity' => 0]);

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($commitment->refresh()->status)->toBe(FulfilmentCommitmentStatus::UnderVerification)
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 100])
            ->and(OrderHoldReservation::query()->where('order_item_id', heldVendorLine($this->scarf)->id)->exists())->toBeFalse();

        heldVendorCheck($commitment);

        expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00']);
    });

    it('keeps the order on hold, with nothing changed, when the vendor has too few left', function () {
        $order = heldVendorPaid();
        $this->offer->stock->update(['quantity' => 3]);
        Notification::fake();
        $audited = AuditLog::query()->count();

        heldVendorLetGo($order)->assertSessionHasErrors(['reason' => __('orders.hold.stock_gone', ['sku' => $this->scarf->sku])]);

        expect($order->refresh()->status)->toBe(OrderStatus::OnHold)
            ->and($order->paid_at)->toBeNull()
            ->and(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::OnHold)
            ->and(heldVendorStock())->toBe(['available' => 3])
            ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 100])
            ->and(OrderHoldReservation::query()->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe($audited);
        Notification::assertNothingSent();
    });

    it('goes on with the warehouse staff picked when the vendor has too few left', function () {
        $order = heldVendorPaid();
        $this->offer->stock->update(['quantity' => 3]);
        $picked = heldVendorPick($this->scarf, $this->warehouse);

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($picked->refresh()->status)->toBe(AllocationStatus::Active)
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 96, 'processing' => 4])
            ->and(heldVendorStock())->toBe(['available' => 3]);
    });

    it('is Banij\'s to fill once the vendor turned the order down', function (bool $picked) {
        $other = Warehouse::create(['code' => 'CTG', 'name' => 'Chattogram']);
        StockItem::create(['warehouse_id' => $other->id, 'product_id' => $this->scarf->id, 'available' => 50]);
        $order = heldVendorPaid();
        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.fulfilment.advance', SupplierFulfilmentCommitment::query()->sole()->public_id), ['action' => 'decline', 'reason' => 'Sold out.'])
            ->assertSessionHasNoErrors();
        $allocation = $picked ? heldVendorPick($this->scarf, $other) : null;

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::Cancelled)
            ->and(heldVendorStock())->toBe(['available' => 10])
            ->and(heldVendorShelf($this->scarf))->toBe($picked ? ['available' => 100] : ['available' => 96, 'processing' => 4])
            ->and(heldVendorShelf($this->scarf, $other))->toBe($picked ? ['available' => 46, 'processing' => 4] : ['available' => 50])
            ->and($allocation?->refresh()->status)->toBe($picked ? AllocationStatus::Active : null);
    })->with(['nobody picked a source' => [false], 'staff picked another warehouse' => [true]]);
});

describe('a line staff gave a vendor while the order was on hold', function () {
    it('takes nothing from Banij\'s own stock, and goes on where Banij has none', function (int $banijHas) {
        $order = heldVendorPaid();
        $offer = heldVendorOffer($this->supplier, $this->panjabi);
        heldVendorPick($this->panjabi, $offer);
        StockItem::query()->where('product_id', $this->panjabi->id)->update(['available' => $banijHas]);

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        $payable = SupplierPayable::query()->where('supplier_offer_id', $offer->id)->sole();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(heldVendorShelf($this->panjabi))->toBe(array_filter(['available' => $banijHas]))
            ->and($payable->status)->toBe(PayableStatus::Pending)
            ->and($payable->payment_settled_at)->not->toBeNull();
    })->with(['Banij has some of its own' => [100], 'Banij has none' => [0]]);

    it('takes only the part staff picked from a warehouse beside it', function () {
        $order = heldVendorPaid();
        heldVendorPick($this->panjabi, heldVendorOffer($this->supplier, $this->panjabi), quantity: 7);
        $part = heldVendorPick($this->panjabi, $this->warehouse, quantity: 3);

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($part->refresh()->status)->toBe(AllocationStatus::Active)
            ->and($part->reservation?->status)->toBe(StockReservationStatus::Committed)
            ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 97, 'processing' => 3]);
    });

    it('is still set aside whole from Banij when the vendor has only a part of it', function () {
        $order = heldVendorPaid();
        heldVendorPick($this->panjabi, heldVendorOffer($this->supplier, $this->panjabi), quantity: 7);

        heldVendorLetGo($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 90, 'processing' => 10]);
    });
});

it('writes nothing more for an order with no vendor payment on hold', function () {
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();
    wholesaleFeeNotify($order->payment);
    $payable = SupplierPayable::query()->sole();
    $history = DB::table('supplier_payable_status_history')->count();
    expect($order->refresh()->status)->toBe(OrderStatus::Paid);

    app(HoldOrder::class)->handle($order, $this->staff, 'Waiting for the business to call back.');
    app(ReleaseOrderHold::class)->handle($order->refresh(), $this->staff);

    expect($payable->refresh()->status)->toBe(PayableStatus::Pending)
        ->and(DB::table('supplier_payable_status_history')->count())->toBe($history)
        ->and(AuditLog::query()->where('action', 'supplier_payable.hold_released')->exists())->toBeFalse();
});
