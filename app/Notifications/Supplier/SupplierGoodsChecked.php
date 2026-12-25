<?php

namespace App\Notifications\Supplier;

use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierGoodsReceipt;

/**
 * Banij checked the goods a vendor handed over (D131): how many it approved,
 * and the order it is about.
 */
class SupplierGoodsChecked extends SupplierLifecycleNotification
{
    public function __construct(
        protected readonly SupplierFulfilmentCommitment $commitment,
        protected readonly SupplierGoodsReceipt $receipt,
    ) {
        parent::__construct($receipt->note);
    }

    protected function eventKey(): string
    {
        return $this->receipt->approved_quantity > 0 ? 'supplier.goods_approved' : 'supplier.goods_rejected';
    }

    protected function extra(): array
    {
        return [
            'reference' => $this->commitment->reference,
            'commitment_id' => $this->commitment->public_id,
            'approved' => $this->receipt->approved_quantity,
            'ordered' => $this->commitment->quantity,
        ];
    }
}
