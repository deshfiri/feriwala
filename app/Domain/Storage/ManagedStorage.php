<?php

namespace App\Domain\Storage;

use App\Domain\Storage\Data\DirectUpload;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Exceptions\FileStorageNotReady;
use App\Domain\Storage\Models\StoredFile;
use App\Integrations\Storage\R2Manager;
use Aws\S3\S3Client;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

/**
 * Resolves every managed file to the disk that should actually hold it
 * today (beta-critical batch, Commit 4).
 *
 * The one fork point between "the local `public`/`private` disks" and
 * "Cloudflare R2" -- a caller asks for a {@see StorageVisibility}, not a disk
 * name, so switching R2 on moves every surface that writes through this
 * class without any of them being told how storage is configured.
 *
 * Deliberately does not migrate anything already written to the disk it is
 * no longer resolving to -- a file stored locally before R2 was switched on
 * stays on the local disk until the migration command (Commit 5) moves it.
 *
 * Every file is written through {@see keep()}, the one place that decides where
 * a file may be kept: on the live site R2, or nowhere (D71).
 */
class ManagedStorage
{
    public function __construct(
        protected R2StorageSettings $r2Settings,
        protected R2Manager $r2,
        protected FilesystemFactory $filesystem,
    ) {}

    public function diskFor(StorageVisibility $visibility): Filesystem
    {
        return $this->diskForLocal($visibility === StorageVisibility::Public ? 'public' : 'private');
    }

    public function diskNameFor(StorageVisibility $visibility): string
    {
        return $this->diskNameForLocal($visibility === StorageVisibility::Public ? 'public' : 'private');
    }

    /**
     * Today's write/read target for a surface that keeps its own dedicated
     * local disk name -- `supplier-media`, `kyc` -- rather than the generic
     * `public`/`private` pair. R2, when switched on, still takes over for
     * these exactly as it does for everything else; when it is off, each
     * surface keeps landing on the specific disk it always has, so existing
     * rows, tests and on-disk layouts for these surfaces are untouched.
     */
    public function diskForLocal(string $localDiskName): Filesystem
    {
        if ($this->r2Settings->isAvailable()) {
            return $this->r2->disk($this->r2Settings->toR2ManagerCredentials());
        }

        return $this->filesystem->disk($localDiskName);
    }

    public function diskNameForLocal(string $localDiskName): string
    {
        return $this->r2Settings->isAvailable() ? 'r2' : $localDiskName;
    }

    /**
     * Keep a file, and say on which disk it now is.
     *
     * On the live site that is Cloudflare R2 or nowhere (`uploads.r2_only`): a
     * server's own disk is not a place uploads may pile up on unseen because
     * somebody switched R2 off. A file the browser already put in the bucket is
     * moved to its place inside it, not sent a second time.
     *
     * @param  UploadedFile|string  $file  the upload, or the bytes to keep
     * @param  string  $localDisk  where it goes on a machine without R2
     *
     * @throws FileStorageNotReady
     */
    public function keep(UploadedFile|string $file, string $path, string $localDisk): string
    {
        if (! $this->r2Settings->isAvailable()) {
            if ((bool) config('uploads.r2_only')) {
                throw new FileStorageNotReady;
            }

            $this->filesystem->disk($localDisk)->put($path, $this->bytesOf($file));

            return $localDisk;
        }

        $r2 = $this->resolveNamedDisk('r2');

        if (! ($file instanceof DirectUpload && $this->movedWithin($r2, $file, $path))) {
            $r2->put($path, $this->bytesOf($file));
        }

        return 'r2';
    }

    /**
     * Copy a file the browser put in the bucket to where it is kept. False when
     * R2 would not, and the file is then written from the copy it was checked by.
     */
    protected function movedWithin(Filesystem $r2, DirectUpload $file, string $path): bool
    {
        try {
            if (! $r2 instanceof AwsS3V3Adapter) {
                return (bool) $r2->copy($file->key, $path);
            }

            // Asked of R2 itself: the adapter's own copy first reads the file's
            // access list, which R2 does not have.
            $bucket = (string) $this->r2Settings->bucket();

            $r2->getClient()->copyObject([
                'Bucket' => $bucket,
                'Key' => $path,
                'CopySource' => $bucket.'/'.S3Client::encodeKey($file->key),
                // The type its bytes are, not the one the browser said.
                'MetadataDirective' => 'REPLACE',
                'ContentType' => (string) $file->getMimeType(),
            ]);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    protected function bytesOf(UploadedFile|string $file): string
    {
        return is_string($file) ? $file : (string) file_get_contents((string) $file->getRealPath());
    }

    /**
     * A link that opens one private file straight from R2, under the name and
     * type given, for as long as Storage settings let a signed link live.
     *
     * Whoever asks has already been allowed to see the file. Null when the file
     * is not on R2, or R2 will not sign: stream it instead.
     */
    public function signedLink(string $diskName, string $path, string $mimeType, string $name, bool $download = false): ?string
    {
        if ($diskName !== 'r2') {
            return null;
        }

        // A header cannot carry these, and the plain name is only for old browsers.
        $name = str_replace(['/', '\\', '%'], '-', $name);
        $plain = trim((string) preg_replace('/[^\x20-\x7e]+/', '', Str::ascii($name)));

        try {
            return $this->resolveNamedDisk('r2')->temporaryUrl(
                $path,
                now()->addMinutes($this->r2Settings->signedUrlExpiryMinutes()),
                [
                    'ResponseContentType' => $mimeType,
                    'ResponseContentDisposition' => HeaderUtils::makeDisposition(
                        $download ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE,
                        $name === '' ? 'file' : $name,
                        $plain === '' ? 'file' : $plain,
                    ),
                    'ResponseCacheControl' => 'private, no-store',
                ],
            );
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * The disk a previously stored file actually lives on -- its own `disk`
     * column, never whatever is active today, so a file written before a
     * later switch to (or away from) R2 is still read from where it was
     * actually put.
     */
    public function diskForFile(StoredFile $file): Filesystem
    {
        return $this->resolveNamedDisk($file->disk);
    }

    /**
     * The disk behind any stored `disk` name a table already tracks per row
     * -- `ProductMedia`, `SupplierListingMedia`, `KycDocument` and
     * `SupplierKycDocument` all keep one of these on every row, exactly as
     * {@see StoredFile} does. `'r2'` is never a disk registered in
     * `config/filesystems.php` (it has no single static configuration), so
     * every caller that resolves a disk by a stored name -- not only
     * {@see StoredFile} -- must come through here rather than
     * `Storage::disk()` directly.
     */
    public function resolveNamedDisk(string $diskName): Filesystem
    {
        if ($diskName === 'r2') {
            return $this->r2->disk($this->r2Settings->toR2ManagerCredentials());
        }

        return $this->filesystem->disk($diskName);
    }

    /**
     * The disk a bare path string actually lives on, for a surface that
     * never kept its own `disk` column (a storefront's logo/banner, the
     * platform's own branding, a brand/category image).
     *
     * Looks up a {@see StoredFile} row for the path first -- present for
     * anything written since this abstraction existed -- and uses *its*
     * disk, so a file already migrated to R2 is still found there. Only
     * when no row is tracking the path does this fall back to whichever
     * disk `$visibility` resolves to today, which is correct for a file
     * older than this abstraction that has not been migrated (and will not
     * be: {@see MigrationSources} does not cover a bare
     * path with no recorded size or checksum to verify against).
     */
    public function diskForPath(string $path, StorageVisibility $visibility): Filesystem
    {
        $tracked = StoredFile::query()->where('path', $path)->first();

        return $tracked !== null ? $this->diskForFile($tracked) : $this->diskFor($visibility);
    }

    /**
     * The address a public file is rendered from, given only a bare path
     * string. See {@see diskForPath()}.
     */
    public function urlForPath(?string $path, StorageVisibility $visibility): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        try {
            return $this->diskForPath($path, $visibility)->url($path);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether a bare path string's file still physically exists. See
     * {@see diskForPath()}.
     */
    public function existsForPath(?string $path, StorageVisibility $visibility): bool
    {
        if ($path === null || $path === '') {
            return false;
        }

        try {
            return $this->diskForPath($path, $visibility)->exists($path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The address a public file is rendered from. Null for a private file --
     * callers stream those through their own authorised controller instead,
     * the same convention `KycDocumentStore`/`SupplierListingMediaStore`
     * already hold to.
     */
    public function url(StoredFile $file): ?string
    {
        if ($file->visibility !== StorageVisibility::Public) {
            return null;
        }

        try {
            return $this->diskForFile($file)->url($file->path);
        } catch (Throwable) {
            return null;
        }
    }
}
