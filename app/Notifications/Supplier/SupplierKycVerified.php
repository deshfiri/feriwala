<?php

namespace App\Notifications\Supplier;

class SupplierKycVerified extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.kyc_verified';
    }
}
