<?php

namespace App\Domain\Learning;

use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use App\Domain\Storage\R2StorageSettings;
use App\Integrations\Storage\R2Manager;
use Aws\S3\Exception\S3Exception;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Private learning videos in Cloudflare R2 (decided 2026-12-15): staff give the
 * link of a file in the bucket connected in Banij's Storage settings.
 *
 * The bucket has a public address too, which opens any file whose name is known
 * (D73). So a private video is never opened through a link to R2, not even a
 * signed one: that shows its name, and with it the video was open to anybody, for
 * good (found 2026-12-16). Instead it
 *
 *   - is moved to a name nobody can know or guess when it is saved
 *     ({@see hide()}), because staff name their files themselves;
 *   - is read through Banij, a part at a time ({@see part()}), by people who may
 *     see it. The name is never sent to a browser.
 */
class PrivateR2Videos
{
    /** Where they are kept, each under a name of its own. */
    public const FOLDER = 'learning-private';

    /**
     * The most of a video one request is answered with. A player asks for the
     * next part by itself, so no request holds the server for a whole video.
     */
    public const PART_BYTES = 4 * 1024 * 1024;

    public function __construct(
        protected R2StorageSettings $settings,
        protected ManagedStorage $storage,
        protected R2Manager $r2,
    ) {}

    /** Whether this is the bucket connected, and R2 is on. */
    public function isConnected(string $bucket): bool
    {
        return $this->settings->isAvailable() && $this->settings->bucket() === $bucket;
    }

    public function exists(string $key): bool
    {
        try {
            return $this->storage->resolveNamedDisk('r2')->exists($key);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * For staff adding a video, whose browser reads its length and a picture from
     * the file before it is saved. It has the name they typed, which it loses then.
     */
    public function linkBeforeSaving(string $key): ?string
    {
        if (! $this->settings->isAvailable()) {
            return null;
        }

        try {
            return $this->storage->resolveNamedDisk('r2')->temporaryUrl($key, now()->addMinutes($this->settings->signedUrlExpiryMinutes()));
        } catch (Throwable) {
            return null;
        }
    }

    public static function isHidden(string $key): bool
    {
        return str_starts_with($key, self::FOLDER.'/');
    }

    /**
     * Copies a video inside the bucket to a name nobody knows, and gives that
     * name. The copy is complete when this returns; the file staff named stays
     * until {@see forget()}, so nothing is lost when saving fails.
     *
     * @throws RuntimeException when R2 would not, without saying where the file is
     */
    public function hide(string $key): string
    {
        $ending = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $hidden = self::FOLDER.'/'.bin2hex(random_bytes(20)).($ending === '' ? '' : '.'.$ending);
        $credentials = $this->settings->toR2ManagerCredentials();

        try {
            $file = $this->r2->about($credentials, $key);
            $copied = $this->r2->copyVersion($credentials, $key, $file['version'], $hidden, self::typeOf($key, $file['type']))
                && $this->r2->about($credentials, $hidden)['bytes'] === $file['bytes'];
        } catch (Throwable $exception) {
            throw new RuntimeException('A private video could not be moved inside R2: '.self::without($exception));
        }

        if (! $copied) {
            throw new RuntimeException('A private video changed while it was being moved inside R2.');
        }

        return $hidden;
    }

    /**
     * Removes the file under the name staff gave it, once the video plays from its
     * own place. Left alone when Banij shows that same file somewhere else, where
     * it is meant to be public.
     */
    public function forget(string $key): void
    {
        $shown = self::isHidden($key)
            || StoredFile::query()->where('path', $key)->exists()
            || ProductMedia::query()->where('path', $key)->exists()
            || LearningVideo::query()->where(fn ($query) => $query
                ->where('storage_key', $key)
                // The same file given by its public address.
                ->orWhere(fn ($public) => $public->whereNull('storage_key')->where('url', 'like', '%/'.addcslashes(str_replace('%2F', '/', rawurlencode($key)), '%_\\'))))->exists();

        if ($shown) {
            return;
        }

        try {
            $this->storage->resolveNamedDisk('r2')->delete($key);
        } catch (Throwable $exception) {
            report(new RuntimeException('A private video is still under its old name in R2 too: '.self::without($exception)));
        }
    }

    /**
     * One part of a video, for a player asking with `Range`: what it asked for,
     * or as much of it as one request gives.
     *
     * @return array{from: int, to: int, total: int, type: string, send: callable(): void}|null null when it asks for what is past the end
     *
     * @throws RuntimeException when R2 could not be read, without saying where the file is
     */
    public function part(string $key, ?string $range): ?array
    {
        try {
            $part = $this->r2->part($this->settings->toR2ManagerCredentials(), $key, self::within($range));
        } catch (S3Exception $exception) {
            if ($exception->getStatusCode() === 416) {
                return null;
            }

            throw new RuntimeException('A private video could not be read from R2: '.self::without($exception));
        } catch (Throwable $exception) {
            throw new RuntimeException('A private video could not be read from R2: '.self::without($exception));
        }

        return [...$part, 'type' => self::typeOf($key, $part['type'])];
    }

    /** What is asked of R2 for what a player asked for: the first range only, and no more than a part. */
    public static function within(?string $range): string
    {
        if (preg_match('/^\s*bytes\s*=\s*(\d{0,18})\s*-\s*(\d{0,18})/i', (string) $range, $match) !== 1 || $match[1].$match[2] === '') {
            return 'bytes=0-'.(self::PART_BYTES - 1);
        }

        // "The last so many": where the file's index is, when it is at the end.
        if ($match[1] === '') {
            return 'bytes=-'.max(1, min((int) $match[2], self::PART_BYTES));
        }

        $from = (int) $match[1];
        $most = $from + self::PART_BYTES - 1;

        return 'bytes='.$from.'-'.($match[2] === '' ? $most : min(max($from, (int) $match[2]), $most));
    }

    /** A video type a browser plays, whatever the bucket says the file is. */
    protected static function typeOf(string $key, string $said): string
    {
        return match (true) {
            str_starts_with($said, 'video/') => $said,
            str_ends_with(strtolower($key), '.webm') => 'video/webm',
            str_ends_with(strtolower($key), '.mov') => 'video/quicktime',
            default => 'video/mp4',
        };
    }

    /** What went wrong, without R2's own words: they name the file. */
    protected static function without(Throwable $exception): string
    {
        return Str::limit(class_basename($exception).($exception instanceof S3Exception ? " {$exception->getStatusCode()} {$exception->getAwsErrorCode()}" : ''), 200);
    }
}
