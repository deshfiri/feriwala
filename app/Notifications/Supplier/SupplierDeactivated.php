<?php

namespace App\Notifications\Supplier;

class SupplierDeactivated extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.deactivated';
    }
}
