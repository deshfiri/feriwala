<?php

namespace App\Domain\Storage;

use App\Domain\Storage\Data\DirectUpload;
use Illuminate\Http\UploadedFile;

/**
 * How large an upload may be: Banij's own limit for that kind of file, and for a
 * file that comes through this server also what PHP will take. A file the browser
 * put in Cloudflare R2 itself never meets PHP's limits (D73).
 */
final class UploadLimit
{
    /** The limit a file is judged by. With no file, the one for an upload through the server. */
    public static function for(int $most, ?UploadedFile $file = null): int
    {
        return $file instanceof DirectUpload ? $most : min($most, self::throughServer());
    }

    /** The limit a page of the panels tells people. Not for the mobile app, whose files come through the server. */
    public static function shown(int $most): int
    {
        return app(DirectUploads::class)->isReady() ? $most : self::for($most);
    }

    /**
     * What PHP itself accepts in one upload: the smaller of the file and the
     * whole-request limits. Zero in either means that one is unlimited.
     */
    public static function throughServer(): int
    {
        $limits = array_filter([
            self::bytes((string) ini_get('upload_max_filesize')),
            self::bytes((string) ini_get('post_max_size')),
        ], fn (int $bytes) => $bytes > 0);

        return $limits === [] ? PHP_INT_MAX : min($limits);
    }

    /** "8M" and the like, as php.ini writes them. */
    private static function bytes(string $value): int
    {
        $value = trim($value);

        return (int) $value * match (strtolower(substr($value, -1))) {
            'g' => 1024 * 1024 * 1024,
            'm' => 1024 * 1024,
            'k' => 1024,
            default => 1,
        };
    }
}
