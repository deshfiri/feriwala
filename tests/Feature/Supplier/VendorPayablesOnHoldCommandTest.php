<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Actions\ReleaseSupplierPayableHold;
use App\Domain\Supplier\Enums\PayableChangeSource;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Notifications\Supplier\SupplierPayableSettled;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * `php artisan vendor-payables:on-hold`: a vendor's payment stayed on hold when staff let
 * its order go on, until that was put right (2026-12-28). What it lists of those left
 * behind, and what it does about them when told to.
 */

beforeEach(fn () => heldVendorWorld());

/** Staff let the order go on the way Banij did it then: the vendor's payment stays on hold. */
function vendorOnHoldLeft(Order $order): SupplierPayable
{
    test()->mock(ReleaseSupplierPayableHold::class)->shouldReceive('handle')->andReturn(0);
    app(ReleaseOrderHold::class)->handle($order, test()->staff);
    app()->forgetInstance(ReleaseSupplierPayableHold::class);

    return SupplierPayable::query()->where('order_id', $order->id)->sole();
}

/** One left behind though Banij approved three of the four scarves: ৳600, less 1.5%. */
function vendorOnHoldApproved(): SupplierPayable
{
    $order = heldVendorPaid(test()->panjabi);
    heldVendorCheck(heldVendorCollected(), approved: 3);
    vendorFeeRate('1.5');

    return vendorOnHoldLeft($order);
}

it('lists what a vendor would be paid for approved goods, and changes nothing', function () {
    $payable = vendorOnHoldApproved();
    Notification::fake();
    $written = fn () => [
        AuditLog::query()->count(),
        SupplierLedgerEntry::query()->count(),
        DB::table('supplier_payable_status_history')->count(),
        DB::scalar('select last_value from supplier_purchase_invoice_numbers'),
    ];
    $before = $written();

    expect(Artisan::call('vendor-payables:on-hold'))->toBe(0);
    $output = Artisan::output();
    $row = collect(explode("\n", $output))->sole(fn (string $line) => str_contains($line, $payable->reference));

    expect(array_values(array_filter(array_map(trim(...), explode('|', $row)))))->toBe([
        $payable->reference, $this->supplier->business_name, $payable->order?->reference, $payable->held_at?->toDateString(),
        '4 x 200.00', 'Banij approved 3 of 4', 'paid 591.00',
    ])
        ->and($output)->toContain('1 of 1 would come off hold, 1 of them paid, 591.00 in all. Nothing was changed')
        ->and($payable->refresh()->status)->toBe(PayableStatus::OnHold)
        ->and($written())->toBe($before);
    Notification::assertNothingSent();
});

it('pays just that when told to, once', function () {
    $payable = vendorOnHoldApproved();
    Notification::fake();

    $this->artisan('vendor-payables:on-hold --apply')
        ->expectsOutputToContain('paid 591.00')
        ->expectsOutputToContain('1 of 1 came off hold, 1 of them paid, 591.00 in all.')
        ->assertSuccessful();
    $this->artisan('vendor-payables:on-hold --apply')->expectsOutputToContain('No vendor payment is on hold.')->assertSuccessful();

    expect($payable->refresh()->status)->toBe(PayableStatus::Settled)
        ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +600.00', 'platform_fee_debit -9.00']);
    Notification::assertSentToTimes($this->supplier, SupplierPayableSettled::class, 1);
});

it('takes one off hold whose goods Banij has not approved yet, and it is paid once Banij does', function () {
    $payable = vendorOnHoldLeft(heldVendorPaid());

    $this->artisan('vendor-payables:on-hold')->expectsOutputToContain('off hold: paid when Banij approves the goods')->assertSuccessful();
    expect($payable->refresh()->status)->toBe(PayableStatus::OnHold);

    $this->artisan('vendor-payables:on-hold --apply')
        ->expectsOutputToContain('off hold: paid when Banij approves the goods')
        ->expectsOutputToContain('1 of 1 came off hold, 0 of them paid, 0.00 in all.')
        ->assertSuccessful();

    $change = $payable->refresh()->statusHistory->last();
    expect($payable->status)->toBe(PayableStatus::Pending)
        ->and($payable->payment_settled_at)->not->toBeNull()
        ->and($change?->source)->toBe(PayableChangeSource::System)
        ->and($change?->changed_by)->toBeNull();

    heldVendorCheck(heldVendorCollected());

    expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +800.00']);
});

it('takes one on the older rule off hold, and staff pay it as before', function (array $delivery, string $outcome, PayableStatus $status) {
    $order = heldVendorPaid();
    $payable = vendorOnHoldLeft($order);
    supplierTestOldEarningRule((int) $payable->order_item_id);
    foreach ($delivery as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Moved by the test.'), OrderStatusChangeSource::Staff);
    }

    $this->artisan('vendor-payables:on-hold')->expectsOutputToContain($outcome)->assertSuccessful();
    expect($payable->refresh()->status)->toBe(PayableStatus::OnHold);

    $this->artisan('vendor-payables:on-hold --apply')->expectsOutputToContain($outcome)->assertSuccessful();
    expect($payable->refresh()->status)->toBe($status)
        ->and(SupplierLedgerEntry::query()->count())->toBe(0);
})->with([
    'its order is delivered' => [[OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::Delivered], 'off hold and earned: for staff to pay', PayableStatus::Eligible],
    'its order is on its way' => [[OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped], 'off hold: earned once its order is delivered and paid for', PayableStatus::Pending],
]);

it('leaves one whose order did not go on', function (OrderStage $stage, string $outcome) {
    $payable = vendorOnHoldLeft(heldVendorPaid());
    DB::table('orders')->where('id', $payable->order_id)->update(['stage' => $stage->value]);

    $this->artisan('vendor-payables:on-hold --apply')
        ->expectsOutputToContain($outcome)
        ->expectsOutputToContain('0 of 1 came off hold, 0 of them paid, 0.00 in all.')
        ->assertSuccessful();

    expect($payable->refresh()->status)->toBe(PayableStatus::OnHold);
})->with([
    'on hold' => [OrderStage::OnHold, 'waits for its order, which is on hold'],
    'cancelled' => [OrderStage::Cancelled, 'for staff: its order did not go through (Cancelled)'],
    'not delivered' => [OrderStage::DeliveryFailed, 'for staff: its order did not go through (Delivery failed)'],
    'sent back' => [OrderStage::Returned, 'for staff: its order did not go through (Returned)'],
]);

it('goes on past one that fails, which it leaves as it was and releases another time', function () {
    $fails = vendorOnHoldLeft(heldVendorPaid());
    wholesaleFeeCart([[$this->scarf, 4]]);
    $goes = vendorOnHoldLeft(heldVendorPaid());
    $broken = true;
    SupplierPayable::updating(function (SupplierPayable $payable) use ($fails, &$broken) {
        if ($broken && $payable->id === $fails->id) {
            throw new RuntimeException('its row could not be written');
        }
    });

    $this->artisan('vendor-payables:on-hold --apply')
        ->expectsOutputToContain('failed, and left as it was: its row could not be written')
        ->expectsOutputToContain('1 of 2 came off hold')
        ->expectsOutputToContain('1 failed and stayed as before.')
        ->assertFailed();
    expect($fails->refresh()->status)->toBe(PayableStatus::OnHold)
        ->and($goes->refresh()->status)->toBe(PayableStatus::Pending);

    $broken = false;
    $this->artisan('vendor-payables:on-hold --apply')->expectsOutputToContain('1 of 1 came off hold')->assertSuccessful();
    expect($fails->refresh()->status)->toBe(PayableStatus::Pending);
});

it('leaves out one another run has released since they were listed', function () {
    vendorOnHoldApproved();
    // The other run, between this one's list and its work.
    $first = true;
    SupplierPayable::retrieved(function () use (&$first) {
        if ($first) {
            $first = false;
            Artisan::call('vendor-payables:on-hold', ['--apply' => true]);
        }
    });

    $this->artisan('vendor-payables:on-hold --apply')->expectsOutputToContain('No vendor payment is on hold.')->assertSuccessful();

    expect($first)->toBeFalse()
        ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +600.00', 'platform_fee_debit -9.00']);
});
