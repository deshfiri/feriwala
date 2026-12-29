<?php

namespace App\Notifications\Supplier;

/** Their suspension now ends at another time, or no longer by itself (D149). */
class SupplierSuspensionChanged extends SupplierSuspended
{
    protected function eventKey(): string
    {
        return 'supplier.suspension_changed';
    }
}
