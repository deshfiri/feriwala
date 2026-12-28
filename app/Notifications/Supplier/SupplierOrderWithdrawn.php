<?php

namespace App\Notifications\Supplier;

use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;

/**
 * Banij no longer needs goods it asked a vendor for (D131, amended 2026-12-29): the vendor
 * is not to prepare them. It says neither whose order it was nor why it ended.
 */
class SupplierOrderWithdrawn extends SupplierLifecycleNotification
{
    public function __construct(
        protected readonly SupplierFulfilmentCommitment $commitment,
    ) {
        parent::__construct();
    }

    protected function eventKey(): string
    {
        return 'supplier.order_withdrawn';
    }

    protected function extra(): array
    {
        return [
            'reference' => $this->commitment->reference,
            'commitment_id' => $this->commitment->public_id,
            'quantity' => $this->commitment->quantity,
        ];
    }
}
