<?php

namespace App\Domain\Order\Enums;

use App\Support\StateMachine\TransitionableState;

/**
 * Where an order a shopper began and did not place stands with the shop (D98).
 */
enum UnfinishedOrderStatus: string implements TransitionableState
{
    /** Nobody has been in touch. */
    case Waiting = 'waiting';

    /** The shop called or wrote, and may hear yet. */
    case Contacted = 'contacted';

    /** They ordered after all. */
    case Ordered = 'ordered';

    /** They do not want it. */
    case Dismissed = 'dismissed';

    /** @return array<int, self> */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::Waiting => [self::Contacted, self::Ordered, self::Dismissed],
            self::Contacted => [self::Ordered, self::Dismissed],
            // Put aside by mistake, or they came back.
            self::Dismissed => [self::Contacted, self::Ordered],
            self::Ordered => [],
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Ordered;
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Waiting, self::Contacted];
    }

    public function label(): string
    {
        return (string) __('unfinished_orders.status.'.$this->value);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Waiting => 'warning',
            self::Contacted => 'info',
            self::Ordered => 'success',
            self::Dismissed => 'neutral',
        };
    }
}
