<?php

namespace App\Domain\Supplier\Queries;

use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierLedgerEntryType;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPayableReversal;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * One vendor's money figures, worked out once for the wallet page, the
 * dashboard and the app (D131, release 3).
 *
 * Payable figures are net: what Banij did not approve, and what it claimed
 * back, is not counted. `earned` is everything ever paid into the wallet for
 * goods, and `withdrawn` everything ever paid out to the vendor.
 */
class SupplierEarnings
{
    /**
     * @return array{pending: Money, eligible: Money, settled: Money, earned: Money, withdrawn: Money}
     */
    public static function for(Supplier $supplier, Currency $currency = Currency::BDT): array
    {
        return [
            'pending' => self::payables($supplier, $currency, PayableStatus::Pending),
            'eligible' => self::payables($supplier, $currency, PayableStatus::Eligible),
            'settled' => self::payables($supplier, $currency, PayableStatus::Settled, PayableStatus::PartiallyReversed),
            'earned' => self::ledger($supplier, $currency, SupplierLedgerEntryType::SettlementCredit, 'credit'),
            'withdrawn' => self::ledger($supplier, $currency, SupplierLedgerEntryType::WithdrawalPaidDebit, 'debit'),
        ];
    }

    protected static function payables(Supplier $supplier, Currency $currency, PayableStatus ...$statuses): Money
    {
        $payables = SupplierPayable::query()
            ->where('supplier_id', $supplier->id)
            ->where('currency_code', $currency->value)
            ->whereIn('status', array_map(fn (PayableStatus $status) => $status->value, $statuses));

        $gross = Money::fromDecimal((string) ((clone $payables)->sum('gross_amount') ?: '0'), $currency);

        $reversed = Money::fromDecimal((string) (SupplierPayableReversal::query()
            ->whereIn('supplier_payable_id', $payables->select('id'))
            ->sum('amount') ?: '0'), $currency);

        return $gross->minus($reversed);
    }

    protected static function ledger(Supplier $supplier, Currency $currency, SupplierLedgerEntryType $type, string $column): Money
    {
        return Money::fromDecimal((string) (SupplierLedgerEntry::query()
            ->whereHas('wallet', fn ($wallet) => $wallet->where('supplier_id', $supplier->id)->where('currency_code', $currency->value))
            ->where('type', $type->value)
            ->sum($column) ?: '0'), $currency);
    }
}
