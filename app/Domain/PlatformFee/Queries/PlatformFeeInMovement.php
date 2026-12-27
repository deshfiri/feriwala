<?php

namespace App\Domain\PlatformFee\Queries;

use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Wallet\Enums\LedgerDirection;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Support\Money\Money;

/**
 * How much of a movement in a business's wallet is the Platform fee of a wholesale order
 * (D140), for the movement's own page and for the app: what the wallet paid carries it,
 * and what an order gives back carries its part of it.
 *
 * Read from what was kept with the money. A payment's own lines, so when a gateway paid
 * the rest this is the wallet's share; a refund's, the fee's own entry. The fee on a
 * Partner's sale is taken before their profit is paid, so no movement holds one.
 */
class PlatformFeeInMovement
{
    public function of(WalletTransaction $movement): ?Money
    {
        return $movement->direction === LedgerDirection::Debit
            ? PaymentAllocation::query()
                ->where('payment_id', $movement->payment_id)
                ->where('type', AllocationType::PlatformFee->value)
                ->first()?->amount
            : PlatformFeeEntry::query()
                ->where('wallet_transaction_id', $movement->id)
                ->where('category', PlatformFeeCategory::Wholesale->value)
                ->where('type', PlatformFeeEntry::REFUNDED)
                ->first()?->amount;
    }
}
