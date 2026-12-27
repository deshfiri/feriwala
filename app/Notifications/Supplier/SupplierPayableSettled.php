<?php

namespace App\Notifications\Supplier;

use App\Domain\Supplier\Models\SupplierPayable;
use App\Support\Money\Money;

/**
 * Banij paid a payable into the vendor's wallet (D25, D131): what reached the wallet,
 * after the Platform fee where there is one (D140).
 */
class SupplierPayableSettled extends SupplierLifecycleNotification
{
    public function __construct(
        protected readonly SupplierPayable $payable,
        protected readonly Money $goods,
        protected readonly Money $platformFee,
    ) {
        parent::__construct();
    }

    protected function eventKey(): string
    {
        return 'supplier.payable_settled';
    }

    protected function extra(): array
    {
        return [
            'payable_reference' => $this->payable->reference,
            'payable_id' => $this->payable->public_id,
            'settlement_reference' => $this->payable->settlement_reference,
            'amount' => $this->goods->minus($this->platformFee)->jsonSerialize(),
            'goods_amount' => $this->goods->jsonSerialize(),
            'platform_fee' => $this->platformFee->jsonSerialize(),
        ];
    }
}
