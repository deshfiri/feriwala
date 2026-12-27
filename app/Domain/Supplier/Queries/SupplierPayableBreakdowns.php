<?php

namespace App\Domain\Supplier\Queries;

use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Supplier\Data\SupplierPayableBreakdown;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPayableReversal;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * What vendor payables come to after the Platform fee (D140): the one place it is worked
 * out, for a page, a list or a total. Which fee a payable is under is for
 * {@see PlatformFeeTerms} to say.
 *
 * A payable paid before vendors had a Platform fee has none, and reads as it always did.
 */
class SupplierPayableBreakdowns
{
    /** What a payable's figures are worked out from. */
    protected const WITH = ['reversals', 'platformFee', 'deliverySuccessFee'];

    public function __construct(
        protected PlatformFeeTerms $terms,
        protected PlatformFeeRates $rates,
    ) {}

    public function of(SupplierPayable $payable): SupplierPayableBreakdown
    {
        $payable->loadMissing(self::WITH);

        $standing = $payable->gross_amount;
        $takenOff = [];

        foreach ($payable->reversals->groupBy(fn (SupplierPayableReversal $reversal): string => $reversal->kind->value) as $reversals) {
            $amount = $reversals->reduce(
                fn (Money $sum, SupplierPayableReversal $reversal): Money => $sum->plus($reversal->amount),
                Money::zero($standing->currency),
            );
            $standing = $standing->minus($amount);
            $takenOff[] = ['kind' => $reversals->firstOrFail()->kind, 'quantity' => (int) $reversals->sum('quantity'), 'amount' => $amount];
        }

        $percent = $this->terms->ofPayable($payable)?->percent;
        $fee = $standing->percentage($percent ?? '0');

        return new SupplierPayableBreakdown(
            state: match (true) {
                $payable->settled_at !== null => SupplierPayableBreakdown::PAID,
                $payable->awaitsPayment() => SupplierPayableBreakdown::WAITING,
                default => SupplierPayableBreakdown::CLOSED,
            },
            goods: $payable->gross_amount,
            takenOff: $takenOff,
            standing: $standing,
            feePercent: $percent === null ? null : PlatformFeeRates::shown($percent),
            fee: $fee,
            net: $standing->minus($fee),
        );
    }

    /**
     * Read what the figures of a whole list need at once, the rate in force included, so
     * no row asks for anything of its own.
     *
     * @param  iterable<SupplierPayable|null>  $payables
     */
    public function prepare(iterable $payables): void
    {
        $listed = [];

        foreach ($payables as $payable) {
            if ($payable !== null) {
                $listed[] = $payable;
            }
        }

        if ($listed === []) {
            return;
        }

        (new Collection($listed))->loadMissing(self::WITH);
        $rate = $this->rates->current(PlatformFeeCategory::Vendor);

        foreach ($listed as $payable) {
            $this->terms->ofPayable($payable, $rate);
        }
    }

    /**
     * SQL for the goods of a payable still standing: every unit less the ones taken off.
     *
     * @param  literal-string  $payables  what the query calls its payables
     * @return literal-string
     */
    public static function standingSql(string $payables = 'payables'): string
    {
        return "({$payables}.gross_amount - coalesce((select sum(reversals.amount) from supplier_payable_reversals as reversals where reversals.supplier_payable_id = {$payables}.id), 0))";
    }

    /**
     * SQL for what a vendor gets for a payable: the goods still standing less the Platform
     * fee, by the rule of {@see PlatformFeeTerms::ofPayable()}: at its own rate once it is
     * paid, at the one in force while it waits, and none for one paid before there was a
     * fee, never to be paid, or charged the COD fee. Rounded as {@see Money::percentage()}
     * rounds. One binding: {@see rateInForce()}.
     *
     * @param  literal-string  $payables  what the query calls its payables
     * @return literal-string
     */
    public static function netSql(string $payables = 'payables'): string
    {
        $standing = self::standingSql($payables);

        return "({$standing} - round({$standing} * coalesce("
            ."(select fees.percent from platform_fees as fees where fees.supplier_payable_id = {$payables}.id), "
            ."case when {$payables}.settled_at is null and {$payables}.status in ('pending', 'eligible', 'on_hold') "
            ."and not exists (select 1 from delivery_success_fees as cod_fees where cod_fees.supplier_payable_id = {$payables}.id) "
            .'then cast(? as numeric) else 0 end) / 100, 2))';
    }

    /** What a payable not paid yet is charged, for {@see netSql()}. */
    public function rateInForce(): string
    {
        return $this->rates->current(PlatformFeeCategory::Vendor)->charged();
    }
}
