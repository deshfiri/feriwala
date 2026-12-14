<?php

namespace App\Domain\Learning\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Where a learning video plays from (decided 2026-12-14): a YouTube or Vimeo
 * link, a file uploaded to Banij's own storage (Cloudflare R2 when it is set
 * up), or a direct link to a video file.
 */
enum LearningVideoSource: string
{
    use HasTranslatedLabel;

    case Youtube = 'youtube';

    case Vimeo = 'vimeo';

    case Upload = 'upload';

    case Url = 'url';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $source) => $source->value, self::cases());
    }

    /** A link staff paste, rather than a file they upload. */
    public function isLink(): bool
    {
        return $this !== self::Upload;
    }

    protected static function statusLabelGroup(): string
    {
        return 'learning_source';
    }
}
