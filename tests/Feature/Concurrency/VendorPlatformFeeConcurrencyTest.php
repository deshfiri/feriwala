<?php

use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\Supplier\Actions\ClaimBackFromSupplierPayable;
use App\Domain\Supplier\Actions\EvaluateSupplierPayableEligibility;
use App\Domain\Supplier\Actions\SettleSupplierPayable;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
 * The Platform fee on a vendor's payable with several processes after it at once, for
 * real (D140): forked workers on a connection whose writes commit. Whoever gets there
 * first, a payable is paid once, its fee taken once, and a unit claimed back once.
 */

beforeEach(function () {
    config()->set('database.connections.vendor_fee_race', config('database.connections.pgsql'));
    config()->set('database.default', 'vendor_fee_race');

    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = vendorPayStaff();
    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    vendorFeeRate('1.5');
});

/** @param  Closure(int): void  $work */
function vendorFeeRace(int $count, Closure $work): void
{
    DB::purge('vendor_fee_race');

    // A forked worker must not share the parent's Redis sockets (lock replies).
    foreach (array_keys(array_diff_key((array) config('database.redis'), array_flip(['client', 'options', 'clusters']))) as $connection) {
        Redis::purge((string) $connection);
    }

    $startAt = microtime(true) + 0.3;
    $pids = [];

    for ($worker = 0; $worker < $count; $worker++) {
        $pid = pcntl_fork();
        expect($pid)->not->toBe(-1);

        if ($pid === 0) {
            usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));

            try {
                $work($worker);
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

/** A payable on the old rule, delivered and paid for by its customer: ready for staff to pay. */
function vendorFeeRaceEligible(): SupplierPayable
{
    $payable = vendorPayCollected(test()->supplier, test()->staff)->allocation->payable;
    supplierTestOldEarningRule($payable->order_item_id);

    $eligibility = app(EvaluateSupplierPayableEligibility::class);
    $eligibility->markDelivered($payable->refresh());
    $eligibility->markPaymentSettled($payable->refresh());

    return $payable->refresh();
}

it('takes the fee once and gives it back once, however many people pay and claim at the same moment', function () {
    $id = vendorFeeRaceEligible()->id;
    $staffId = $this->staff->id;

    vendorFeeRace(6, fn () => app(SettleSupplierPayable::class)->handle(SupplierPayable::query()->findOrFail($id), $staffId));

    expect(vendorFeeStatement($this->supplier))->toBe(['settlement_credit +4000.00', 'platform_fee_debit -60.00'])
        ->and(vendorFeeEntries(SupplierPayable::query()->findOrFail($id)))->toBe(['collected settled 60.00 on 4000.00']);

    // One claim sent six times, then four people claiming a unit each of the three left.
    vendorFeeRace(6, fn () => app(ClaimBackFromSupplierPayable::class)->handle(SupplierPayable::query()->findOrFail($id), User::query()->findOrFail($staffId), 1, 'Faulty.', 'same-claim'));

    expect(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe('2955.00');

    vendorFeeRace(4, fn (int $worker) => app(ClaimBackFromSupplierPayable::class)->handle(SupplierPayable::query()->findOrFail($id), User::query()->findOrFail($staffId), 1, 'Faulty.', "claim-{$worker}"));

    $payable = SupplierPayable::query()->findOrFail($id);

    expect(vendorFeeEntries($payable))->toBe([
        'collected settled 60.00 on 4000.00',
        'refunded returned 15.00 on 1000.00', 'refunded returned 15.00 on 1000.00',
        'refunded returned 15.00 on 1000.00', 'refunded returned 15.00 on 1000.00',
    ])
        ->and($payable->status)->toBe(PayableStatus::Reversed)
        ->and(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe('0.00')
        ->and(vendorFeeWallet($this->supplier)->recovery->toDecimal())->toBe('0.00');
});

it('pays every payable wholly at one rate when the rate is changed while they are being paid', function () {
    $ids = array_map(fn () => vendorFeeRaceEligible()->id, range(1, 6));
    $staffId = $this->staff->id;

    vendorFeeRace(6, function (int $worker) use ($ids, $staffId): void {
        if ($worker % 2 === 0) {
            foreach ($ids as $id) {
                app(SettleSupplierPayable::class)->handle(SupplierPayable::query()->findOrFail($id), $staffId);
            }

            return;
        }

        foreach (range(1, 4) as $step) {
            app(ChangePlatformFeeRates::class)->handle(User::query()->findOrFail($staffId), ['vendor' => ['enabled' => true, 'percent' => (string) ($worker + $step)]]);
        }
    });

    $kept = 0;

    foreach (SupplierPayable::query()->whereKey($ids)->with('platformFee')->get() as $payable) {
        $fee = $payable->platformFee;
        $taken = $payable->gross_amount->percentage($fee->percent)->toDecimal();
        $kept = bcadd((string) $kept, $taken, 2);

        expect($payable->status)->toBe(PayableStatus::Settled)
            ->and($fee->amount->toDecimal())->toBe($taken)
            ->and(vendorFeeEntries($payable))->toBe(["collected settled {$taken} on 4000.00"]);
    }

    expect(vendorFeeWallet($this->supplier)->total->toDecimal())->toBe(bcsub('24000.00', (string) $kept, 2));
});
