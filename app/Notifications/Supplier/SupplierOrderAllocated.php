<?php

namespace App\Notifications\Supplier;

use App\Domain\Supplier\Models\SupplierPayable;

/**
 * Banij gave the vendor an order line to supply (D131): checkout chose its
 * offer, or staff allocated the line to it. Sent once per line, when its
 * payable is first accrued, and opens the allocated order.
 */
class SupplierOrderAllocated extends SupplierLifecycleNotification
{
    public function __construct(protected readonly SupplierPayable $payable)
    {
        parent::__construct();
    }

    protected function eventKey(): string
    {
        return 'supplier.order_allocated';
    }

    protected function extra(): array
    {
        // A stock order Banij placed for its own warehouse opens the vendor order itself (D131).
        if ($this->payable->orderItem === null) {
            return [
                'reference' => $this->payable->stockOrder?->reference,
                'commitment_id' => $this->payable->stockOrder?->public_id,
                'quantity' => $this->payable->quantity,
            ];
        }

        return [
            'reference' => $this->payable->order?->reference,
            'item_id' => $this->payable->orderItem->public_id,
            'quantity' => $this->payable->quantity,
        ];
    }
}
