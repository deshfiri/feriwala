<?php

namespace App\Notifications\Supplier;

/**
 * An active Vendor sent the verification they were asked for again (D114).
 */
class SupplierReverificationSubmitted extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.reverification_submitted';
    }
}
