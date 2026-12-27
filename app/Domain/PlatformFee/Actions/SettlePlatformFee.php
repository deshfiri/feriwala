<?php

namespace App\Domain\PlatformFee\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\PlatformFee\Data\PlatformFeePart;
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
 * less by it, or more, or taken it with an order's payment. Call it inside that
 * transaction. One fee is settled at a time: it is locked here, after everything else.
 */
class SettlePlatformFee
{
    public function __construct(protected RecordAuditLog $audit) {}

    /**
     * @param  string|null  $paymentMethod  how the sale is paid, which decides the rate; null for a vendor's and a wholesale order's
     * @param  Money  $products  what the fee is worked out on now; below zero for an exchange that costs less
     * @param  Money  $stands  what the fee comes to now; below zero likewise
     * @param  string  $cause  why it changed, for the record
     * @param  Model|null  $subject  what moved the money: a profit, a payable, an exchange, a payment, a refund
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
        PlatformFee::query()->whereKey($fee->id)->lockForUpdate()->value('id');

        $currency = Currency::from($fee->currency_code);
        [$taken, $onProducts, $count] = $this->standing($fee, $track);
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
            'idempotency_key' => implode(':', ['platform-fee', $fee->public_id, $track, $count + 1]),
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

    /**
     * Record the part of it a refund has just given back. The refund was asked for with
     * that part named and may be paid days later, so the part is what is taken off, and
     * never more than still stands.
     */
    public function giveBack(PlatformFeePart $part, string $cause, Model $refund, ?int $walletTransactionId = null): ?PlatformFeeEntry
    {
        PlatformFee::query()->whereKey($part->fee->id)->lockForUpdate()->value('id');

        $zero = Money::zero(Currency::from($part->fee->currency_code));
        [$taken, $onProducts] = $this->standing($part->fee);

        return $this->handle(
            fee: $part->fee,
            paymentMethod: $part->fee->payment_method,
            products: $onProducts->greaterThan($part->products) ? $onProducts->minus($part->products) : $zero,
            stands: $taken->greaterThan($part->amount) ? $taken->minus($part->amount) : $zero,
            cause: $cause,
            subject: $refund,
            walletTransactionId: $walletTransactionId,
        );
    }

    /** What has been taken and not given back, for the sale or one exchange of it. */
    public function taken(PlatformFee $fee, string $track = PlatformFeeEntry::SALE): Money
    {
        return $this->standing($fee, $track)[0];
    }

    /**
     * What has been taken and not given back, the products it is on, and how many entries
     * say so.
     *
     * @return array{0: Money, 1: Money, 2: int}
     */
    public function standing(PlatformFee $fee, string $track = PlatformFeeEntry::SALE): array
    {
        $taken = $onProducts = Money::zero(Currency::from($fee->currency_code));
        $entries = PlatformFeeEntry::query()->where('platform_fee_id', $fee->id)->where('track', $track)->get();

        foreach ($entries as $entry) {
            $taken = $taken->plus($entry->signedAmount());
            $onProducts = $onProducts->plus($entry->type === PlatformFeeEntry::REFUNDED ? $entry->base_amount->negated() : $entry->base_amount);
        }

        return [$taken, $onProducts, $entries->count()];
    }
}
