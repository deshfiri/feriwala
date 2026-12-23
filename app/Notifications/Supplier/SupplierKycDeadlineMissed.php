<?php

namespace App\Notifications\Supplier;

/**
 * The deadline for a verification an active Vendor was asked for again has passed (D114).
 */
class SupplierKycDeadlineMissed extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.kyc_deadline_missed';
    }

    /** Straight to the verification they owe. */
    protected function mailButton(): ?array
    {
        return [__('supplier.mail.open_panel'), route('supplier.kyc.create')];
    }
}
