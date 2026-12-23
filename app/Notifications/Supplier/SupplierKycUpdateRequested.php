<?php

namespace App\Notifications\Supplier;

/**
 * Banij asks an active Vendor to verify part of their KYC again (D114). The note is what they are asked for.
 */
class SupplierKycUpdateRequested extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.kyc_update_requested';
    }

    /** Straight to the verification they are asked for. */
    protected function mailButton(): ?array
    {
        return [__('supplier.mail.open_panel'), route('supplier.kyc.create')];
    }
}
