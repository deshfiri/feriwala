<?php

namespace App\Domain\StoreUpdate\Enums;

/** How one version went at one store. */
enum StoreUpdateStatus: string
{
    case Waiting = 'waiting';
    /** Told to look; has not answered yet. */
    case Asked = 'asked';
    case Working = 'working';
    case Updated = 'updated';
    case Failed = 'failed';
    /** The store is back on the version it had. */
    case RolledBack = 'rolled_back';
    /** Left alone on purpose: its files were changed, or it was closed. */
    case Skipped = 'skipped';
    /** It cannot update itself where it is hosted. */
    case Manual = 'manual';
    case Unreachable = 'unreachable';

    public function isFinished(): bool
    {
        return ! in_array($this, [self::Waiting, self::Asked, self::Working], true);
    }

    /** Whether it speaks against the version itself. */
    public function isTrouble(): bool
    {
        return in_array($this, [self::Failed, self::RolledBack], true);
    }

    public function canTryAgain(): bool
    {
        return in_array($this, [self::Failed, self::RolledBack, self::Skipped, self::Manual, self::Unreachable], true);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Updated => 'success',
            self::Asked, self::Working => 'info',
            self::Failed => 'danger',
            self::RolledBack, self::Skipped, self::Manual, self::Unreachable => 'warning',
            self::Waiting => 'neutral',
        };
    }
}
