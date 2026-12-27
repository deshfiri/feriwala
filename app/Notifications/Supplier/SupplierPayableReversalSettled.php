<?php

namespace App\Notifications\Supplier;

use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPayableReversal;
use App\Support\Money\Money;

/**
 * Units came off a payable Banij had already paid, and the wallet was debited for them
 * (D25, P13-25's settlement side). Sent only when the reversal actually touched the
 * wallet: units off a payable that was never paid move no money.
 *
 * The Platform fee on them was given back first (D140), so what the units cost the vendor
 * is `debited` and `recovery_recorded` less `platform_fee_returned`.
 */
class SupplierPayableReversalSettled extends SupplierLifecycleNotification
{
    public function __construct(
        protected readonly SupplierPayable $payable,
        protected readonly SupplierPayableReversal $reversal,
        protected readonly Money $debited,
        protected readonly Money $recorded,
        protected readonly Money $feeReturned,
    ) {
        parent::__construct();
    }

    protected function eventKey(): string
    {
        return 'supplier.payable_reversal_settled';
    }

    protected function extra(): array
    {
        return [
            'payable_reference' => $this->payable->reference,
            'payable_id' => $this->payable->public_id,
            'reversal_id' => $this->reversal->public_id,
            'debited' => $this->debited->jsonSerialize(),
            'recovery_recorded' => $this->recorded->jsonSerialize(),
            'platform_fee_returned' => $this->feeReturned->jsonSerialize(),
        ];
    }
}
