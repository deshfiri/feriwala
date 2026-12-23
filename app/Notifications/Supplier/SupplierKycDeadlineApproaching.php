<?php

namespace App\Notifications\Supplier;

/**
 * The deadline for a verification an active Vendor was asked for again is near (D114). The note says how many days are left.
 */
class SupplierKycDeadlineApproaching extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.kyc_deadline_approaching';
    }

    /** Straight to the verification they owe. */
    protected function mailButton(): ?array
    {
        return [__('supplier.mail.open_panel'), route('supplier.kyc.create')];
    }
}
