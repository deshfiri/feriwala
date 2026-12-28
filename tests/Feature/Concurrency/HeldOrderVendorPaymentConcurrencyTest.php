<?php

use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Actions\AdvanceSupplierFulfilmentCommitment;
use App\Domain\Supplier\Actions\RecordSupplierGoodsReceipt;
use App\Domain\Supplier\Actions\ReleaseSupplierCommitment;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
 * Staff let an order on hold go on, or cancel an order, at the very moment something happens
 * to its vendor's goods, for real: forked workers on a connection whose writes commit.
 * Whoever gets there first, the vendor is paid once or not at all, and never left with
 * goods nobody needs.
 */

beforeEach(function () {
    config()->set('database.connections.held_vendor_race', config('database.connections.pgsql'));
    config()->set('database.default', 'held_vendor_race');
    heldVendorWorld();
});

/** @param  list<Closure(): mixed>  $workers */
function heldVendorRace(array $workers): void
{
    DB::purge('held_vendor_race');

    // A forked worker must not share the parent's Redis sockets (lock replies).
    foreach (array_keys(array_diff_key((array) config('database.redis'), array_flip(['client', 'options', 'clusters']))) as $connection) {
        Redis::purge((string) $connection);
    }

    $startAt = microtime(true) + 0.3;
    $pids = [];

    foreach ($workers as $work) {
        $pid = pcntl_fork();
        expect($pid)->not->toBe(-1);

        if ($pid === 0) {
            usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));

            try {
                $work();
            } catch (Throwable) {
                // Losing a race is an expected outcome; the database says what happened.
            }

            posix_kill(posix_getpid(), SIGKILL);
        }

        $pids[] = $pid;
    }

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
}

it('pays the vendor once when the goods are approved as the order is let go on', function () {
    $orderId = heldVendorPaid($this->panjabi)->id;
    $vendorOrderId = heldVendorCollected()->id;
    $staffId = $this->staff->id;
    $letGo = fn () => app(ReleaseOrderHold::class)->handle(Order::query()->findOrFail($orderId), User::query()->findOrFail($staffId));
    $approve = fn () => app(RecordSupplierGoodsReceipt::class)->handle(SupplierFulfilmentCommitment::query()->findOrFail($vendorOrderId), User::query()->findOrFail($staffId), 4, 4, 'good');

    heldVendorRace([$letGo, $approve, $letGo, $approve]);

    expect(Order::query()->findOrFail($orderId)->status)->toBe(OrderStatus::Paid)
        ->and(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::Settled)
        ->and(SupplierFulfilmentCommitment::query()->findOrFail($vendorOrderId)->status)->toBe(FulfilmentCommitmentStatus::Completed)
        ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00'])
        ->and(SupplierPurchaseInvoice::query()->count())->toBe(1);
});

it('lets the order go on and the vendor turn it down at the same moment, without either failing', function () {
    $orderId = heldVendorPaid()->id;
    $vendorOrderId = SupplierFulfilmentCommitment::query()->sole()->id;
    $staffId = $this->staff->id;

    heldVendorRace([
        fn () => app(ReleaseOrderHold::class)->handle(Order::query()->findOrFail($orderId), User::query()->findOrFail($staffId)),
        fn () => app(ReleaseSupplierCommitment::class)->handle(SupplierFulfilmentCommitment::query()->findOrFail($vendorOrderId), 'Sold out.', null, SupplierStatusChangeSource::Supplier),
    ]);

    expect(Order::query()->findOrFail($orderId)->status)->toBe(OrderStatus::Paid)
        ->and(SupplierFulfilmentCommitment::query()->findOrFail($vendorOrderId)->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
        ->and(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::Cancelled)
        // Whatever was set aside there again went back to it.
        ->and(array_filter($this->offer->stock->refresh()->buckets()))->toBe(['available' => 10]);
});

it('never leaves the vendor with an order it accepted as it was cancelled', function () {
    $orderId = vendorOrderPaid()->id;
    $vendorOrderId = SupplierFulfilmentCommitment::query()->sole()->id;
    $staffId = $this->staff->id;
    $accept = fn () => app(AdvanceSupplierFulfilmentCommitment::class)->confirm(SupplierFulfilmentCommitment::query()->findOrFail($vendorOrderId), null, SupplierStatusChangeSource::Supplier);
    $cancel = fn () => app(CancelPaidWholesaleOrder::class)->handleByStaff(Order::query()->findOrFail($orderId), User::query()->findOrFail($staffId), 'The business asked us to cancel it.');

    heldVendorRace([$accept, $cancel, $accept, $cancel]);

    expect(Order::query()->findOrFail($orderId)->status)->toBe(OrderStatus::Refunded)
        ->and(SupplierFulfilmentCommitment::query()->findOrFail($vendorOrderId)->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
        ->and(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::Cancelled)
        ->and(heldVendorStock())->toBe(['available' => 10]);
});

it('pays for the goods once, and keeps them once, when Banij approves them as the order is cancelled', function () {
    $orderId = vendorOrderPaid()->id;
    $vendorOrderId = heldVendorCollected()->id;
    $staffId = $this->staff->id;
    $approve = fn () => app(RecordSupplierGoodsReceipt::class)->handle(SupplierFulfilmentCommitment::query()->findOrFail($vendorOrderId), User::query()->findOrFail($staffId), 4, 4, 'good');
    $cancel = fn () => app(CancelPaidWholesaleOrder::class)->handleByStaff(Order::query()->findOrFail($orderId), User::query()->findOrFail($staffId), 'The business asked us to cancel it.');

    heldVendorRace([$approve, $cancel, $approve, $cancel]);

    expect(Order::query()->findOrFail($orderId)->status)->toBe(OrderStatus::Refunded)
        ->and(SupplierPayable::query()->sole()->status)->toBe(PayableStatus::Settled)
        ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00'])
        ->and(SupplierPurchaseInvoice::query()->count())->toBe(1)
        ->and(heldVendorShelf($this->scarf))->toBe(['available' => 104]);
});
