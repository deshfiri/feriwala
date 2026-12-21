<?php

namespace App\Domain\ContentLibrary\Enums;

use App\Support\StateMachine\TransitionableState;

/** Where a release, and each item in it, stands. Only `published` reaches a Partner. */
enum ContentStatus: string implements TransitionableState
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Published = 'published';
    case Unpublished = 'unpublished';

    /**
     * What has been out is unpublished and published again, and never a draft again: it
     * has its number and its date.
     *
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::Draft => [self::Scheduled, self::Published],
            self::Scheduled => [self::Draft, self::Published],
            self::Published => [self::Unpublished],
            self::Unpublished => [self::Published],
        };
    }

    public function label(): string
    {
        return (string) __('content_library.status.'.$this->value);
    }

    public function isTerminal(): bool
    {
        return false;
    }

    /** Not out yet, so it can still be put together in the upload form. */
    public function isWaiting(): bool
    {
        return $this === self::Draft || $this === self::Scheduled;
    }
}
