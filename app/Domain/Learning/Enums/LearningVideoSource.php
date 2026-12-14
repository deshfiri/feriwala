<?php

namespace App\Domain\Learning\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Where a learning video plays from (decided 2026-12-15, replacing the
 * YouTube/Vimeo-only choice of the day before; no file is ever uploaded to
 * Banij for one):
 *
 *   - YouTube, Vimeo, Bunny Stream and Cloudflare Stream play in the
 *     provider's own player, with its own speed and fullscreen controls;
 *   - a Cloudflare R2 link or another MP4/HLS link plays in the browser's
 *     player, with Banij's speed control. A link into Banij's own R2 bucket
 *     stays private: it plays through short-lived signed links.
 */
enum LearningVideoSource: string
{
    use HasTranslatedLabel;

    case Youtube = 'youtube';

    case Vimeo = 'vimeo';

    case Bunny = 'bunny';

    case CloudflareStream = 'cloudflare_stream';

    case R2 = 'r2';

    case Url = 'url';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $source) => $source->value, self::cases());
    }

    /** Played in the provider's own player, by the provider's id for the video. */
    public function isEmbed(): bool
    {
        return in_array($this, [self::Youtube, self::Vimeo, self::Bunny, self::CloudflareStream], true);
    }

    protected static function statusLabelGroup(): string
    {
        return 'learning_source';
    }
}
