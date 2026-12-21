<?php

namespace App\Domain\ContentLibrary;

/**
 * What the Content Library takes as a file, and where its files are kept.
 *
 * Only what a browser may be handed safely: SVG is left out because it can carry
 * script, and nothing that runs is taken. A file is judged by its own bytes, never
 * by its name.
 *
 * They are public files with names nobody can guess, as product pictures are: a
 * Partner's browser plays and saves them straight from Cloudflare R2. Who is
 * given such an address is decided on every request.
 */
class ContentFiles
{
    public const PURPOSE = 'content-library';

    public const THUMBNAIL_PURPOSE = 'content-library-thumb';

    public const ARCHIVE_PURPOSE = 'content-library-zip';

    /**
     * What cameras, phones and design programs make, whether or not every browser
     * can show it: one it cannot is still saved and downloaded as it was sent.
     *
     * @var list<string>
     */
    public const IMAGE_TYPES = [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif',
        'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence', 'image/bmp', 'image/x-ms-bmp', 'image/tiff',
    ];

    /** @var list<string> */
    public const VIDEO_TYPES = [
        'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime',
        'video/x-m4v', 'video/x-matroska', 'video/matroska', 'video/x-msvideo', 'video/vnd.avi', 'video/x-ms-asf', 'video/x-ms-wmv', 'video/3gpp', 'video/3gpp2', 'video/mpeg',
    ];

    /**
     * The ending of a kind whose usual one says something else to people.
     *
     * @var array<string, string>
     */
    public const EXTENSIONS = ['video/matroska' => 'mkv', 'video/vnd.avi' => 'avi', 'video/x-ms-asf' => 'wmv', 'video/mpeg' => 'mpg', 'image/heic-sequence' => 'heic', 'image/heif-sequence' => 'heif', 'image/x-ms-bmp' => 'bmp'];

    /** @var list<string> */
    public const DOCUMENT_TYPES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** A thumbnail is drawn small in the browser; this is far more than it comes to. */
    public const THUMBNAIL_MAX_BYTES = 2 * 1024 * 1024;

    public const THUMBNAIL_SIDE = 480;

    /** The most one file may be when it is read back through the server in one piece. */
    public const ONE_PIECE_MEGABYTES = 1024;

    /** @return list<string> */
    public static function types(): array
    {
        return [...self::IMAGE_TYPES, ...self::VIDEO_TYPES, ...self::DOCUMENT_TYPES];
    }

    public static function maxBytes(): int
    {
        return (int) config('content_library.max_file_megabytes') * 1024 * 1024;
    }

    /** What the upload route's `direct-uploads` middleware takes, in MB. */
    public static function onePieceMegabytes(): int
    {
        return min(self::ONE_PIECE_MEGABYTES, (int) config('content_library.max_file_megabytes'));
    }

    /**
     * The embeddable address of a YouTube or Vimeo link, or null for any other,
     * which is opened instead of being framed.
     */
    public static function embedUrl(string $url): ?string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = preg_replace('/^www\./', '', $host) ?? $host;
        $path = (string) ($parts['path'] ?? '');

        if (in_array($host, ['youtube.com', 'm.youtube.com'], true)) {
            parse_str((string) ($parts['query'] ?? ''), $query);
            $id = $query['v'] ?? null;

            if ($id === null && preg_match('#^/(?:embed|shorts)/([A-Za-z0-9_-]{6,20})#', $path, $match) === 1) {
                $id = $match[1];
            }

            return is_string($id) && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id) === 1
                ? 'https://www.youtube-nocookie.com/embed/'.$id
                : null;
        }

        if ($host === 'youtu.be' && preg_match('#^/([A-Za-z0-9_-]{6,20})$#', $path, $match) === 1) {
            return 'https://www.youtube-nocookie.com/embed/'.$match[1];
        }

        if ($host === 'vimeo.com' && preg_match('#^/(\d{5,12})$#', $path, $match) === 1) {
            return 'https://player.vimeo.com/video/'.$match[1];
        }

        return null;
    }
}
