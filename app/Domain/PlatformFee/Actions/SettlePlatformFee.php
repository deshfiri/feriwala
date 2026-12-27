<?php

namespace App\Domain\PlatformFee\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Bring what has been taken of a Platform fee to what the sale comes to now
 * (D140): the one place a fee is recorded as taken or given back.
 *
 * It is told what the fee **stands at**, never an amount to add. What was taken
 * and given back so far is read from the entries and only the difference is
 * written, so asking twice writes nothing the second time and no fee is ever
 * taken, or given back, twice.
 *
 * It records and moves no money: the caller has already paid the partner or the vendor
 * less by it, or more. Call it inside that transaction, holding the lock on the order,
 * the case or the payable the money belongs to.
 */
class SettlePlatformFee
{
    public function __construct(protected RecordAuditLog $audit) {}

    /**
     * @param  string|null  $paymentMethod  how the sale is paid, which decides the rate; null for a vendor's
     * @param  Money  $products  what the fee is worked out on now; below zero for an exchange that costs less
     * @param  Money  $stands  what the fee comes to now; below zero likewise
     * @param  string  $cause  why it changed, for the record
     * @param  Model|null  $subject  what moved the money: a profit, a payable, an exchange
     * @param  string  $track  {@see PlatformFeeEntry::SALE}, or one exchange of it
     * @param  int|null  $supplierLedgerEntryId  the vendor's own wallet entry, for a vendor's fee
     */
    public function handle(
        PlatformFee $fee,
        ?string $paymentMethod,
        Money $products,
        Money $stands,
        string $cause,
        ?Model $subject = null,
        ?int $walletTransactionId = null,
        string $track = PlatformFeeEntry::SALE,
        ?int $supplierLedgerEntryId = null,
    ): ?PlatformFeeEntry {
        $currency = Currency::from($fee->currency_code);
        $taken = $onProducts = Money::zero($currency);
        $entries = PlatformFeeEntry::query()->where('platform_fee_id', $fee->id)->where('track', $track)->get();

        foreach ($entries as $entry) {
            $back = $entry->type === PlatformFeeEntry::REFUNDED;
            $taken = $taken->plus($entry->signedAmount());
            $onProducts = $onProducts->plus($back ? $entry->base_amount->negated() : $entry->base_amount);
        }

        $difference = $stands->minus($taken);

        if ($difference->isZero()) {
            return null;
        }

        /** @var PlatformFeeEntry $entry */
        $entry = PlatformFeeEntry::create([
            'platform_fee_id' => $fee->id,
            'category' => $fee->categoryFor($paymentMethod),
            'track' => $track,
            'type' => $difference->isPositive() ? PlatformFeeEntry::COLLECTED : PlatformFeeEntry::REFUNDED,
            'cause' => $cause,
            'currency_code' => $currency->value,
            'percent' => $fee->percentFor($paymentMethod),
            'base_amount' => $products->minus($onProducts)->absolute(),
            'amount' => $difference->absolute(),
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'wallet_transaction_id' => $walletTransactionId,
            'supplier_ledger_entry_id' => $supplierLedgerEntryId,
            'idempotency_key' => implode(':', ['platform-fee', $fee->public_id, $track, $entries->count() + 1]),
            'created_at' => CarbonImmutable::now(),
        ]);

        $payable = $fee->supplierPayable;

        $this->audit->handle(new AuditEntry(
            action: 'platform_fee.'.$entry->type,
            actorType: 'system',
            auditableType: PlatformFeeEntry::class,
            auditableId: $entry->id,
            before: ['taken' => $taken->toDecimal()],
            after: [
                ...($payable === null ? ['order' => $fee->order?->reference] : ['payable' => $payable->reference]),
                'category' => $entry->category->value,
                'percent' => $entry->percent,
                'products' => $products->toDecimal(),
                'amount' => $entry->amount->toDecimal(),
                'stands_at' => $stands->toDecimal(),
                'cause' => $cause,
                ...($payable === null ? ['wallet_transaction_id' => $walletTransactionId] : ['supplier_ledger_entry_id' => $supplierLedgerEntryId]),
            ],
            accountId: $fee->business_account_id ?? $fee->supplier_id,
            module: ($payable === null ? PermissionModule::Order : PermissionModule::SupplierPayable)->value,
        ));

        return $entry;
    }

    /** What has been taken and not given back, for the sale or one exchange of it. */
    public function taken(PlatformFee $fee, string $track = PlatformFeeEntry::SALE): Money
    {
        return PlatformFeeEntry::query()
            ->where('platform_fee_id', $fee->id)
            ->where('track', $track)
            ->get()
            ->reduce(fn (Money $sum, PlatformFeeEntry $entry): Money => $sum->plus($entry->signedAmount()), Money::zero(Currency::from($fee->currency_code)));
    }
}
