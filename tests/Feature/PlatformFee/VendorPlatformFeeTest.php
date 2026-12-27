<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\OrderReturnItem;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Supplier\Actions\EvaluateSupplierPayableEligibility;
use App\Domain\Supplier\Actions\ReverseSupplierPayable;
use App\Domain\Supplier\Actions\SettleSupplierPayable;
use App\Domain\Supplier\Data\SupplierPayableBreakdown;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\DeliverySuccessFee;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPayableReversal;
use App\Domain\Supplier\Models\SupplierWallet;
use App\Domain\Supplier\Queries\SupplierEarnings;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Notifications\Supplier\SupplierPayableReversalSettled;
use App\Notifications\Supplier\SupplierPayableSettled;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * The Platform fee on what Banij pays its vendors (D140): the approved units at
 * the agreed rate, times the vendor rate, taken out of the payment the moment it
 * is made and given back when units are claimed back.
 *
 * Until Banij pays, a payable follows the rate in force; once paid it keeps its
 * own. The vehicle is one order of 4 units at ৳1,000: at 1.5% the fee is ৳60 and
 * the vendor gets ৳3,940.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = vendorPayStaff();
    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
});

/** An order of 4 taken to Banij's check and approved, which pays for the approved units. */
function vendorFeePaid(int $approved = 4, string $rate = '1000.00'): SupplierPayable
{
    return vendorPayCheck(4, $approved, $approved === 4 ? 'good' : 'mixed', vendorPayCollected(test()->supplier, test()->staff, $rate));
}

/** An order of 4 waiting for Banij's check, so not paid yet. */
function vendorFeeWaiting(): SupplierPayable
{
    return vendorPayCollected(test()->supplier, test()->staff)->allocation->payable;
}

/** The same on the rule payables had before D131: delivered and paid for by its customer, ready for staff to pay. */
function vendorFeeOnOldRule(): SupplierPayable
{
    $payable = vendorFeeWaiting();
    supplierTestOldEarningRule($payable->order_item_id);

    $eligibility = app(EvaluateSupplierPayableEligibility::class);
    $eligibility->markDelivered($payable->refresh());
    $eligibility->markPaymentSettled($payable->refresh());

    return $payable->refresh();
}

function vendorFeeBreakdown(SupplierPayable $payable): SupplierPayableBreakdown
{
    return app(SupplierPayableBreakdowns::class)->of($payable->fresh());
}

describe('when it is charged', function () {
    it('takes nothing while it is off, and the payable keeps that whatever is set later', function () {
        $payable = vendorFeePaid();

        vendorFeeRate('1.5');
        vendorFeeClaim($payable, 1);

        $fee = PlatformFee::query()->where('supplier_payable_id', $payable->id)->sole();

        expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +4000.00', 'payable_reversal_debit -1000.00'])
            ->and(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe('3000.00')
            ->and([$fee->percent, $fee->rate_version, $fee->amount->toDecimal()])->toBe(['0.00', 1, '0.00'])
            ->and(vendorFeeEntries($payable))->toBe([])
            ->and(vendorFeeBreakdown($payable)->hasFee())->toBeFalse()
            ->and(vendorFeeBreakdown($payable)->net->toDecimal())->toBe('3000.00');
    });

    it('takes nothing at a rate that is set but switched off', function () {
        vendorFeeRate('1.5', enabled: false);

        vendorFeePaid();

        expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +4000.00']);
    });

    it('charges nothing for a product, stock, an order or a handover, only for goods Banij pays for', function () {
        vendorFeeRate('1.5');

        $commitment = vendorPayCollected($this->supplier, $this->staff);

        expect(PlatformFee::query()->count())->toBe(0)
            ->and(SupplierWallet::query()->where('supplier_id', $this->supplier->id)->exists())->toBeFalse();

        vendorPayCheck(4, 0, 'damaged', $commitment);

        expect(PlatformFee::query()->count())->toBe(0)
            ->and(SupplierWallet::query()->where('supplier_id', $this->supplier->id)->exists())->toBeFalse();
    });

    it('takes it out of the payment at once, as an entry of its own', function () {
        Notification::fake();
        vendorFeeRate('1.5');

        $payable = vendorFeePaid();

        $wallet = vendorFeeWallet($this->supplier);
        [$credit, $debit] = SupplierLedgerEntry::query()->where('supplier_payable_id', $payable->id)->orderBy('id')->get()->all();
        $fee = $payable->platformFee;
        $entry = $fee->entries()->sole();

        expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +4000.00', 'platform_fee_debit -60.00'])
            ->and($wallet->total->toDecimal())->toBe('3940.00')
            ->and($wallet->availableForWithdrawal()->toDecimal())->toBe('3940.00')
            ->and($payable->status)->toBe(PayableStatus::Settled)
            ->and($payable->settlement_reference)->toBe($credit->reference)
            ->and($fee->category)->toBe(PlatformFeeCategory::Vendor)
            ->and([$fee->supplier_id, $fee->order_id, $fee->business_account_id])->toBe([$this->supplier->id, null, null])
            ->and([$fee->percent, $fee->rate_version])->toBe(['1.50', 2])
            ->and([$fee->base_amount->toDecimal(), $fee->amount->toDecimal()])->toBe(['4000.00', '60.00'])
            ->and(vendorFeeEntries($payable))->toBe(['collected settled 60.00 on 4000.00'])
            ->and([$entry->supplier_ledger_entry_id, $entry->wallet_transaction_id, $entry->percent])->toBe([$debit->id, null, '1.50']);

        $audit = AuditLog::query()->where('action', 'platform_fee.collected')->sole();

        expect($audit->module)->toBe('supplier_payable')
            ->and($audit->after)->toMatchArray(['payable' => $payable->reference, 'category' => 'vendor', 'percent' => '1.50', 'products' => '4000.00', 'amount' => '60.00', 'supplier_ledger_entry_id' => $debit->id])
            ->and(AuditLog::query()->where('action', 'supplier_payable.settled')->sole()->after)->toMatchArray(['amount' => '4000.00', 'platform_fee' => '60.00']);

        Notification::assertSentTo($this->supplier, SupplierPayableSettled::class, function (SupplierPayableSettled $notice) {
            $data = $notice->toArray($this->supplier);

            return [$data['amount']['amount'], $data['goods_amount']['amount'], $data['platform_fee']['amount']] === ['3940.00', '4000.00', '60.00'];
        });
    });

    it('works it out on the approved units at the agreed rate, rounded once to two decimals', function (string $rate, int $approved, string $percent, string $goods, string $fee, string $paid) {
        vendorFeeRate($percent);

        $payable = vendorFeePaid($approved, $rate);

        expect(vendorFeeStatement($this->supplier))->toBe(["settlement_credit +{$goods}", "platform_fee_debit -{$fee}"])
            ->and(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe($paid)
            ->and(vendorFeeBreakdown($payable)->net->toDecimal())->toBe($paid);
    })->with([
        'three of four approved' => ['1000.00', 3, '1.5', '3000.00', '45.00', '2955.00'],
        '14.99985 rounds up to 15.00' => ['333.33', 3, '1.5', '999.99', '15.00', '984.99'],
        'a half, 2.505, rounds up to 2.51' => ['501.00', 2, '0.25', '1002.00', '2.51', '999.49'],
        'the highest rate there is' => ['1000.00', 4, '20', '4000.00', '800.00', '3200.00'],
    ]);

    it('takes it once, however often the payment is asked for', function () {
        vendorFeeRate('1.5');
        $payable = vendorFeePaid();

        app(SettleSupplierPayable::class)->handle($payable);
        app(SettleSupplierPayable::class)->handle($payable->fresh());

        expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +4000.00', 'platform_fee_debit -60.00'])
            ->and(vendorFeeEntries($payable))->toHaveCount(1);
    });

    it('never charges it again when the vendor withdraws', function () {
        vendorFeeRate('1.5');
        $payable = vendorFeePaid();

        vendorFeeWithdraw($this->supplier, '3940.00');

        expect(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe('0.00')
            ->and(vendorFeeEntries($payable))->toBe(['collected settled 60.00 on 4000.00'])
            ->and(SupplierLedgerEntry::query()->where('type', 'platform_fee_debit')->count())->toBe(1);
    });
});

describe('the rate it is charged at', function () {
    it('follows a new rate until Banij pays, then keeps the one it was paid at', function () {
        vendorFeeRate('1.5');
        $commitment = vendorPayCollected($this->supplier, $this->staff);
        $payable = $commitment->allocation->payable;

        expect(vendorFeeBreakdown($payable)->outstanding()->toDecimal())->toBe('3940.00');

        vendorFeeRate('2');

        expect(vendorFeeBreakdown($payable)->outstanding()->toDecimal())->toBe('3920.00');

        vendorPayCheck(4, 4, commitment: $commitment);
        vendorFeeRate('5');

        expect(vendorFeeBreakdown($payable)->settled()->toDecimal())->toBe('3920.00')
            ->and(vendorFeeBreakdown($payable)->outstanding()->toDecimal())->toBe('0.00');

        // One unit back, at the rate it was paid at: ৳20 of the fee with it.
        vendorFeeClaim($payable->refresh(), 1);

        expect(vendorFeeStatement($this->supplier))->toBe([
            'settlement_credit +4000.00', 'platform_fee_debit -80.00',
            'platform_fee_refund_credit +20.00', 'payable_reversal_debit -1000.00',
        ])
            ->and(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe('2940.00');
    });

    it('leaves a payable paid before vendors had a fee as it was', function () {
        $payable = null;
        platformFeeBefore(function () use (&$payable): void {
            $payable = vendorFeePaid();
        });

        vendorFeeRate('1.5');
        vendorFeeClaim($payable, 1);

        expect(PlatformFee::query()->count())->toBe(0)
            ->and(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +4000.00', 'payable_reversal_debit -1000.00'])
            ->and(vendorFeeBreakdown($payable)->net->toDecimal())->toBe('3000.00');
    });

    it('charges an older payable the Platform fee when Banij pays it, and never the COD fee', function () {
        vendorFeeRate('1.5');
        $payable = vendorFeeOnOldRule();

        expect($payable->status)->toBe(PayableStatus::Eligible)
            ->and(vendorFeeBreakdown($payable)->outstanding()->toDecimal())->toBe('3940.00');

        app(SettleSupplierPayable::class)->handle($payable, $this->staff->id);

        expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +4000.00', 'platform_fee_debit -60.00'])
            ->and(DeliverySuccessFee::query()->count())->toBe(0);
    });

    it('never charges both fees: one already charged the COD fee has no Platform fee', function () {
        vendorFeeRate('1.5');
        $payable = vendorFeeOnOldRule();
        vendorFeeOldCodFee($payable, '1.00');

        expect(vendorFeeBreakdown($payable)->hasFee())->toBeFalse();

        app(SettleSupplierPayable::class)->handle($payable->refresh(), $this->staff->id);

        // The COD fee of ৳40 was charged before there was money to take it from.
        expect(PlatformFee::query()->count())->toBe(0)
            ->and(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe('4000.00')
            ->and(vendorFeeWallet($this->supplier)->recovery->toDecimal())->toBe('40.00')
            ->and(vendorFeeWallet($this->supplier)->availableBalance()->toDecimal())->toBe('3960.00');
    });
});

describe('when units come off a payable already paid', function () {
    it('gives back the fee on them, once, before the units are taken', function () {
        Notification::fake();
        vendorFeeRate('1.5');
        $payable = vendorFeePaid();

        vendorFeeClaim($payable, 1, 'claim-1');
        vendorFeeClaim($payable, 1, 'claim-1');

        $reversal = SupplierPayableReversal::query()->sole();
        $refund = SupplierLedgerEntry::query()->where('type', 'platform_fee_refund_credit')->sole();

        expect(vendorFeeStatement($this->supplier))->toBe([
            'settlement_credit +4000.00', 'platform_fee_debit -60.00',
            'platform_fee_refund_credit +15.00', 'payable_reversal_debit -1000.00',
        ])
            ->and(vendorFeeWallet($this->supplier)->availableForWithdrawal()->toDecimal())->toBe('2955.00')
            ->and(vendorFeeEntries($payable))->toBe(['collected settled 60.00 on 4000.00', 'refunded returned 15.00 on 1000.00'])
            ->and($refund->supplier_payable_reversal_id)->toBe($reversal->id)
            ->and(AuditLog::query()->where('action', 'supplier_payable.claimed_back')->sole()->after)->toMatchArray(['amount' => '1000.00', 'platform_fee_given_back' => '15.00']);

        Notification::assertSentTo($this->supplier, SupplierPayableReversalSettled::class, function (SupplierPayableReversalSettled $notice) use ($payable) {
            $data = $notice->toArray($this->supplier);

            return [$data['payable_reference'], $data['debited']['amount'], $data['platform_fee_returned']['amount']] === [$payable->reference, '1000.00', '15.00'];
        });
    });

    it('comes out even when every unit is claimed back, one uneven step at a time', function () {
        vendorFeeRate('1.5');

        // ৳999.99 of goods, ৳15.00 of fee: 14.99985, then 9.9999, 4.99995 and nothing.
        $payable = vendorFeePaid(3, '333.33');
        $left = [];

        foreach (range(1, 3) as $unit) {
            vendorFeeClaim($payable, 1, "claim-{$unit}");
            $left[] = vendorFeeWallet($this->supplier)->total->toDecimal();
        }

        expect($left)->toBe(['656.66', '328.33', '0.00'])
            ->and(vendorFeeEntries($payable))->toBe([
                'collected settled 15.00 on 999.99',
                'refunded returned 5.00 on 333.33', 'refunded returned 5.00 on 333.33', 'refunded returned 5.00 on 333.33',
            ])
            ->and(vendorFeeWallet($this->supplier)->recovery->toDecimal())->toBe('0.00');
    });

    it('gives it back too when a customer returns goods of a payable on the older rule', function () {
        vendorFeeRate('1.5');
        $payable = vendorFeeOnOldRule();
        app(SettleSupplierPayable::class)->handle($payable, $this->staff->id);

        $order = $payable->orderItem->order;
        $case = OrderReturn::create([
            'order_id' => $order->id,
            'business_account_id' => $order->business_account_id,
            'source' => 'staff',
            'status' => 'under_inspection',
            'reason' => 'damaged',
            'requested_at' => now(),
            'received_at' => now(),
        ]);
        $item = OrderReturnItem::create(['order_return_id' => $case->id, 'order_item_id' => $payable->order_item_id, 'quantity' => 1, 'approved_quantity' => 1]);

        // Received twice: the second time changes nothing.
        app(ReverseSupplierPayable::class)->handle($item, 1, 'One unit came back damaged.');
        app(ReverseSupplierPayable::class)->handle($item, 1, 'One unit came back damaged.');

        // The vendor gives up ৳985, exactly what that unit had paid them.
        expect(vendorFeeStatement($this->supplier))->toBe([
            'settlement_credit +4000.00', 'platform_fee_debit -60.00',
            'platform_fee_refund_credit +15.00', 'payable_reversal_debit -1000.00',
        ])
            ->and(vendorFeeWallet($this->supplier)->availableForWithdrawal()->toDecimal())->toBe('2955.00')
            ->and(vendorFeeEntries($payable))->toBe(['collected settled 60.00 on 4000.00', 'refunded returned 15.00 on 1000.00'])
            ->and($payable->refresh()->status)->toBe(PayableStatus::PartiallyReversed)
            ->and(vendorFeeBreakdown($payable)->net->toDecimal())->toBe('2955.00');
    });

    it('leaves a vendor who has withdrawn everything owing what they were paid for them, and no more', function () {
        vendorFeeRate('1.5');
        $payable = vendorFeePaid();
        vendorFeeWithdraw($this->supplier, '3940.00');

        vendorFeeClaim($payable, 1);

        // Paid ৳985 for that unit after the fee, so that is what is owed.
        expect(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe('0.00')
            ->and(vendorFeeWallet($this->supplier)->recovery->toDecimal())->toBe('985.00');

        vendorFeePaid();

        // The next payment pays its own fee in full; the ৳985 comes out of what is left.
        expect(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe('3940.00')
            ->and(vendorFeeWallet($this->supplier)->availableBalance()->toDecimal())->toBe('2955.00')
            ->and(PlatformFeeEntry::query()->where('type', PlatformFeeEntry::COLLECTED)->sum('amount'))->toBe('120.00');
    });
});

describe('what it all comes to', function () {
    it('adds up the same in every total as payable by payable', function () {
        platformFeeBefore(fn () => vendorFeePaid());
        vendorFeeRate('1.5');
        vendorFeeClaim(vendorFeePaid(), 1);
        vendorFeePaid(3, '333.33');
        vendorFeeWaiting();
        vendorFeeOldCodFee(vendorFeeOnOldRule());
        vendorFeeOnOldRule();
        vendorFeeRate('2');

        $figures = array_map(fn (Money $amount) => $amount->toDecimal(), SupplierEarnings::for($this->supplier));

        expect($figures)->toBe([
            // One waiting, at the 2% now in force.
            'pending' => '3920.00',
            // Two on the old rule: ৳4,000 that paid the COD fee, and ৳3,920.
            'eligible' => '7920.00',
            // Before the fee ৳4,000; 3 × ৳1,000 at 1.5%, ৳2,955; and ৳984.99.
            'settled' => '7939.99',
            // Paid in: ৳4,000 + ৳3,940 + ৳984.99.
            'earned' => '8924.99',
            // ৳60 less the ৳15 given back, and ৳15.
            'platform_fees' => '60.00',
            'withdrawn' => '0.00',
        ]);

        $net = fn (PayableStatus ...$statuses): string => SupplierPayable::query()->whereIn('status', $statuses)->get()
            ->reduce(fn (Money $sum, SupplierPayable $payable) => $sum->plus(vendorFeeBreakdown($payable)->net), Money::fromDecimal('0'))->toDecimal();

        expect($net(PayableStatus::Pending))->toBe('3920.00')
            ->and($net(PayableStatus::Eligible))->toBe('7920.00')
            ->and($net(PayableStatus::Settled, PayableStatus::PartiallyReversed))->toBe('7939.99');
    });

    it('reads a whole list without asking for anything payable by payable', function () {
        vendorFeeRate('1.5');
        vendorFeePaid();
        vendorFeeWaiting();
        vendorFeeWaiting();

        $payables = SupplierPayable::query()->orderBy('id')->get();
        $breakdowns = app(SupplierPayableBreakdowns::class);
        $breakdowns->prepare($payables);

        DB::enableQueryLog();
        $net = $payables->map(fn (SupplierPayable $payable) => $breakdowns->of($payable)->net->toDecimal())->all();

        expect($net)->toBe(['3940.00', '3940.00', '3940.00'])
            ->and(DB::getQueryLog())->toBe([]);
    });
});

describe('what the database keeps', function () {
    beforeEach(function () {
        vendorFeeRate('1.5');
        $this->payable = vendorFeePaid();
        $this->fee = $this->payable->platformFee;
    });

    it('refuses to change or delete a fee, or what was taken of it', function (string $table, Closure $change) {
        $id = $table === 'platform_fees' ? $this->fee->id : $this->fee->entries()->sole()->id;

        expect(fn () => $change(DB::table($table)->where('id', $id)))->toThrow(QueryException::class);
    })->with([
        'another rate' => ['platform_fees', fn ($row) => $row->update(['percent' => '9.00'])],
        'another payable\'s' => ['platform_fees', fn ($row) => $row->update(['supplier_payable_id' => null])],
        'deleting it' => ['platform_fees', fn ($row) => $row->delete()],
        'another amount taken' => ['platform_fee_entries', fn ($row) => $row->update(['amount' => '1.00'])],
        'deleting what was taken' => ['platform_fee_entries', fn ($row) => $row->delete()],
    ]);

    it('refuses a second fee for a payable, one with no owner, and one in the wrong wallet', function (string $table, array $columns) {
        $row = (array) DB::table($table)->where('id', $table === 'platform_fees' ? $this->fee->id : $this->fee->entries()->sole()->id)->first();
        unset($row['id']);

        expect(fn () => DB::table($table)->insert([...$row, 'public_id' => (string) str()->ulid(), ...$columns]))->toThrow(QueryException::class);
    })->with([
        'a second one' => ['platform_fees', []],
        'no payable' => ['platform_fees', ['supplier_payable_id' => null]],
        'a payment method' => ['platform_fees', ['supplier_payable_id' => null, 'payment_method' => 'cod']],
        'no wallet entry' => ['platform_fee_entries', ['supplier_ledger_entry_id' => null, 'idempotency_key' => 'other']],
        'the same wallet entry again' => ['platform_fee_entries', ['idempotency_key' => 'other']],
    ]);
});

it('can be taken out and put back while no vendor has paid it, starting over switched off', function () {
    vendorFeeRate('1.5');

    $migration = require database_path('migrations/2027_03_26_100000_charge_vendors_a_platform_fee.php');
    $migration->down();

    expect(DB::table('platform_fee_rates')->where('category', 'vendor')->exists())->toBeFalse()
        ->and(DB::table('platform_fee_rates')->where('category', 'partner_cod')->exists())->toBeTrue();

    $migration->up();

    $rate = DB::table('platform_fee_rates')->where('category', 'vendor')->sole();

    expect([$rate->version, $rate->is_enabled, $rate->percent])->toBe([1, false, '0.00']);
});

it('cannot be taken out once a vendor has been paid under it', function () {
    vendorFeeRate('1.5');
    $payable = vendorFeePaid();

    $migration = require database_path('migrations/2027_03_26_100000_charge_vendors_a_platform_fee.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'cannot be taken out by a rollback')
        ->and(vendorFeeEntries($payable))->toBe(['collected settled 60.00 on 4000.00'])
        ->and(DB::table('platform_fee_rates')->where('category', 'vendor')->count())->toBe(2);
});
