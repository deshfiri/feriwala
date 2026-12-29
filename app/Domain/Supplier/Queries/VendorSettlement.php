<?php

namespace App\Domain\Supplier\Queries;

use App\Domain\Account\Data\UnsettledItem;
use App\Domain\Account\Queries\PartnerSettlement;
use App\Domain\Supplier\Actions\DeactivateSupplier;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierWithdrawalStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierWithdrawal;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What is still open between Banij and a Vendor (D148), as {@see PartnerSettlement}
 * is for a Partner: {@see DeactivateSupplier} closes the account only once nothing is.
 *
 * Platform credit is not counted: it cannot be withdrawn and stays in the wallet.
 */
class VendorSettlement
{
    public function __construct(protected SupplierPayableBreakdowns $breakdowns) {}

    /**
     * @return list<UnsettledItem> empty once everything is settled
     */
    public function unsettled(Supplier $supplier): array
    {
        $currency = Currency::base();
        $payablesUrl = route('admin.supplier-payables.index', ['supplier' => $supplier->public_id]);

        $payables = SupplierPayable::query()
            ->where('supplier_id', $supplier->id)
            ->whereNull('settled_at')
            ->whereIn('status', array_filter(PayableStatus::cases(), fn (PayableStatus $status) => $status->awaitsPayment()));
        $withdrawals = SupplierWithdrawal::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('status', array_filter(SupplierWithdrawalStatus::cases(), fn (SupplierWithdrawalStatus $status) => $status->holdsReservation()));

        $items = [
            new UnsettledItem('purchases', $this->purchases($supplier)->count(), url: $payablesUrl),
            new UnsettledItem('payables', $payables->count(), $this->net($payables, $currency), $payablesUrl),
            new UnsettledItem('withdrawals', $withdrawals->count(), Money::fromDecimal(
                (string) (clone $withdrawals)->where('currency_code', $currency->value)->toBase()
                    ->selectRaw('coalesce(sum(amount), 0)::numeric(19,2)::text as total')->value('total'),
                $currency,
            ), route('admin.supplier-withdrawals.index', ['supplier' => $supplier->public_id])),
        ];

        foreach ($supplier->wallets()->get() as $wallet) {
            $url = route('admin.supplier-wallets.show', $wallet->public_id);

            $items[] = new UnsettledItem('owed', amount: $wallet->recovery, url: $url);
            $items[] = new UnsettledItem('wallet', amount: $wallet->availableForWithdrawal(), url: $url);
        }

        return array_values(array_filter($items, fn (UnsettledItem $item): bool => $item->isOpen()));
    }

    /**
     * The same list as the vendor's page draws it, each line leading to where it
     * is settled for whoever may open that page.
     *
     * @return list<array{key: string, label: string, count: int|null, amount: array<string, mixed>|null, url: string|null}>
     */
    public function forStaff(Supplier $supplier, User $viewer): array
    {
        $gate = Gate::forUser($viewer);
        $mayOpen = [
            'payables' => $gate->allows('viewAny', SupplierPayable::class),
            'withdrawals' => $gate->allows('viewAny', SupplierWithdrawal::class),
        ];

        return array_map(
            // The wallet and the purchases are read by whoever reads the payables.
            fn (UnsettledItem $item): array => $item->toArray($mayOpen[$item->key] ?? $mayOpen['payables']),
            $this->unsettled($supplier),
        );
    }

    /**
     * What Banij asked for that is still to come or being checked. Approved goods
     * are counted by what they are paid.
     *
     * @return Builder<SupplierFulfilmentCommitment>
     */
    protected function purchases(Supplier $supplier): Builder
    {
        return SupplierFulfilmentCommitment::query()
            ->whereHas('offer', fn (Builder $offer) => $offer->where('supplier_id', $supplier->id))
            ->whereIn('status', [
                ...SupplierFulfilmentCommitment::withVendorStatuses(),
                FulfilmentCommitmentStatus::HandedOver,
                FulfilmentCommitmentStatus::UnderVerification,
            ]);
    }

    /**
     * What the vendor gets for them, after the Platform fee (D140).
     *
     * @param  Builder<SupplierPayable>  $payables
     */
    protected function net(Builder $payables, Currency $currency): Money
    {
        $total = DB::table('supplier_payables', 'payables')
            ->whereIn('payables.id', (clone $payables)->where('currency_code', $currency->value)->select('id')->toBase())
            ->selectRaw('coalesce(sum('.SupplierPayableBreakdowns::netSql().'), 0)::numeric(19,2)::text as total', [$this->breakdowns->rateInForce()])
            ->value('total');

        return Money::fromDecimal((string) $total, $currency);
    }
}
