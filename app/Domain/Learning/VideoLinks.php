<?php

namespace App\Domain\Learning;

use App\Domain\Learning\Enums\LearningVideoSource;

/**
 * Reading a learning video's link (decided 2026-12-14): which provider it is,
 * the provider's own id, the address its player embeds, and — for YouTube,
 * which needs no request — its thumbnail. Anything not recognised is null,
 * never guessed.
 */
class VideoLinks
{
    /** Video file types a browser plays itself, for a direct link or an upload. */
    public const VIDEO_TYPES = ['video/mp4', 'video/webm', 'video/ogg', 'video/quicktime'];

    /** Images a thumbnail may be. */
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public const THUMBNAIL_MAX_BYTES = 5 * 1024 * 1024;

    public static function youtubeId(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $host = preg_replace('/^(www\.|m\.)/', '', strtolower((string) ($parts['host'] ?? ''))) ?? '';
        $path = (string) ($parts['path'] ?? '');

        if (in_array($host, ['youtube.com', 'youtube-nocookie.com'], true)) {
            parse_str((string) ($parts['query'] ?? ''), $query);
            $id = $query['v'] ?? null;

            if (! is_string($id) && preg_match('#^/(?:embed|shorts|live|v)/([A-Za-z0-9_-]{6,20})#', $path, $match) === 1) {
                $id = $match[1];
            }

            return is_string($id) && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id) === 1 ? $id : null;
        }

        if ($host === 'youtu.be' && preg_match('#^/([A-Za-z0-9_-]{6,20})#', $path, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    public static function vimeoId(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $host = preg_replace('/^www\./', '', strtolower((string) ($parts['host'] ?? ''))) ?? '';
        $path = (string) ($parts['path'] ?? '');

        if (in_array($host, ['vimeo.com', 'player.vimeo.com'], true)
            && preg_match('#^/(?:video/)?(\d{5,12})(?:/|$)#', $path, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /** The provider's id for a link of that source; null for a source with none. */
    public static function providerId(LearningVideoSource $source, ?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        return match ($source) {
            LearningVideoSource::Youtube => self::youtubeId($url),
            LearningVideoSource::Vimeo => self::vimeoId($url),
            default => null,
        };
    }

    /** YouTube's own 16:9 thumbnail, which needs no request to find. */
    public static function youtubeThumbnail(string $id): string
    {
        return 'https://i.ytimg.com/vi/'.$id.'/mqdefault.jpg';
    }

    /** A direct link the browser can play: https, to a file. */
    public static function isPlayableLink(string $url): bool
    {
        $parts = parse_url(trim($url));

        return ($parts['scheme'] ?? null) === 'https' && is_string($parts['host'] ?? null) && ($parts['path'] ?? '') !== '';
    }
}
