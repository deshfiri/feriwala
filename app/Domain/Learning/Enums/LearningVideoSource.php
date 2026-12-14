<?php

namespace App\Domain\Learning\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Where a learning video is embedded from (decided 2026-12-14: "it will be
 * embed video"): YouTube or Vimeo, each in its own player, with its own
 * controls — speed and fullscreen included.
 */
enum LearningVideoSource: string
{
    use HasTranslatedLabel;

    case Youtube = 'youtube';

    case Vimeo = 'vimeo';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $source) => $source->value, self::cases());
    }

    protected static function statusLabelGroup(): string
    {
        return 'learning_source';
    }
}
