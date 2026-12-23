<?php

namespace App\Notifications\Supplier;

/**
 * Staff approved the verification an active Vendor was asked for again (D114).
 */
class SupplierReverified extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.reverified';
    }
}
