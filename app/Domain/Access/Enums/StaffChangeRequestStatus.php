<?php

namespace App\Domain\Access\Enums;

use App\Support\StateMachine\TransitionableState;

enum StaffChangeRequestStatus: string implements TransitionableState
{
    case Pending = 'pending';

    /** Approved by the subject, and carried out in the same transaction. */
    case Approved = 'approved';

    case Rejected = 'rejected';

    /** Taken back by the Super Admin who asked. */
    case Withdrawn = 'withdrawn';

    /** Not decided in time. */
    case Expired = 'expired';

    /**
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::Pending => [self::Approved, self::Rejected, self::Withdrawn, self::Expired],
            default => [],
        };
    }

    public function label(): string
    {
        return __('access.requests.status.'.$this->value);
    }

    public function isTerminal(): bool
    {
        return $this !== self::Pending;
    }
}
