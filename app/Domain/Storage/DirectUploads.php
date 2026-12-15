<?php

namespace App\Domain\Storage;

use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\Actions\CheckDirectUploads;
use App\Domain\Storage\Data\DirectUpload;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Throwable;

/**
 * Files that go from the browser straight to Cloudflare R2 (D71).
 *
 * Banij signs an address in the bucket for each file; the browser sends the
 * file there; and the form then carries a **receipt** in the file's place. The
 * bytes are never posted to the server.
 *
 * Nothing in the bucket is believed on the browser's word. When the form
 * arrives, each file is read back from R2 and judged by its own bytes, exactly
 * as a posted file is ({@see receive()}), and only then given a place of its
 * own. Until then it waits in a folder of its own, and one no form ever names
 * is swept away ({@see sweep()}).
 *
 * A receipt is sealed, so it cannot be made up or altered, and it names the
 * session it was given to, so one person's receipt is no use to another.
 */
class DirectUploads
{
    /** What marks a form field as a receipt and not something somebody typed. */
    public const PREFIX = 'r2-upload:';

    /** The outcome of the last check, and which bucket and site it was for. */
    public const SETTING = 'storage.r2.direct_uploads';

    public function __construct(
        protected ManagedStorage $storage,
        protected R2StorageSettings $r2,
        protected SettingsRepository $settings,
        protected Encrypter $encrypter,
    ) {}

    /**
     * Whether browsers can send files to the bucket today: R2 is on, and it was
     * seen to accept them from this site ({@see CheckDirectUploads}). Until
     * then files come through the server, on their way to R2.
     */
    public function isReady(): bool
    {
        $check = $this->lastCheck();

        return $this->r2->isAvailable() && $check !== null && $check['ok'];
    }

    /**
     * What the last check found, or null when there has been none for this
     * bucket and this site: a check of another bucket says nothing about this one.
     *
     * @return array{ok: bool, reason: string|null, checked_at: string}|null
     */
    public function lastCheck(): ?array
    {
        $check = $this->settings->get(self::SETTING);

        return is_array($check) && ($check['for'] ?? null) === $this->subject()
            ? ['ok' => (bool) ($check['ok'] ?? false), 'reason' => $check['reason'] ?? null, 'checked_at' => (string) ($check['checked_at'] ?? '')]
            : null;
    }

    /** The bucket and the site a check holds for. */
    public function subject(): string
    {
        return hash('sha256', implode('|', [$this->r2->endpoint(), $this->r2->bucket(), $this->r2->accessKeyId(), self::origin()]));
    }

    /** This site as a browser names it when it sends a file elsewhere. */
    public static function origin(): string
    {
        $url = (array) parse_url((string) config('app.url'));

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? 'localhost').(isset($url['port']) ? ':'.$url['port'] : '');
    }

    /**
     * An address to send one file to, and the receipt the form carries for it.
     *
     * @return array{url: string, receipt: string}
     */
    public function accept(string $name, string $type, int $size, string $session): array
    {
        $key = $this->newKey();

        return [
            'url' => $this->addressFor($key, $type),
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

    /** A signed address that takes one file, for a short while. */
    public function addressFor(string $key, string $type): string
    {
        return $this->bucket()->temporaryUploadUrl(
            $key,
            now()->addMinutes((int) config('uploads.direct.address_minutes')),
            ['ContentType' => $type],
        )['url'];
    }

    public function newKey(): string
    {
        return self::folder().'/'.now()->format('Ymd').'/'.bin2hex(random_bytes(20));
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
            || $ticket['size'] > $mostBytes) {
            throw new DirectUploadRefused;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'banij-r2-');
        $from = null;
        $to = fopen($path, 'wb');

        try {
            $from = $this->bucket()->readStream($ticket['key']);

            // One byte more than was promised is enough to know it is not the file.
            $read = is_resource($from) && is_resource($to) ? stream_copy_to_stream($from, $to, $ticket['size'] + 1) : false;
        } catch (Throwable) {
            $read = false;
        } finally {
            foreach ([$from, $to] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        if ($read !== $ticket['size']) {
            @unlink($path);

            throw new DirectUploadRefused;
        }

        return new DirectUpload($path, $ticket['name'], $ticket['type'], $ticket['key']);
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

        foreach ($bucket->allFiles(self::folder()) as $key) {
            if ($bucket->lastModified($key) < $before && $bucket->delete($key)) {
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
     * @return array{key: string, name: string, type: string, size: int, session: string, until: int}|null
     */
    protected function open(string $receipt): ?array
    {
        try {
            $ticket = json_decode($this->encrypter->decryptString(substr($receipt, strlen(self::PREFIX))), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($ticket)
            && is_string($ticket['key'] ?? null) && str_starts_with($ticket['key'], self::folder().'/')
            && is_string($ticket['name'] ?? null) && is_string($ticket['type'] ?? null)
            && is_int($ticket['size'] ?? null) && $ticket['size'] > 0
            && is_string($ticket['session'] ?? null) && is_int($ticket['until'] ?? null)
                ? ['key' => $ticket['key'], 'name' => $ticket['name'], 'type' => $ticket['type'], 'size' => $ticket['size'], 'session' => $ticket['session'], 'until' => $ticket['until']]
                : null;
    }

    protected function bucket(): Filesystem
    {
        return $this->storage->resolveNamedDisk('r2');
    }
}
