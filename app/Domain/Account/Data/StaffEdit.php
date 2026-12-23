<?php

namespace App\Domain\Account\Data;

use App\Models\User;
use InvalidArgumentException;

/**
 * Banij staff changing a partner's application on their behalf (D117): who,
 * and why. The change goes through the partner's own save, to the same
 * records, so nothing is copied; it is audited as the staff member's, with
 * the reason.
 */
final readonly class StaffEdit
{
    public function __construct(
        public User $by,
        public string $reason,
    ) {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A change by Banij needs a reason on record.');
        }
    }
}
