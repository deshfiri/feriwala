<?php

use App\Domain\Inventory\Actions\ReleaseExpiredReservations;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\AdvanceOrderFulfilmentStatus;
use App\Domain\Order\Actions\CancelUnpaidOrder;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\RevisionAdjustmentKind;
use App\Domain\Order\Enums\UnpaidOrderCancellation;
use App\Domain\Order\Exceptions\AllocationRefused;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use App\Notifications\Supplier\SupplierOrderWithdrawn;
use App\Notifications\Supplier\SupplierPayableSettled;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/*
 * An order ends while a vendor has something of it (D131, amended 2026-12-29). The vendor
 * order stayed open, so the vendor could prepare goods nobody would pay for; and goods
 * already with Banij were never paid for, even where Banij approved them.
 */

const VENDOR_ORDER_CANCEL_REASON = 'The business asked us to cancel it.';

beforeEach(fn () => heldVendorWorld());

/** Staff cancel the order from its page. */
function vendorOrderCancel(Order $order): TestResponse
{
    return test()->actingAs(test()->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => VENDOR_ORDER_CANCEL_REASON]);
}

/** The vendor order checkout made for the four scarves. */
function vendorOrderForScarves(): SupplierFulfilmentCommitment
{
    return SupplierFulfilmentCommitment::query()->whereNull('order_item_allocation_id')->sole();
}

/** Staff give the ten panjabis of a paid order to the vendor, who has them ready. */
function vendorOrderGiven(): OrderItemAllocation
{
    return heldVendorPick(test()->panjabi, heldVendorOffer(test()->supplier, test()->panjabi));
}

/** @return list<string> the vendor's payments, oldest first, as "4 cancelled" */
function vendorOrderPayments(): array
{
    return SupplierPayable::query()->orderBy('id')->get()
        ->map(fn (SupplierPayable $payable): string => "{$payable->quantity} {$payable->status->value}")
        ->all();
}

describe('goods that are still with the vendor', function () {
    it('are not wanted any more once the order is cancelled, and the vendor is told', function (array $steps) {
        $order = vendorOrderPaid();
        $vendorOrder = vendorOrderForScarves();
        vendorOrderSteps($vendorOrder, $steps);
        expect(heldVendorStock())->toBe(['available' => 6, 'processing' => 4]);
        Notification::fake();

        vendorOrderCancel($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($vendorOrder->refresh()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and($vendorOrder->statusHistory->last()?->source)->toBe(SupplierStatusChangeSource::System)
            ->and(vendorOrderPayments())->toBe(['4 cancelled'])
            ->and(SupplierLedgerEntry::query()->count())->toBe(0)
            ->and(heldVendorStock())->toBe(['available' => 10]);
        Notification::assertSentToTimes($this->supplier, SupplierOrderWithdrawn::class, 1);
    })->with([
        'not answered yet' => [[]],
        'accepted' => [['confirm']],
        'being prepared' => [['confirm', 'start_preparing']],
        'ready for pickup' => [['confirm', 'mark_ready']],
    ]);

    it('are not wanted any more however else the order ends', function (Closure $end, bool $paid) {
        if ($paid) {
            $order = vendorOrderPaid();
        } else {
            wholesaleFeePlace()->assertSessionHasNoErrors();
            $order = wholesaleFeeOrder();
        }
        Notification::fake();

        $end($order);

        expect($order->refresh()->stage)->toBe(OrderStage::Cancelled)
            ->and(vendorOrderForScarves()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and(vendorOrderPayments())->toBe(['4 cancelled'])
            ->and(heldVendorStock())->toBe(['available' => 10]);
        Notification::assertSentToTimes($this->supplier, SupplierOrderWithdrawn::class, 1);
    })->with([
        'nobody paid for it in time' => [function () {
            test()->travel(3)->hours();
            app(ExpireUnpaidOrders::class)->handle();
        }, false],
        'the business cancels it before paying' => [
            fn (Order $order) => app(CancelUnpaidOrder::class)->handle($order, UnpaidOrderCancellation::ByAccount, test()->account->owner),
            false,
        ],
        'staff cancel its fulfilment' => [
            fn (Order $order) => app(AdvanceOrderFulfilmentStatus::class)->handle($order, OrderFulfillmentStatus::Cancelled, test()->staff, VENDOR_ORDER_CANCEL_REASON),
            true,
        ],
        'its delivery is cancelled' => [
            fn (Order $order) => app(AdvanceOrderDeliveryStatus::class)->handle($order, OrderDeliveryStatus::Cancelled, test()->staff, VENDOR_ORDER_CANCEL_REASON),
            true,
        ],
    ]);

    it('go with an order that is cancelled while it is on hold', function () {
        $order = heldVendorPaid();
        Notification::fake();

        vendorOrderCancel($order)->assertSessionHasNoErrors();

        expect(vendorOrderForScarves()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and(vendorOrderPayments())->toBe(['4 cancelled'])
            ->and(heldVendorStock())->toBe(['available' => 10]);
        Notification::assertSentToTimes($this->supplier, SupplierOrderWithdrawn::class, 1);
    });

    it('are still wanted when a delivery fails, as the order can be sent again', function () {
        $order = vendorOrderPaid();
        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped] as $step) {
            $order->moveDeliveryTo($step, new StatusChange(reason: 'Moved by the test.'), OrderStatusChangeSource::Staff);
        }
        Notification::fake();

        app(AdvanceOrderDeliveryStatus::class)->handle($order, OrderDeliveryStatus::FailedDelivery, $this->staff, 'Nobody was home.');

        expect(vendorOrderForScarves()->status)->toBe(FulfilmentCommitmentStatus::AwaitingConfirmation)
            ->and(vendorOrderPayments())->toBe(['4 pending']);
        Notification::assertNothingSentTo($this->supplier);
    });

    it('leaves alone what the vendor turned down itself', function () {
        $order = vendorOrderPaid();
        $vendorOrder = vendorOrderForScarves();
        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.fulfilment.advance', $vendorOrder->public_id), ['action' => 'decline', 'reason' => 'Sold out.'])
            ->assertSessionHasNoErrors();
        Notification::fake();

        vendorOrderCancel($order)->assertSessionHasNoErrors();

        expect($vendorOrder->refresh()->cancelled_reason)->toBe('Sold out.')
            ->and($vendorOrder->wasDeclined())->toBeTrue()
            ->and(heldVendorStock())->toBe(['available' => 10]);
        Notification::assertNothingSentTo($this->supplier);
    });
});

describe('what the vendor reads', function () {
    it('says that the goods are not needed, in its language, and never who ended the order or why', function (string $locale, string $reason) {
        $this->supplier->forceFill(['locale' => $locale])->save();
        $order = vendorOrderPaid();
        $vendorOrder = vendorOrderForScarves();
        vendorOrderCancel($order)->assertSessionHasNoErrors();

        $this->actingAs($this->supplier, 'supplier')->get(route('supplier.fulfilment.show', $vendorOrder->public_id))
            ->assertDontSee(VENDOR_ORDER_CANCEL_REASON)
            ->assertDontSee($this->staff->name)
            ->assertInertia(fn ($page) => $page
                ->where('commitment.status', 'cancelled')
                ->where('commitment.cancelled_reason', $reason)
                ->where('commitment.was_declined', false)
                ->where('commitment.available_actions', [])
                ->where('commitment.history.1.reason', $reason)
                ->missing('commitment.history.2'));

        $this->get(route('supplier.payables.show', SupplierPayable::query()->sole()->public_id))
            ->assertDontSee(VENDOR_ORDER_CANCEL_REASON)
            ->assertInertia(fn ($page) => $page->where('payable.status', 'cancelled')->where('payable.history.1.reason', $reason));
    })->with([
        'English' => ['en', 'Banij no longer needs these goods.'],
        'Bangla' => ['bn', 'বণিজের এই পণ্যগুলো আর প্রয়োজন নেই।'],
    ]);

    it('says nothing was done when it takes a step after the order ended', function (string $action, string $was) {
        $order = vendorOrderPaid();
        $vendorOrder = vendorOrderForScarves();
        vendorOrderSteps($vendorOrder, $was === 'open' ? [] : ['confirm']);
        vendorOrderCancel($order)->assertSessionHasNoErrors();

        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.fulfilment.advance', $vendorOrder->public_id), ['action' => $action, 'reason' => 'Sold out.'])
            ->assertSessionHasErrors(['action' => 'This order has changed since you opened it, so nothing was done.']);

        expect($vendorOrder->refresh()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and(heldVendorStock())->toBe(['available' => 10]);
    })->with([
        'accepts it' => ['confirm', 'open'],
        'makes it ready' => ['mark_ready', 'accepted'],
    ]);

    it('still says who turned it down when the vendor did', function () {
        vendorOrderPaid();
        $vendorOrder = vendorOrderForScarves();

        $this->actingAs($this->supplier, 'supplier')
            ->post(route('supplier.fulfilment.advance', $vendorOrder->public_id), ['action' => 'decline', 'reason' => 'Sold out.'])
            ->assertSessionHasNoErrors();

        $this->get(route('supplier.fulfilment.show', $vendorOrder->public_id))
            ->assertInertia(fn ($page) => $page->where('commitment.was_declined', true)->where('commitment.cancelled_reason', 'Sold out.'));
    });
});

describe('goods that are with Banij', function () {
    it('are paid for as Banij approves them, though the order was cancelled first', function (int $approved, string $amount) {
        $order = vendorOrderPaid();
        $vendorOrder = heldVendorCollected();
        Notification::fake();
        vendorOrderCancel($order)->assertSessionHasNoErrors();

        // Nothing is withdrawn: Banij has the goods, and is still to say how many it takes.
        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($vendorOrder->refresh()->status)->toBe(FulfilmentCommitmentStatus::UnderVerification)
            ->and(vendorOrderPayments())->toBe(['4 pending']);
        Notification::assertNotSentTo($this->supplier, SupplierOrderWithdrawn::class);

        heldVendorCheck($vendorOrder, $approved);

        expect($vendorOrder->refresh()->status)->toBe(FulfilmentCommitmentStatus::Completed)
            ->and(vendorOrderPayments())->toBe(['4 settled'])
            ->and(vendorFeeStatement($this->supplier))->toBe(["settlement_credit +{$amount}"])
            ->and(SupplierPurchaseInvoice::query()->sole()->total->toDecimal())->toBe($amount)
            // What it bought is Banij's to sell. The vendor's own figures say they left it.
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 100 + $approved])
            ->and(heldVendorStock())->toBe(['available' => 6, 'sold' => 4]);
        Notification::assertSentToTimes($this->supplier, SupplierPayableSettled::class, 1);
    })->with([
        'all of them' => [4, '800.00'],
        'three of the four' => [3, '600.00'],
    ]);

    it('are not paid for, nor kept, when Banij approves none of them', function () {
        $order = vendorOrderPaid();
        $vendorOrder = heldVendorCollected();
        vendorOrderCancel($order)->assertSessionHasNoErrors();

        heldVendorCheck($vendorOrder, 0);

        // The order has ended, so its line does not go back to staff for another source.
        expect($vendorOrder->refresh()->status)->toBe(FulfilmentCommitmentStatus::Rejected)
            ->and(vendorOrderPayments())->toBe(['4 cancelled'])
            ->and(SupplierLedgerEntry::query()->count())->toBe(0)
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 100])
            ->and($order->refresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::Cancelled);
    });

    it('are paid for as the order is cancelled, where Banij approved them while it was on hold', function () {
        $order = heldVendorPaid($this->panjabi);
        $vendorOrder = heldVendorCollected();
        heldVendorCheck($vendorOrder);
        expect(vendorOrderPayments())->toBe(['4 on_hold']);
        Notification::fake();

        vendorOrderCancel($order)->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($vendorOrder->refresh()->status)->toBe(FulfilmentCommitmentStatus::Completed)
            ->and(vendorOrderPayments())->toBe(['4 settled'])
            ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00'])
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 104]);
        Notification::assertSentToTimes($this->supplier, SupplierPayableSettled::class, 1);
    });

    it('take their payment off hold with the order\'s, and are paid for once Banij approves them', function () {
        $order = heldVendorPaid($this->panjabi);
        $vendorOrder = heldVendorCollected();
        expect(vendorOrderPayments())->toBe(['4 on_hold']);

        vendorOrderCancel($order)->assertSessionHasNoErrors();

        $payable = SupplierPayable::query()->sole();
        expect($payable->status)->toBe(PayableStatus::Pending)
            ->and($payable->statusHistory->last()?->reason)->toBe('Banij has the goods, so this payment is no longer on hold.');

        heldVendorCheck($vendorOrder);

        expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00']);
    });

    it('stay paid for when Banij bought them before the order was cancelled, and go into stock once', function () {
        $order = vendorOrderPaid();
        heldVendorCheck(heldVendorCollected());
        expect(heldVendorShelf($this->scarf))->toBe(['available' => 100]);

        vendorOrderCancel($order)->assertSessionHasNoErrors();

        expect(vendorOrderPayments())->toBe(['4 settled'])
            ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00'])
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 104])
            ->and(StockMovement::query()->where('source_type', 'supplier_fulfilment_commitment')->count())->toBe(1);

        // Its fulfilment ended with it, so this asks for the same again.
        app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::Cancelled, $this->staff, 'It never went out.');

        expect(heldVendorShelf($this->scarf))->toBe(['available' => 104])
            ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00']);
    });

    it('are neither paid for nor kept under the older rule, which only a delivery earns', function () {
        $order = vendorOrderPaid();
        supplierTestOldEarningRule(heldVendorLine($this->scarf));
        $vendorOrder = heldVendorCollected();

        vendorOrderCancel($order)->assertSessionHasNoErrors();
        heldVendorCheck($vendorOrder);

        expect(vendorOrderPayments())->toBe(['4 cancelled'])
            ->and(SupplierLedgerEntry::query()->count())->toBe(0)
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 100]);
    });
});

describe('a line staff gave to a vendor', function () {
    it('goes back with the order: the vendor order, its payment and the units kept for it', function () {
        $order = vendorOrderPaid();
        $given = vendorOrderGiven();
        expect(heldVendorStock($given->offer))->toBe(['reserved' => 10]);
        Notification::fake();

        vendorOrderCancel($order)->assertSessionHasNoErrors();

        expect($given->refresh()->status)->toBe(AllocationStatus::Cancelled)
            ->and($given->fulfilmentCommitment?->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and($given->payable?->status)->toBe(PayableStatus::Cancelled)
            ->and(heldVendorStock($given->offer))->toBe(['available' => 10]);
        // One for the scarves checkout gave it, one for these.
        Notification::assertSentToTimes($this->supplier, SupplierOrderWithdrawn::class, 2);
    });

    it('can be cancelled while Banij is checking its goods, which are paid for once approved', function () {
        $order = vendorOrderPaid();
        $given = vendorOrderGiven();
        $vendorOrder = heldVendorCollected($given->fulfilmentCommitment);

        vendorOrderCancel($order)->assertSessionHasNoErrors();

        // Staff still have to check them, from the order's page: the source stays on the line.
        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($vendorOrder->refresh()->status)->toBe(FulfilmentCommitmentStatus::UnderVerification)
            ->and($given->refresh()->status)->toBe(AllocationStatus::Active)
            ->and($given->payable?->status)->toBe(PayableStatus::Pending);

        heldVendorCheck($vendorOrder, 9);

        expect($given->payable?->refresh()->status)->toBe(PayableStatus::Settled)
            ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +1800.00'])
            // Its own ten units came back with the order, and nine more were bought.
            ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 109]);
    });

    it('keeps what Banij bought before the order was cancelled', function () {
        $order = vendorOrderPaid();
        $given = vendorOrderGiven();
        heldVendorCheck(heldVendorCollected($given->fulfilmentCommitment));

        vendorOrderCancel($order)->assertSessionHasNoErrors();

        expect($given->payable?->refresh()->status)->toBe(PayableStatus::Settled)
            ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +2000.00'])
            ->and(heldVendorShelf($this->panjabi))->toBe(['available' => 110]);
    });

    it('has its units kept until they are handed over, however long that takes', function () {
        vendorOrderPaid();
        $given = vendorOrderGiven();

        $this->travel(9)->days();
        app(ReleaseExpiredReservations::class)->handle();

        expect($given->reservation?->refresh()->status)->toBe(StockReservationStatus::Active)
            ->and(heldVendorStock($given->offer))->toBe(['reserved' => 10]);

        heldVendorCollected($given->fulfilmentCommitment);

        expect($given->reservation?->refresh()->status)->toBe(StockReservationStatus::Committed)
            ->and(heldVendorStock($given->offer))->toBe(['sold' => 10]);
    });

    it('lets the units go when the vendor turns it down, or staff choose another source', function (Closure $end) {
        vendorOrderPaid();
        $given = vendorOrderGiven();

        $end($given);

        expect($given->refresh()->status)->not->toBe(AllocationStatus::Active)
            ->and($given->reservation?->status)->toBe(StockReservationStatus::Released)
            ->and($given->payable?->status)->toBe(PayableStatus::Cancelled)
            ->and(heldVendorStock($given->offer))->toBe(['available' => 10]);
    })->with([
        'the vendor turns it down' => [fn (OrderItemAllocation $given) => test()->actingAs(test()->supplier, 'supplier')
            ->post(route('supplier.fulfilment.advance', $given->fulfilmentCommitment->public_id), ['action' => 'decline', 'reason' => 'Sold out.'])
            ->assertSessionHasNoErrors()],
        'staff take a warehouse instead' => [fn (OrderItemAllocation $given) => heldVendorPick(test()->panjabi, test()->warehouse, replacing: $given)],
    ]);

    it('tells the vendor when staff give the line to another source, and keeps what Banij bought', function (bool $bought) {
        vendorOrderPaid();
        $given = vendorOrderGiven();
        $vendorOrder = $given->fulfilmentCommitment;
        if ($bought) {
            heldVendorCheck(heldVendorCollected($vendorOrder));
        }
        Notification::fake();

        heldVendorPick($this->panjabi, $this->warehouse, replacing: $given);

        expect($given->refresh()->status)->not->toBe(AllocationStatus::Active)
            ->and($vendorOrder->refresh()->status)->toBe($bought ? FulfilmentCommitmentStatus::Completed : FulfilmentCommitmentStatus::Cancelled)
            ->and($given->payable?->status)->toBe($bought ? PayableStatus::Settled : PayableStatus::Cancelled)
            ->and(StockMovement::query()->where('source_type', 'supplier_fulfilment_commitment')->sum('quantity'))->toEqual($bought ? 10 : 0);
        Notification::assertSentToTimes($this->supplier, SupplierOrderWithdrawn::class, $bought ? 0 : 1);
    })->with(['before the goods came' => [false], 'after Banij bought them' => [true]]);
});

describe('a line a change to the order replaces', function () {
    it('is asked of the vendor again as it now is, and the first order is withdrawn', function () {
        $order = vendorOrderPaid();
        $first = vendorOrderForScarves();
        Notification::fake();

        $revision = wholesaleFeeChange($order, [[heldVendorLine($this->panjabi), 10], [heldVendorLine($this->scarf), 3]]);

        $second = SupplierFulfilmentCommitment::query()->whereKeyNot($first->id)->sole();
        expect($first->refresh()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and($second->status)->toBe(FulfilmentCommitmentStatus::AwaitingConfirmation)
            ->and($second->quantity)->toBe(3)
            ->and(vendorOrderPayments())->toBe(['4 cancelled', '3 pending'])
            ->and($revision->adjustments()->where('kind', RevisionAdjustmentKind::SupplierPayableCancelled->value)->count())->toBe(1)
            ->and(heldVendorStock())->toBe(['available' => 7, 'processing' => 3]);
        Notification::assertSentToTimes($this->supplier, SupplierOrderWithdrawn::class, 1);
    });

    it('is withdrawn when the change takes the product off the order', function () {
        $order = vendorOrderPaid();

        wholesaleFeeChange($order, [[heldVendorLine($this->panjabi), 10]]);

        expect(vendorOrderForScarves()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and(vendorOrderPayments())->toBe(['4 cancelled'])
            ->and(heldVendorStock())->toBe(['available' => 10]);
    });

    it('stays bought when Banij has its goods, and the new line is filled from them', function () {
        $order = vendorOrderPaid();
        heldVendorCheck(heldVendorCollected());

        $revision = wholesaleFeeChange($order, [[heldVendorLine($this->panjabi), 10], [heldVendorLine($this->scarf), 3]]);

        // Bought once: four came into Banij's stock, and three of them go out again.
        expect(vendorOrderPayments())->toBe(['4 settled'])
            ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00'])
            ->and($revision->adjustments()->where('kind', RevisionAdjustmentKind::SupplierPayableCancelled->value)->exists())->toBeFalse()
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 101, 'processing' => 3])
            ->and(heldVendorLine($this->scarf)->isSupplierBacked())->toBeFalse();
    });

    it('cannot be changed while Banij is checking its goods', function (int $scarves) {
        $order = vendorOrderPaid();
        heldVendorCollected();
        $lines = array_filter([[heldVendorLine($this->panjabi), 10], $scarves === 0 ? null : [heldVendorLine($this->scarf), $scarves]]);

        expect(fn () => wholesaleFeeChange($order, array_values($lines)))
            ->toThrow(OrderRevisionRefused::class, "Banij is checking the goods for {$this->scarf->sku} right now. It can be changed once that is done.")
            ->and(vendorOrderPayments())->toBe(['4 pending'])
            ->and($order->refresh()->revision_number)->toBe(0);
    })->with(['fewer of them' => [3], 'taken off the order' => [0]]);
});

describe('choosing a source', function () {
    it('is refused for an order that has ended', function () {
        vendorOrderCancel(vendorOrderPaid())->assertSessionHasNoErrors();

        expect(fn () => heldVendorPick($this->panjabi, $this->warehouse))
            ->toThrow(AllocationRefused::class, 'This order has ended, so its products need no source.')
            ->and(OrderItemAllocation::query()->count())->toBe(0);
    });

    it('is refused while the vendor checkout chose still has the line, or Banij is checking its goods', function (bool $collected, string $why) {
        vendorOrderPaid();
        if ($collected) {
            heldVendorCollected();
        }

        expect(fn () => heldVendorPick($this->scarf, $this->warehouse))->toThrow(AllocationRefused::class, $why)
            ->and(OrderItemAllocation::query()->count())->toBe(0)
            ->and(vendorOrderPayments())->toBe(['4 pending']);
    })->with([
        'the vendor has it' => [false, 'A vendor is to supply this product. Cancel the vendor\'s order first, then choose another source.'],
        'Banij is checking its goods' => [true, 'The vendor has handed over the goods for this product. Check them first, then choose another source.'],
    ]);

    it('goes on once staff cancel the vendor\'s order, and the vendor is told', function () {
        vendorOrderPaid();
        $vendorOrder = vendorOrderForScarves();
        Notification::fake();

        vendorPayStaffPost($vendorOrder, $this->staff, 'admin.orders.lines.fulfilment-commitments.advance', ['action' => 'cancel', 'reason' => 'We have enough of our own.'])
            ->assertSessionHasNoErrors();
        $picked = heldVendorPick($this->scarf, $this->warehouse);

        expect($vendorOrder->refresh()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and($picked->status)->toBe(AllocationStatus::Active)
            ->and(vendorOrderPayments())->toBe(['4 cancelled'])
            ->and(heldVendorStock())->toBe(['available' => 10])
            ->and(heldVendorShelf($this->scarf))->toBe(['available' => 96, 'processing' => 4]);
        Notification::assertSentToTimes($this->supplier, SupplierOrderWithdrawn::class, 1);
    });

    it('is refused in words while the goods of the source it replaces are being checked', function () {
        $order = vendorOrderPaid();
        $given = vendorOrderGiven();
        heldVendorCollected($given->fulfilmentCommitment);

        $this->actingAs($this->staff)
            ->from(route('admin.orders.show', $order->public_id))
            ->post(route('admin.orders.lines.allocation.store', [$order->public_id, heldVendorLine($this->panjabi)->public_id]), [
                'source_type' => 'warehouse', 'source_id' => $this->warehouse->public_id,
                'reason' => 'We have them ourselves.', 'replacing_allocation_id' => $given->public_id,
            ])
            ->assertSessionHasErrors(['source_id' => 'The vendor has handed over the goods for this product. Check them first, then choose another source.']);

        expect($given->refresh()->status)->toBe(AllocationStatus::Active)
            ->and($given->fulfilmentCommitment?->refresh()->status)->toBe(FulfilmentCommitmentStatus::UnderVerification);
    });

    it('is offered on the order\'s page only where one may be chosen', function () {
        $order = vendorOrderPaid();
        $page = fn () => $this->actingAs($this->staff)->get(route('admin.orders.show', $order->public_id));

        // The panjabis are Banij's own to send; the scarves are the vendor's, until its order is cancelled.
        $page()->assertInertia(fn ($page) => $page
            ->where('order.lines.0.can_allocate', true)
            ->where('order.lines.1.can_allocate', false)
            ->where('order.lines.1.vendor_commitment.status', 'awaiting_confirmation'));

        vendorPayStaffPost(vendorOrderForScarves(), $this->staff, 'admin.orders.lines.fulfilment-commitments.advance', ['action' => 'cancel', 'reason' => 'We have enough of our own.'])
            ->assertSessionHasNoErrors();
        $page()->assertInertia(fn ($page) => $page->where('order.lines.1.can_allocate', true));

        vendorOrderCancel($order->refresh())->assertSessionHasNoErrors();
        $page()->assertInertia(fn ($page) => $page->where('order.lines.0.can_allocate', false)->where('order.lines.1.can_allocate', false));
    });
});
