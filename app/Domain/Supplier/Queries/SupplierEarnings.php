<?php

namespace App\Domain\Supplier\Queries;

use App\Domain\Supplier\Enums\SupplierLedgerEntryType;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One vendor's money figures, worked out once for the wallet page, the
 * dashboard and the app (D131, release 3).
 *
 * Payable figures are what the vendor gets: what Banij did not approve, what it
 * claimed back and the Platform fee are taken off ({@see SupplierPayableBreakdowns},
 * D140). `earned` is everything ever paid into the wallet for goods, after the
 * Platform fee taken from it at once; `platform_fees` what Banij has kept, less what
 * it gave back; and `withdrawn` everything ever paid out to the vendor.
 */
class SupplierEarnings
{
    /**
     * @return array{pending: Money, eligible: Money, settled: Money, earned: Money, platform_fees: Money, withdrawn: Money}
     */
    public static function for(Supplier $supplier, Currency $currency = Currency::BDT): array
    {
        $payables = self::payables($supplier, $currency);
        $moved = self::moved($supplier, $currency);
        $money = fn (?string $amount): Money => Money::fromDecimal($amount ?? '0', $currency);
        $taken = $money($moved[SupplierLedgerEntryType::PlatformFeeDebit->value] ?? null);

        return [
            'pending' => $money($payables->pending ?? null),
            'eligible' => $money($payables->eligible ?? null),
            'settled' => $money($payables->settled ?? null),
            'earned' => $money($moved[SupplierLedgerEntryType::SettlementCredit->value] ?? null)->minus($taken),
            'platform_fees' => $taken->minus($money($moved[SupplierLedgerEntryType::PlatformFeeRefundCredit->value] ?? null)),
            'withdrawn' => $money($moved[SupplierLedgerEntryType::WithdrawalPaidDebit->value] ?? null),
        ];
    }

    /** What the payables waiting, ready to be paid and paid come to, each after the Platform fee. */
    protected static function payables(Supplier $supplier, Currency $currency): ?object
    {
        return DB::query()
            ->fromSub(fn (Builder $query) => $query
                ->from('supplier_payables', 'payables')
                ->where('payables.supplier_id', $supplier->id)
                ->where('payables.currency_code', $currency->value)
                ->select('payables.status')
                ->selectRaw(SupplierPayableBreakdowns::netSql().' as net', [app(SupplierPayableBreakdowns::class)->rateInForce()]), 'payables')
            ->selectRaw("coalesce(sum(net) filter (where status = 'pending'), 0)::numeric(19,2)::text as pending")
            ->selectRaw("coalesce(sum(net) filter (where status = 'eligible'), 0)::numeric(19,2)::text as eligible")
            ->selectRaw("coalesce(sum(net) filter (where status in ('settled', 'partially_reversed')), 0)::numeric(19,2)::text as settled")
            ->first();
    }

    /**
     * What each kind of wallet entry has moved, all told.
     *
     * @return array<string, string> keyed by the entry's type
     */
    protected static function moved(Supplier $supplier, Currency $currency): array
    {
        return SupplierLedgerEntry::query()
            ->whereHas('wallet', fn ($wallet) => $wallet->where('supplier_id', $supplier->id)->where('currency_code', $currency->value))
            ->groupBy('type')
            ->selectRaw('type, coalesce(sum(debit + credit), 0)::numeric(19,2)::text as moved')
            ->toBase()
            ->pluck('moved', 'type')
            ->all();
    }
}
