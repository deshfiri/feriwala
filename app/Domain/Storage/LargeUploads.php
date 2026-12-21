<?php

namespace App\Domain\Storage;

use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use App\Domain\Storage\Exceptions\UnacceptableFile;
use App\Domain\Storage\Models\StoredFile;
use App\Integrations\Storage\R2Manager;
use finfo;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Large files, sent from the browser to Cloudflare R2 in parts (D92, beside D73).
 *
 * A part that fails is sent again by itself, and a sending that was cut off goes
 * on from the parts that arrived. The bytes never come to the server, before or
 * after: R2 says how long the file is and which version of it was made, its first
 * megabyte says what kind of file it is, and that very version is copied to the
 * place it is kept under a name of its own.
 *
 * A ticket is sealed like a receipt of {@see DirectUploads}: it names the file's
 * place, its length and the session it was given to, and nothing in it can be
 * read or changed. Parts nobody finished are cleared away with the other files
 * that were never claimed.
 */
class LargeUploads
{
    private const PREFIX = 'r2-parts:';

    /** Enough of a file for its kind to be told from it. */
    private const HEAD_BYTES = 1024 * 1024;

    public function __construct(
        protected DirectUploads $direct,
        protected R2StorageSettings $r2,
        protected R2Manager $manager,
        protected Encrypter $encrypter,
    ) {}

    /** Whether browsers can send to the bucket today, in parts as in one piece. */
    public function isReady(): bool
    {
        return $this->direct->isReady();
    }

    /**
     * @return array{ticket: string, part_bytes: int, parts: int, there: list<int>}
     */
    public function begin(string $name, string $type, int $bytes, int $partBytes, string $session): array
    {
        // Kept where files wait, so the sweep of that folder covers it too.
        $key = DirectUploads::folder().'/'.now()->format('Ymd').'/'.bin2hex(random_bytes(20));

        $ticket = [
            'key' => $key,
            'sending' => $this->manager->beginParts($this->credentials(), $key, $type),
            'name' => mb_substr($name, 0, 200),
            'bytes' => $bytes,
            'part' => $partBytes,
            'session' => $session,
            'until' => now()->addHours((int) config('uploads.direct.claim_hours'))->getTimestamp(),
        ];

        return [
            'ticket' => self::PREFIX.$this->encrypter->encryptString((string) json_encode($ticket)),
            'part_bytes' => $partBytes,
            'parts' => (int) ceil($bytes / $partBytes),
            'there' => [],
        ];
    }

    /**
     * A sending that was cut off, and the parts of it that arrived.
     *
     * @return array{ticket: string, part_bytes: int, parts: int, there: list<int>}
     *
     * @throws DirectUploadRefused
     */
    public function resume(string $sealed, string $session): array
    {
        $ticket = $this->open($sealed, $session);

        return [
            'ticket' => $sealed,
            'part_bytes' => $ticket['part'],
            'parts' => (int) ceil($ticket['bytes'] / $ticket['part']),
            'there' => array_keys($this->arrived($ticket)),
        ];
    }

    /**
     * An address for each of these parts, for that part's own length alone.
     *
     * @param  list<int>  $numbers
     * @return array<int, string>
     *
     * @throws DirectUploadRefused
     */
    public function addresses(string $sealed, string $session, array $numbers): array
    {
        $ticket = $this->open($sealed, $session);
        $parts = (int) ceil($ticket['bytes'] / $ticket['part']);
        $until = now()->addMinutes((int) config('uploads.direct.address_minutes'));
        $addresses = [];

        foreach ($numbers as $number) {
            if ($number < 1 || $number > $parts) {
                throw new DirectUploadRefused;
            }

            $addresses[$number] = $this->manager->partAddress($this->credentials(), $ticket['key'], $ticket['sending'], $number, $this->lengthOf($ticket, $number), $until);
        }

        return $addresses;
    }

    /**
     * The file, when all of it has arrived: made whole, judged by its own bytes,
     * and given a place of its own.
     *
     * @param  list<string>  $allowedMimeTypes
     * @param  array<string, string>  $extensionsByMime  the ending of a kind, where the usual one will not do
     *
     * @throws DirectUploadRefused
     * @throws UnacceptableFile
     */
    public function finish(string $sealed, string $session, string $purpose, array $allowedMimeTypes, int $maxBytes, ?int $createdBy, array $extensionsByMime = []): StoredFile
    {
        $ticket = $this->open($sealed, $session);
        $parts = $this->arrived($ticket);

        if ($ticket['bytes'] > $maxBytes) {
            throw UnacceptableFile::tooLarge($maxBytes);
        }

        // Every part, each of its length: with any missing it is another file.
        if (count($parts) !== (int) ceil($ticket['bytes'] / $ticket['part']) || array_sum(array_column($parts, 'bytes')) !== $ticket['bytes']) {
            throw new DirectUploadRefused;
        }

        $credentials = $this->credentials();
        $version = $this->manager->joinParts($credentials, $ticket['key'], $ticket['sending'], $parts);

        try {
            $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($this->manager->firstBytes($credentials, $ticket['key'], min(self::HEAD_BYTES, $ticket['bytes'])));

            if (! in_array($mime, $allowedMimeTypes, true)) {
                throw UnacceptableFile::mimeNotAccepted($mime);
            }

            $path = sprintf('%s/%s.%s', $purpose, bin2hex(random_bytes(16)), $extensionsByMime[$mime] ?? MimeTypes::getDefault()->getExtensions($mime)[0] ?? 'bin');

            if (! $this->manager->copyVersion($credentials, $ticket['key'], $version, $path, $mime)) {
                throw new DirectUploadRefused;
            }
        } finally {
            $this->forget($ticket['key']);
        }

        return StoredFile::query()->create([
            'purpose' => $purpose,
            'disk' => 'r2',
            'path' => $path,
            'visibility' => StorageVisibility::Public,
            'mime_type' => $mime,
            'size_bytes' => $ticket['bytes'],
            // Never read here as a whole, so there is none to say.
            'checksum' => null,
            'is_encrypted' => false,
            'created_by' => $createdBy,
        ]);
    }

    /** Called off: what arrived is dropped now rather than when it is swept. */
    public function abandon(string $sealed, string $session): void
    {
        try {
            $ticket = $this->open($sealed, $session);
            $this->manager->dropParts($this->credentials(), $ticket['key'], $ticket['sending']);
        } catch (Throwable) {
            // The sweep takes it.
        }
    }

    /** Parts of files nobody finished. Says how many files were cleared away. */
    public function sweep(): int
    {
        if (! $this->r2->isAvailable()) {
            return 0;
        }

        $left = $this->manager->partsLeft($this->credentials(), DirectUploads::folder(), now()->subHours((int) config('uploads.direct.keep_hours')));

        foreach ($left as $one) {
            $this->manager->dropParts($this->credentials(), $one['key'], $one['sending']);
        }

        return count($left);
    }

    /**
     * @param  array{key: string, sending: string, name: string, bytes: int, part: int, session: string, until: int}  $ticket
     * @return array<int, array{version: string, bytes: int}> only those of the length they should have
     *
     * @throws DirectUploadRefused
     */
    protected function arrived(array $ticket): array
    {
        try {
            $parts = $this->manager->partsThere($this->credentials(), $ticket['key'], $ticket['sending']);
        } catch (Throwable) {
            throw new DirectUploadRefused;
        }

        return array_filter($parts, fn (array $part, int $number) => $part['bytes'] === $this->lengthOf($ticket, $number), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array{bytes: int, part: int}  $ticket
     */
    protected function lengthOf(array $ticket, int $number): int
    {
        return min($ticket['part'], $ticket['bytes'] - ($number - 1) * $ticket['part']);
    }

    /**
     * @return array{key: string, sending: string, name: string, bytes: int, part: int, session: string, until: int}
     *
     * @throws DirectUploadRefused
     */
    protected function open(string $sealed, string $session): array
    {
        try {
            $ticket = str_starts_with($sealed, self::PREFIX)
                ? json_decode($this->encrypter->decryptString(substr($sealed, strlen(self::PREFIX))), true)
                : null;
        } catch (DecryptException) {
            $ticket = null;
        }

        if (! is_array($ticket)
            || ! is_string($ticket['key'] ?? null) || ! is_string($ticket['sending'] ?? null) || ! is_string($ticket['name'] ?? null)
            || ! is_int($ticket['bytes'] ?? null) || ! is_int($ticket['part'] ?? null) || ! is_int($ticket['until'] ?? null)
            || ! hash_equals((string) ($ticket['session'] ?? ''), $session)
            || $ticket['until'] < now()->getTimestamp()) {
            throw new DirectUploadRefused;
        }

        /** @var array{key: string, sending: string, name: string, bytes: int, part: int, session: string, until: int} */
        return $ticket;
    }

    protected function forget(string $key): void
    {
        try {
            $this->manager->disk($this->credentials())->delete($key);
        } catch (Throwable) {
            // The sweep takes it.
        }
    }

    /**
     * @return array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}
     */
    protected function credentials(): array
    {
        return $this->r2->toR2ManagerCredentials();
    }
}
