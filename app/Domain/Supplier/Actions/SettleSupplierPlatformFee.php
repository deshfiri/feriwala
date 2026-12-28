<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\PlatformFee\Actions\SettlePlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Supplier\Data\SupplierPostingContext;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPayableReversal;
use App\Domain\Supplier\Models\SupplierWallet;
use App\Domain\Supplier\SupplierWalletService;
use Carbon\CarbonImmutable;

/**
 * Bring the Platform fee on a vendor's payable to what its goods come to now (D140).
 *
 * Taken when Banij pays the payable, out of the money it has just credited, as a wallet
 * entry of its own; from then on the payable keeps that rate. Its share is given back
 * when units come off a payable already paid. Charged nowhere else: not when a product is
 * added or stock is sent in, and not again when the vendor withdraws.
 *
 * Call it in the transaction that moves the goods' money, holding the lock on the
 * payable: on payment **after** the credit, and on a claim **before** the debit, so what
 * the vendor is left owing is never more than it is. Asking twice moves nothing the
 * second time.
 */
class SettleSupplierPlatformFee
{
    public function __construct(
        protected PlatformFeeTerms $terms,
        protected SettlePlatformFee $settle,
        protected SupplierWalletService $wallets,
    ) {}

    /**
     * @param  SupplierPayableReversal|null  $reversal  the units that came off, when that is why
     * @return PlatformFeeEntry|null null when there is nothing to take or give back
     */
    public function handle(SupplierPayable $payable, SupplierWallet $wallet, ?SupplierPayableReversal $reversal = null): ?PlatformFeeEntry
    {
        $fee = $this->terms->ofPayable($payable);

        if ($fee === null) {
            return null;
        }

        $goods = $payable->netAmount();
        $stands = $goods->percentage($fee->percent);

        // Kept at 0% as well: that is what it was paid under, whatever is set later.
        if (! $fee->exists) {
            $fee->forceFill(['base_amount' => $goods, 'amount' => $stands, 'created_at' => CarbonImmutable::now()])->save();
        }

        $difference = $stands->minus($this->settle->taken($fee));

        if ($difference->isZero()) {
            return null;
        }

        $context = new SupplierPostingContext(
            source: 'platform_fee',
            description: ($difference->isPositive() ? 'Platform fee for payable ' : 'Platform fee given back for payable ').$payable->reference,
            idempotencyKey: implode(':', ['supplier-platform-fee', $payable->public_id, $fee->entries()->count() + 1]),
            supplierPayableId: $payable->id,
            supplierPayableReversalId: $reversal?->id,
        );

        $entry = $difference->isPositive()
            ? $this->wallets->debitPlatformFee($wallet, $difference, $context)
            : $this->wallets->refundPlatformFee($wallet, $difference->absolute(), $context);

        return $this->settle->handle(
            fee: $fee,
            paymentMethod: null,
            products: $goods,
            stands: $stands,
            cause: $reversal === null ? PlatformFeeEntry::SETTLED : PlatformFeeEntry::RETURNED,
            subject: $reversal ?? $payable,
            supplierLedgerEntryId: $entry->id,
        );
    }
}
