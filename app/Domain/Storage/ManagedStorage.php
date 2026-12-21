<?php

namespace App\Domain\Storage;

use App\Domain\Storage\Data\DirectUpload;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Exceptions\FileStorageNotReady;
use App\Domain\Storage\Models\StoredFile;
use App\Integrations\Storage\R2Manager;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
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
 * a file may be kept: on the live site R2, or nowhere (D73).
 */
class ManagedStorage
{
    /** How long an address that saves a file may be begun with. */
    private const DOWNLOAD_MINUTES = 15;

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
        $this->ensureCanKeep();

        if (! $this->r2Settings->isAvailable()) {
            $this->write($this->filesystem->disk($localDisk), $path, $file);

            return $localDisk;
        }

        $r2 = $this->resolveNamedDisk('r2');

        if (! ($file instanceof DirectUpload && $this->moveWithin($file, $path))) {
            $this->write($r2, $path, $file);
        }

        return 'r2';
    }

    /**
     * Refuse now, before anything is changed for a file there is nowhere to keep.
     *
     * @throws FileStorageNotReady
     */
    public function ensureCanKeep(): void
    {
        if (! $this->r2Settings->isAvailable() && (bool) config('uploads.r2_only')) {
            throw new FileStorageNotReady;
        }
    }

    /**
     * Copy a file the browser put in the bucket to where it is kept: the version
     * that was checked, and no other. False when it has been replaced since, or R2
     * would not, and the bytes that were checked are then written instead.
     */
    public function moveWithin(DirectUpload $file, string $path): bool
    {
        $r2 = $this->resolveNamedDisk('r2');

        // A folder standing in for the bucket, on a machine without R2.
        if (! $r2 instanceof AwsS3V3Adapter) {
            return $file->version === md5((string) $r2->get($file->key)) && (bool) $r2->copy($file->key, $path);
        }

        try {
            return $this->r2->copyVersion($this->r2Settings->toR2ManagerCredentials(), $file->key, $file->version, $path, (string) $file->getMimeType());
        } catch (Throwable $exception) {
            // Without R2's own words: they name the place the file is about to have.
            report(new RuntimeException('Copying an upload inside R2 failed: '.class_basename($exception).($exception instanceof S3Exception ? " {$exception->getStatusCode()} {$exception->getAwsErrorCode()}" : '')));

            return false;
        }
    }

    /**
     * Sends somebody a file under a name of its own, without its bytes passing
     * through the server where the disk can do that: R2 is given the name in an
     * address good for a few minutes. Only for {@see StorageVisibility::Public}
     * files, whose place in the bucket is no secret (D73); a private file is read
     * through its own controller.
     */
    public function download(StoredFile $file, string $disposition): Response
    {
        if ($file->visibility !== StorageVisibility::Public) {
            throw new LogicException('A private file is never handed out by address.');
        }

        if ($file->disk === 'r2') {
            return new RedirectResponse($this->r2->downloadAddress(
                $this->r2Settings->toR2ManagerCredentials(),
                $file->path,
                $disposition,
                now()->addMinutes(self::DOWNLOAD_MINUTES),
            ), 302, ['Cache-Control' => 'no-store']);
        }

        $disk = $this->diskForFile($file);

        if (! $disk instanceof FilesystemAdapter || ! $disk->exists($file->path)) {
            throw new FileNotFoundException($file->path);
        }

        return $disk->response($file->path, null, ['Content-Type' => $file->mime_type, 'Content-Disposition' => $disposition]);
    }

    /** An upload is passed on as it is read, never held whole: a video may be large. */
    protected function write(Filesystem $disk, string $path, UploadedFile|string $file): void
    {
        if (is_string($file)) {
            $disk->put($path, $file);

            return;
        }

        $bytes = Utils::tryFopen((string) $file->getRealPath(), 'rb');

        try {
            $disk->put($path, $bytes, ['ContentType' => (string) $file->getMimeType()]);
        } finally {
            if (is_resource($bytes)) {
                fclose($bytes);
            }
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

    /**
     * A time-limited link to a private file, when the disk it lives on can
     * make one (R2 and other S3-compatible disks can; the local `private`
     * disk cannot, and returns null -- stream it through a controller
     * instead).
     */
    public function temporaryUrl(StoredFile $file): ?string
    {
        if ($file->visibility !== StorageVisibility::Private) {
            return null;
        }

        try {
            return $this->diskForFile($file)->temporaryUrl(
                $file->path,
                now()->addMinutes($this->r2Settings->signedUrlExpiryMinutes()),
            );
        } catch (Throwable) {
            return null;
        }
    }
}
