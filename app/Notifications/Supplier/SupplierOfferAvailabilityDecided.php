<?php

namespace App\Notifications\Supplier;

use App\Domain\Supplier\Models\SupplierOffer;

/**
 * Banij answered a vendor's request to make a product available again (D131):
 * approved, so it takes orders and stock again, or refused, with the reason.
 */
class SupplierOfferAvailabilityDecided extends SupplierLifecycleNotification
{
    public function __construct(
        protected readonly SupplierOffer $offer,
        protected readonly bool $approved,
        ?string $reason = null,
    ) {
        parent::__construct($reason);
    }

    protected function eventKey(): string
    {
        return $this->approved ? 'supplier.availability_approved' : 'supplier.availability_refused';
    }

    protected function extra(): array
    {
        return [
            'offer_id' => $this->offer->public_id,
            'reference' => $this->offer->reference,
        ];
    }
}
