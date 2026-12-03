<?php

namespace App\Domain\StoreUpdate\Enums;

/** Where sending one version out has got to. */
enum RolloutStatus: string
{
    /** Only at the test store. */
    case Testing = 'testing';
    case Running = 'running';
    /** Somebody paused it. */
    case Paused = 'paused';
    /** Too many stores had trouble: it stopped by itself. */
    case Stopped = 'stopped';
    /** Every updated store is going back. */
    case GoingBack = 'going_back';
    case Done = 'done';
    case Cancelled = 'cancelled';
    case WentBack = 'went_back';

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Testing, self::Running, self::Paused, self::Stopped, self::GoingBack];
    }

    /** Whether stores that have not begun may begin. */
    public function begins(): bool
    {
        return in_array($this, [self::Testing, self::Running, self::GoingBack], true);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Testing, self::Running, self::GoingBack => 'info',
            self::Paused => 'warning',
            self::Stopped => 'danger',
            self::Done => 'success',
            self::Cancelled, self::WentBack => 'neutral',
        };
    }
}
