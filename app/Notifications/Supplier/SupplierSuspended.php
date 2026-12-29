<?php

namespace App\Notifications\Supplier;

use Carbon\CarbonImmutable;

class SupplierSuspended extends SupplierLifecycleNotification
{
    public function __construct(
        ?string $note = null,
        /** When it ends by itself (D149); null until it is lifted. */
        public readonly ?CarbonImmutable $until = null,
    ) {
        parent::__construct($note);
    }

    protected function eventKey(): string
    {
        return 'supplier.suspended';
    }

    protected function extra(): array
    {
        // `??`: one queued before D149 carries none.
        return ['suspended_until' => ($this->until ?? null)?->toIso8601String()];
    }
}
