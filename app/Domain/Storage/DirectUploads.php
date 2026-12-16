<?php

namespace App\Domain\Storage;

use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\Actions\CheckDirectUploads;
use App\Domain\Storage\Data\DirectUpload;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use App\Integrations\Storage\R2Manager;
use App\Integrations\Storage\UploadSignature;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\StorageAttributes;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Files that go from the browser straight to Cloudflare R2 (D73).
 *
 * Banij signs an address in the bucket for each file; the browser sends the
 * file there; and the form then carries a **receipt** in the file's place. The
 * bytes are never posted to the server.
 *
 * Nothing in the bucket is believed on the browser's word. The address takes
 * one file of the type and length that was said, kept as a download
 * ({@see UploadSignature}). When the form arrives the file is read back from R2
 * and judged by its own bytes, exactly as a posted file is ({@see receive()}),
 * and only the version that was judged is given a place of its own. Until then
 * it waits in a folder of its own, and one no form ever names is swept away
 * ({@see sweep()}).
 *
 * A receipt is sealed, so it cannot be made up or altered; it names the session
 * it was given to, so one person's is no use to another; and it can be handed in
 * only a few times, so one file is not fetched for ever.
 */
class DirectUploads
{
    /** What marks a form field as a receipt and not something somebody typed. */
    public const PREFIX = 'r2-upload:';

    /** The outcome of the last check, and which bucket and site it was for. */
    public const SETTING = 'storage.r2.direct_uploads';

    /** Changes with the way files are sent, so a check of the old way does not count. */
    private const WAY = '2';

    public function __construct(
        protected ManagedStorage $storage,
        protected R2StorageSettings $r2,
        protected R2Manager $manager,
        protected SettingsRepository $settings,
        protected Encrypter $encrypter,
        protected RateLimiter $limiter,
    ) {}

    /**
     * Whether browsers can send files to the bucket today: R2 is on, and it was
     * seen to take them from this site ({@see CheckDirectUploads}). Until then
     * files come through the server, on their way to R2.
     */
    public function isReady(): bool
    {
        return $this->r2->isAvailable() && ($this->lastCheck()['ok'] ?? false);
    }

    /**
     * What the last check found, or null when there has been none for this
     * bucket and this site: a check of another bucket says nothing about this one.
     *
     * @return array{ok: bool, sized: bool, reason: string|null, rule_added: bool, checked_at: string}|null `reason` is one of {@see CheckDirectUploads}'s words
     */
    public function lastCheck(): ?array
    {
        $check = $this->settings->get(self::SETTING);

        return is_array($check) && ($check['for'] ?? null) === $this->subject()
            ? [
                'ok' => (bool) ($check['ok'] ?? false),
                'sized' => (bool) ($check['sized'] ?? false),
                'reason' => $check['reason'] ?? null,
                'rule_added' => (bool) ($check['rule_added'] ?? false),
                'checked_at' => (string) ($check['checked_at'] ?? ''),
            ]
            : null;
    }

    /** The bucket, the key and the site a check holds for. */
    public function subject(): string
    {
        return hash('sha256', implode('|', [self::WAY, $this->r2->endpoint(), $this->r2->bucket(), $this->r2->accessKeyId(), self::origin()]));
    }

    /** This site as a browser names it when it sends a file elsewhere. */
    public static function origin(): string
    {
        $url = (array) parse_url((string) config('app.url'));

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? 'localhost').(isset($url['port']) ? ':'.$url['port'] : '');
    }

    /**
     * The type a file waits in the bucket under, or null when its kind may not:
     * what the browser says it is, or, for a name some phones and programs make
     * up or leave out (`image/jpg`), what its ending says. Only a label: the file
     * is judged by its own bytes when the form arrives.
     *
     * @param  bool  $staff  whether the form is in the admin panel, some of which take documents
     */
    public static function typeOf(string $name, string $said, bool $staff = false): ?string
    {
        $taken = [...(array) config('uploads.direct.types'), ...($staff ? (array) config('uploads.direct.staff_types') : [])];
        $said = strtolower(trim($said));

        $could = [
            $said,
            ...(in_array($said, ['image/jpg', 'image/pjpeg'], true) ? ['image/jpeg'] : []),
            ...MimeTypes::getDefault()->getMimeTypes(strtolower(pathinfo($name, PATHINFO_EXTENSION))),
        ];

        return array_values(array_intersect($could, $taken))[0] ?? null;
    }

    /**
     * The most bytes the files of one form come to together. A form that takes a
     * larger single file takes that one.
     */
    public static function mostTogether(int $mostBytes): int
    {
        return max($mostBytes, (int) config('uploads.direct.most_megabytes_together') * 1024 * 1024);
    }

    /**
     * What a form carries in the place of a file that is not worth sending: sealed
     * like a receipt, it says why, so the form is refused on that field in the same
     * way as any other, without the file having travelled anywhere.
     */
    public function refuse(?DirectUploadRefused $why): string
    {
        return self::PREFIX.$this->encrypter->encryptString((string) json_encode(
            $why === null ? ['refused' => DirectUploadRefused::NOT_RECEIVED] : ['refused' => $why->reason, 'most' => $why->most],
        ));
    }

    /** Why this receipt's file was never sent, or null for a receipt of one that was. */
    public function refusedBefore(string $receipt): ?DirectUploadRefused
    {
        $said = $this->unseal($receipt);

        return isset($said['refused']) ? DirectUploadRefused::known($said['refused'], $said['most'] ?? null) : null;
    }

    /**
     * An address to send one file to, and the receipt the form carries for it.
     *
     * @param  bool|null  $sized  whether the address takes that length only; by default as the last check found R2 able to
     * @return array{url: string, headers: array<string, string>, receipt: string}
     */
    public function accept(string $name, string $type, int $size, string $session, ?bool $sized = null): array
    {
        $key = self::folder().'/'.now()->format('Ymd').'/'.bin2hex(random_bytes(20));

        $address = $this->manager->uploadAddress(
            $this->r2->toR2ManagerCredentials(),
            $key,
            $type,
            ($sized ?? $this->lastCheck()['sized'] ?? true) ? $size : null,
            now()->addMinutes((int) config('uploads.direct.address_minutes')),
        );

        return [
            ...$address,
            'receipt' => self::PREFIX.$this->encrypter->encryptString((string) json_encode([
                'key' => $key,
                'name' => mb_substr($name, 0, 200),
                'type' => $type,
                'size' => $size,
                'session' => $session,
                'until' => now()->addHours((int) config('uploads.direct.claim_hours'))->getTimestamp(),
            ])),
        ];
    }

    /**
     * The file a receipt stands for, read back from R2 into a temporary file
     * that lasts as long as the request, so every rule an upload has to meet is
     * put to its real bytes.
     *
     * @param  int  $mostBytes  the largest file the form it is on takes
     *
     * @throws DirectUploadRefused
     */
    public function receive(string $receipt, string $session, int $mostBytes = PHP_INT_MAX): DirectUpload
    {
        $ticket = $this->open($receipt);

        if ($ticket === null
            || ! hash_equals($ticket['session'], $session)
            || $ticket['until'] < now()->getTimestamp()
            || $ticket['size'] > $mostBytes
            || ! $this->limiter->attempt('r2-upload:'.$ticket['key'], (int) config('uploads.direct.claims'), fn () => true, 3600 * (int) config('uploads.direct.claim_hours'))) {
            throw new DirectUploadRefused;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'banij-r2-');

        // Also when PHP stops the request itself, past its time or its memory,
        // where nothing after this line would run.
        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });

        try {
            $version = $this->read($ticket['key'], $path, $ticket['size']);
        } catch (Throwable) {
            $version = null;
        }

        clearstatcache(true, $path);

        if ($version === null || filesize($path) !== $ticket['size']) {
            @unlink($path);

            throw new DirectUploadRefused;
        }

        return new DirectUpload($path, $ticket['name'], $ticket['type'], $ticket['key'], $version);
    }

    /**
     * What a receipt says of its file, without fetching it; null when it is no
     * receipt of Banij's.
     *
     * @return array{key: string, size: int}|null
     */
    public function describe(string $receipt): ?array
    {
        $ticket = $this->open($receipt);

        return $ticket === null ? null : ['key' => $ticket['key'], 'size' => $ticket['size']];
    }

    /** The waiting copy of a file that now has a place of its own. */
    public function discard(DirectUpload $file): void
    {
        try {
            $this->bucket()->delete($file->key);
        } catch (Throwable) {
            // The sweep takes it.
        }
    }

    /**
     * Files sent and never claimed: a form left half filled in. Says how many
     * were deleted.
     */
    public function sweep(): int
    {
        if (! $this->r2->isAvailable()) {
            return 0;
        }

        $bucket = $this->bucket();
        $before = CarbonImmutable::now()->subHours((int) config('uploads.direct.keep_hours'))->getTimestamp();
        $swept = 0;

        if (! $bucket instanceof FilesystemAdapter) {
            return 0;
        }

        /** @var StorageAttributes $object */
        foreach ($bucket->getDriver()->listContents(self::folder(), true) as $object) {
            if ($object->isFile() && (int) $object->lastModified() < $before && $bucket->delete($object->path())) {
                $swept++;
            }
        }

        return $swept;
    }

    public static function folder(): string
    {
        return trim((string) config('uploads.direct.folder'), '/');
    }

    /**
     * Reads a waiting file into a file here, never more than a byte past the
     * length it should have, and says which version of it was read.
     */
    protected function read(string $key, string $path, int $size): string
    {
        $bucket = $this->bucket();

        if ($bucket instanceof AwsS3V3Adapter) {
            return $this->manager->readInto($this->r2->toR2ManagerCredentials(), $key, $path, $size);
        }

        // A folder standing in for the bucket, on a machine without R2.
        $from = $bucket->readStream($key);
        $to = fopen($path, 'wb');

        if (! is_resource($from) || ! is_resource($to)) {
            throw new DirectUploadRefused;
        }

        stream_copy_to_stream($from, $to, $size + 1);
        fclose($from);
        fclose($to);

        return (string) md5_file($path);
    }

    /**
     * @return array{key: string, name: string, type: string, size: int, session: string, until: int}|null
     */
    protected function open(string $receipt): ?array
    {
        $ticket = $this->unseal($receipt);

        return $ticket !== null
            && is_string($ticket['key'] ?? null) && str_starts_with($ticket['key'], self::folder().'/')
            && is_string($ticket['name'] ?? null) && is_string($ticket['type'] ?? null)
            && is_int($ticket['size'] ?? null) && $ticket['size'] > 0
            && is_string($ticket['session'] ?? null) && is_int($ticket['until'] ?? null)
                ? ['key' => $ticket['key'], 'name' => $ticket['name'], 'type' => $ticket['type'], 'size' => $ticket['size'], 'session' => $ticket['session'], 'until' => $ticket['until']]
                : null;
    }

    /** @return array<array-key, mixed>|null what a receipt holds; null when Banij did not seal it */
    protected function unseal(string $receipt): ?array
    {
        try {
            $held = json_decode($this->encrypter->decryptString(substr($receipt, strlen(self::PREFIX))), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($held) ? $held : null;
    }

    protected function bucket(): Filesystem
    {
        return $this->storage->resolveNamedDisk('r2');
    }
}
