<?php

namespace App\Notifications\Supplier;

/**
 * Staff rejected the verification an active Vendor was asked for again (D114). The note is what staff told them.
 */
class SupplierReverificationRejected extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.reverification_rejected';
    }

    /** Straight to the verification they owe. */
    protected function mailButton(): ?array
    {
        return [__('supplier.mail.open_panel'), route('supplier.kyc.create')];
    }
}
