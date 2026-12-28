<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Actions\CancelSupplierPayable;
use App\Domain\Supplier\Actions\WithdrawLeftOverCommitments;
use App\Domain\Supplier\Actions\WithdrawSupplierCommitment;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Notifications\Supplier\SupplierOrderWithdrawn;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * What was left behind while an order that ended did not reach its vendor (until
 * 2026-12-29): the hourly sweep that withdraws what is still with the vendor, and
 * `php artisan vendor-orders:left-over`, which lists that and what only staff can put right.
 */

beforeEach(fn () => heldVendorWorld());

/** A paid order is cancelled the way it was until then: its vendor heard nothing of it. */
function vendorLeftOver(?Order $order = null): SupplierFulfilmentCommitment
{
    $order ??= vendorOrderPaid();

    test()->mock(WithdrawSupplierCommitment::class)->shouldReceive('handle')->andReturn(false);
    test()->actingAs(test()->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'The business asked us to cancel it.'])->assertSessionHasNoErrors();
    app()->forgetInstance(WithdrawSupplierCommitment::class);

    $vendorOrder = SupplierFulfilmentCommitment::query()->ofOrder($order)->sole();
    expect($order->refresh()->stage)->toBe(OrderStage::Cancelled)
        ->and($vendorOrder->isWithVendor())->toBeTrue();

    return $vendorOrder;
}

describe('the hourly sweep', function () {
    it('withdraws the vendor order of an order cancelled before, once, and tells the vendor', function () {
        $vendorOrder = vendorLeftOver();
        Notification::fake();

        expect(app(WithdrawLeftOverCommitments::class)->handle())->toBe(1)
            ->and(app(WithdrawLeftOverCommitments::class)->handle())->toBe(0);

        expect($vendorOrder->refresh()->status)->toBe(FulfilmentCommitmentStatus::Cancelled)
            ->and($vendorOrder->cancelled_reason)->toBe(WithdrawSupplierCommitment::REASON)
            ->and(AuditLog::query()->where('action', 'supplier_commitment.withdrawn')->sole()->actor_type)->toBe('system')
            // Its units went back when the order was cancelled, and do not go back again.
            ->and(heldVendorStock())->toBe(['available' => 10]);
        Notification::assertSentToTimes($this->supplier, SupplierOrderWithdrawn::class, 1);
    });

    it('leaves alone what is still wanted, or is with Banij', function (Closure $arrange) {
        $vendorOrder = $arrange();
        $was = $vendorOrder->status;
        Notification::fake();

        expect(app(WithdrawLeftOverCommitments::class)->handle())->toBe(0)
            ->and($vendorOrder->refresh()->status)->toBe($was);
        Notification::assertNothingSent();
    })->with([
        'an order that goes on' => [function () {
            vendorOrderPaid();

            return SupplierFulfilmentCommitment::query()->sole();
        }],
        'goods Banij is checking' => [function () {
            $order = vendorOrderPaid();
            $vendorOrder = heldVendorCollected();
            test()->actingAs(test()->staff)->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'The business asked us to cancel it.'])->assertSessionHasNoErrors();

            return $vendorOrder->refresh();
        }],
    ]);

    it('goes on with the others when one of them fails', function () {
        $first = vendorLeftOver();
        test()->cart = wholesaleFeeCart([[$this->scarf, 2]]);
        $second = vendorLeftOver(vendorOrderPaid());
        SupplierFulfilmentCommitment::updating(fn (SupplierFulfilmentCommitment $vendorOrder) => $vendorOrder->is($first) ? throw new RuntimeException('It could not be saved.') : null);

        expect(app(WithdrawLeftOverCommitments::class)->handle())->toBe(1)
            ->and($first->refresh()->isWithVendor())->toBeTrue()
            ->and($second->refresh()->status)->toBe(FulfilmentCommitmentStatus::Cancelled);
    });
});

describe('the list', function () {
    it('names each vendor order left behind and what is wrong with it, and changes nothing', function (Closure $arrange, string $wrong) {
        $vendorOrder = $arrange();
        Notification::fake();
        $written = fn () => [AuditLog::query()->count(), DB::table('supplier_fulfilment_commitment_status_history')->count(), DB::table('supplier_payable_status_history')->count()];
        $before = $written();

        expect(Artisan::call('vendor-orders:left-over'))->toBe(0);
        $output = Artisan::output();

        $row = collect(explode("\n", $output))->sole(fn (string $line) => str_contains($line, $vendorOrder->reference));
        expect($row)->toContain($this->supplier->business_name)
            ->toContain($vendorOrder->orderItem?->order->reference)
            ->toContain($wrong)
            ->and($output)->toContain('Nothing was changed.')
            ->and($written())->toBe($before);
        Notification::assertNothingSent();
    })->with([
        'nobody needs it' => [fn () => vendorLeftOver(), 'nobody needs it: the hourly sweep withdraws it'],
        'its payment was cancelled though Banij has the goods' => [function () {
            vendorOrderPaid();
            $vendorOrder = heldVendorCollected();
            app(CancelSupplierPayable::class)->cancelOne(SupplierPayable::query()->sole(), 'The order was cancelled.');

            return $vendorOrder;
        }, 'its payment was cancelled, though Banij has the goods: for staff'],
        'nothing is set aside for it' => [function () {
            vendorOrderPaid();
            $given = heldVendorPick(test()->panjabi, heldVendorOffer(test()->supplier, test()->panjabi));
            app(StockReservations::class)->release($given->reservation, 'It ran out.');

            return $given->fulfilmentCommitment;
        }, 'nothing is set aside for it at the vendor'],
        'its line comes from elsewhere too' => [function () {
            vendorOrderPaid();
            $vendorOrder = SupplierFulfilmentCommitment::query()->sole();
            vendorPayStaffPost($vendorOrder, test()->staff, 'admin.orders.lines.fulfilment-commitments.advance', ['action' => 'cancel', 'reason' => 'We have enough of our own.'])->assertSessionHasNoErrors();
            heldVendorPick(test()->scarf, test()->warehouse);
            // As it was until then: the vendor's order was still open beside the new source.
            DB::table('supplier_fulfilment_commitments')->where('id', $vendorOrder->id)
                ->update(['status' => 'awaiting_confirmation', 'cancelled_at' => null, 'cancelled_by' => null, 'cancelled_reason' => null]);

            return $vendorOrder;
        }, 'its line comes from another source as well'],
    ]);

    it('says so when nothing was left behind', function () {
        vendorOrderPaid();

        $this->artisan('vendor-orders:left-over')->expectsOutputToContain('No vendor order was left behind.')->assertSuccessful();
    });
});
