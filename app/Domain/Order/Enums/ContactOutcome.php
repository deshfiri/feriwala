<?php

namespace App\Domain\Order\Enums;

/**
 * What came of one attempt to reach an order's customer (D59).
 */
enum ContactOutcome: string
{
    case Reached = 'reached';
    case NoAnswer = 'no_answer';
    case Busy = 'busy';
    case SwitchedOff = 'switched_off';
    case WrongNumber = 'wrong_number';
    case LeftMessage = 'left_message';

    /** Whether staff actually spoke or wrote with the customer. */
    public function reached(): bool
    {
        return $this === self::Reached;
    }

    /** The pill tone a list shows it in. */
    public function tone(): string
    {
        return match ($this) {
            self::Reached => 'success',
            self::WrongNumber => 'danger',
            self::LeftMessage => 'info',
            default => 'warning',
        };
    }
}
