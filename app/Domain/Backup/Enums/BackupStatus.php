<?php

namespace App\Domain\Backup\Enums;

use App\Support\StateMachine\TransitionableState;

enum BackupStatus: string implements TransitionableState
{
    case Waiting = 'waiting';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';

    /**
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::Waiting => [self::Running, self::Failed],
            self::Running => [self::Done, self::Failed],
            self::Done, self::Failed => [],
        };
    }

    public function label(): string
    {
        return (string) __('backups.status.'.$this->value);
    }

    public function isTerminal(): bool
    {
        return $this === self::Done || $this === self::Failed;
    }
}
