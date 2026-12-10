<?php

namespace App\Notifications\Supplier;

/**
 * Banij staff opened a Supplier account for this business. Says how to sign
 * in, never what the password is: that is handed over in person or set
 * through the separate set-password link.
 */
class SupplierAccountCreated extends SupplierLifecycleNotification
{
    protected function eventKey(): string
    {
        return 'supplier.account_created';
    }

    protected function mailButton(): ?array
    {
        return [__('supplier.mail.sign_in'), route('supplier.login')];
    }
}
