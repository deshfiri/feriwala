<?php

namespace App\Domain\Learning\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Where a learning video stands (decided 2026-12-14). Partners see only a
 * published video whose publication time has come, in a category that is on.
 */
enum LearningVideoStatus: string
{
    use HasTranslatedLabel;

    case Draft = 'draft';

    /** Published by the minute sweep when its publication time comes. */
    case Scheduled = 'scheduled';

    case Published = 'published';

    /** Taken down after it was published; kept, with its views and progress. */
    case Unpublished = 'unpublished';

    case Archived = 'archived';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $status) => $status->value, self::cases());
    }

    public function tone(): string
    {
        return match ($this) {
            self::Published => 'success',
            self::Scheduled => 'info',
            self::Draft => 'neutral',
            self::Unpublished => 'warning',
            self::Archived => 'neutral',
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'learning_video';
    }
}
