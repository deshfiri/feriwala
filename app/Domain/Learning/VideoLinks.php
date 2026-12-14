<?php

namespace App\Domain\Learning;

use App\Domain\Learning\Enums\LearningVideoSource;

/**
 * Reading a learning video's link (decided 2026-12-14, more sources
 * 2026-12-15): which provider it is, the provider's own id, the address its
 * player embeds, a thumbnail where one needs no request, and whether a file
 * link is a private one into an R2 bucket. Anything not recognised is null,
 * never guessed.
 */
class VideoLinks
{
    /** Images a thumbnail may be. */
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public const THUMBNAIL_MAX_BYTES = 5 * 1024 * 1024;

    /** What a file link may end in: a single video file, or an HLS playlist. */
    public const FILE_EXTENSIONS = ['mp4', 'm4v', 'webm', 'mov', 'm3u8'];

    protected const GUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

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

    /** Bunny Stream's "library/video" from its embed or play link. */
    public static function bunnyId(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        if (in_array($host, ['iframe.mediadelivery.net', 'player.mediadelivery.net'], true)
            && preg_match('#^/(?:embed|play)/(\d{1,12})/('.self::GUID.')(?:/|$)#i', $path, $match) === 1) {
            return $match[1].'/'.strtolower($match[2]);
        }

        return null;
    }

    public static function bunnyEmbedUrl(string $id): string
    {
        return 'https://iframe.mediadelivery.net/embed/'.$id;
    }

    /**
     * Cloudflare Stream's id for a video (32 letters and digits), from the id
     * itself or any of its links, with the account's own subdomain when the
     * link has one.
     *
     * @return array{id: string, customer: string|null}|null
     */
    public static function cloudflareStream(string $input): ?array
    {
        $input = trim($input);

        if (preg_match('/^[0-9a-f]{32}$/i', $input) === 1) {
            return ['id' => strtolower($input), 'customer' => null];
        }

        $parts = parse_url($input);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $customer = preg_match('/^customer-([a-z0-9]{6,40})\.cloudflarestream\.com$/', $host, $match) === 1 ? $match[1] : null;
        $known = $customer !== null || in_array($host, [
            'iframe.videodelivery.net', 'videodelivery.net', 'watch.videodelivery.net',
            'iframe.cloudflarestream.com', 'watch.cloudflarestream.com', 'embed.cloudflarestream.com',
        ], true);

        if ($known && ($parts['scheme'] ?? '') === 'https'
            && preg_match('#/([0-9a-f]{32})(?:/|$)#i', (string) ($parts['path'] ?? ''), $id) === 1) {
            return ['id' => strtolower($id[1]), 'customer' => $customer];
        }

        return null;
    }

    public static function cloudflareEmbedUrl(string $id, ?string $customer): string
    {
        return $customer === null
            ? 'https://iframe.videodelivery.net/'.$id
            : 'https://customer-'.$customer.'.cloudflarestream.com/'.$id.'/iframe';
    }

    /** Cloudflare Stream's own picture of the video, at the height asked for. */
    public static function cloudflareThumbnail(string $id, ?string $customer, int $height = 360): string
    {
        $host = $customer === null ? 'https://videodelivery.net' : 'https://customer-'.$customer.'.cloudflarestream.com';

        return $host.'/'.$id.'/thumbnails/thumbnail.jpg?time=2s&height='.$height;
    }

    /** An https link to a video file or an HLS playlist, judged by how its path ends. */
    public static function isFileLink(string $url): bool
    {
        $parts = parse_url(trim($url));

        return ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && in_array(strtolower(pathinfo((string) ($parts['path'] ?? ''), PATHINFO_EXTENSION)), self::FILE_EXTENSIONS, true);
    }

    public static function isHls(string $url): bool
    {
        return strtolower(pathinfo((string) parse_url(trim($url), PHP_URL_PATH), PATHINFO_EXTENSION)) === 'm3u8';
    }

    /**
     * A link into an R2 bucket through R2's own API address, which is private:
     * it plays only through a link signed with the bucket's keys. Null for any
     * other link — a bucket's public r2.dev or custom-domain address plays as
     * it is.
     *
     * @return array{bucket: string, key: string}|null
     */
    public static function privateR2(string $url): ?array
    {
        $parts = parse_url(trim($url));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (preg_match('/^(?:([a-z0-9][a-z0-9.-]{1,62})\.)?[0-9a-f]{32}\.(?:[a-z]+\.)?r2\.cloudflarestorage\.com$/', $host, $match) !== 1) {
            return null;
        }

        $path = rawurldecode(ltrim((string) ($parts['path'] ?? ''), '/'));
        [$bucket, $key] = ($match[1] ?? '') !== '' ? [$match[1], $path] : array_pad(explode('/', $path, 2), 2, '');

        return $bucket !== '' && $key !== '' ? ['bucket' => $bucket, 'key' => $key] : null;
    }

    /** The provider's id for a link of that source; null when the link is not one of it, or the source has none. */
    public static function providerId(LearningVideoSource $source, ?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        return match ($source) {
            LearningVideoSource::Youtube => self::youtubeId($url),
            LearningVideoSource::Vimeo => self::vimeoId($url),
            LearningVideoSource::Bunny => self::bunnyId($url),
            LearningVideoSource::CloudflareStream => self::cloudflareStream($url)['id'] ?? null,
            LearningVideoSource::R2, LearningVideoSource::Url => null,
        };
    }

    /** YouTube's own 16:9 thumbnail, which needs no request to find. */
    public static function youtubeThumbnail(string $id): string
    {
        return 'https://i.ytimg.com/vi/'.$id.'/mqdefault.jpg';
    }
}
