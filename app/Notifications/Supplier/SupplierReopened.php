<?php

namespace App\Notifications\Supplier;

class SupplierReopened extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.reopened';
    }
}
