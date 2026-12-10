<?php

namespace App\Notifications\Supplier;

/**
 * A verified KYC document is about to expire, or has expired: the Supplier
 * needs to send a current copy before it lapses.
 */
class SupplierDocumentExpiring extends SupplierLifecycleNotification
{
    public function __construct(
        public readonly string $document,
        public readonly string $expiresOn,
        public readonly bool $expired = false,
    ) {
        parent::__construct(__($expired ? 'supplier.mail.document_expired' : 'supplier.mail.document_expiring', [
            'document' => $document,
            'date' => $expiresOn,
        ]));
    }

    protected function eventKey(): string
    {
        return $this->expired ? 'supplier.document_expired' : 'supplier.document_expiring';
    }

    protected function mailButton(): ?array
    {
        return [__('supplier.mail.open_kyc'), route('supplier.kyc.create')];
    }

    protected function extra(): array
    {
        return ['document' => $this->document, 'expires_on' => $this->expiresOn];
    }
}
