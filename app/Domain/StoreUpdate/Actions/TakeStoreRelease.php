<?php

namespace App\Domain\StoreUpdate\Actions;

use App\Domain\StoreUpdate\Exceptions\StoreUpdateRefused;
use App\Domain\StoreUpdate\Models\StoreRelease;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * Takes in a storefront version, piece by piece (D49).
 *
 * The sender needs no password: the list of pieces is taken only with a genuine
 * signature, and a piece only when the list names its exact contents.
 */
class TakeStoreRelease
{
    /** The most one version may be, unpacked or not. */
    public const MAX_SIZE = 200_000_000;

    public const MAX_PIECE = 1_048_576;

    public function __construct(protected FilesystemFactory $files) {}

    /**
     * @return array{0: StoreRelease, 1: list<int>} the version, and the pieces still missing
     *
     * @throws StoreUpdateRefused
     */
    public function begin(string $raw, string $signature): array
    {
        if (! self::isGenuine($raw, $signature)) {
            throw StoreUpdateRefused::because('not_genuine');
        }

        $facts = json_decode($raw, true);
        $version = is_array($facts) ? ($facts['version'] ?? null) : null;
        $package = is_array($facts['package'] ?? null) ? $facts['package'] : [];
        $pieces = is_array($package['chunks'] ?? null) ? $package['chunks'] : [];

        if (! is_string($version) || ! StoreRelease::isVersion($version) || $pieces === [] || ! is_int($package['size'] ?? null)
            || $package['size'] > self::MAX_SIZE || count($pieces) > 2000) {
            throw StoreUpdateRefused::because('not_readable');
        }

        /** @var StoreRelease|null $release */
        $release = StoreRelease::query()->where('version', $version)->first();

        if ($release !== null && $release->manifest !== $raw) {
            // Half-sent and made again: the newer one counts. Finished: never changed.
            if ($release->status !== StoreRelease::RECEIVING) {
                throw StoreUpdateRefused::because('version_taken');
            }

            $this->disk()->deleteDirectory(dirname($release->piecePath(0)));
            $release->delete();
            $release = null;
        }

        if ($release === null && StoreRelease::query()->where('version_order', '>', StoreRelease::orderOf($version))->exists()) {
            throw StoreUpdateRefused::because('older_version');
        }

        $release ??= StoreRelease::query()->create([
            'version' => $version,
            'version_order' => StoreRelease::orderOf($version),
            'notes' => mb_substr((string) ($facts['notes'] ?? ''), 0, 2000) ?: null,
            'commit' => preg_match('/^[0-9a-f]{7,64}$/', (string) ($facts['commit'] ?? '')) === 1 ? $facts['commit'] : null,
            'manifest' => $raw,
            'signature' => $signature,
            'size' => $package['size'],
            'pieces' => count($pieces),
            'status' => StoreRelease::RECEIVING,
        ]);

        return [$release, $this->missing($release)];
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function piece(StoreRelease $release, int $piece, string $bytes): void
    {
        $hashes = $release->pieceHashes();

        if ($release->status !== StoreRelease::RECEIVING || ! isset($hashes[$piece]) || strlen($bytes) > self::MAX_PIECE
            || ! hash_equals($hashes[$piece], hash('sha256', $bytes))) {
            throw StoreUpdateRefused::because('wrong_piece');
        }

        if (! $this->disk()->put($release->piecePath($piece), $bytes)) {
            throw StoreUpdateRefused::because('not_kept');
        }
    }

    /**
     * @throws StoreUpdateRefused
     */
    public function complete(StoreRelease $release): StoreRelease
    {
        if ($release->status === StoreRelease::RECEIVING) {
            if ($this->missing($release) !== []) {
                throw StoreUpdateRefused::because('incomplete');
            }

            $release->forceFill(['status' => StoreRelease::READY, 'ready_at' => now()])->save();
        }

        return $release;
    }

    public function read(StoreRelease $release, int $piece): ?string
    {
        return $piece >= 0 && $piece < $release->pieces ? $this->disk()->get($release->piecePath($piece)) : null;
    }

    public static function isGenuine(string $raw, string $signature): bool
    {
        $bytes = base64_decode($signature, true);

        if ($bytes === false || strlen($bytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        foreach ((array) config('store_updates.public_keys') as $key) {
            $public = base64_decode((string) $key, true);

            if ($public !== false && strlen($public) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                && sodium_crypto_sign_verify_detached($bytes, $raw, $public)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<int>
     */
    protected function missing(StoreRelease $release): array
    {
        return array_values(array_filter(
            range(0, $release->pieces - 1),
            fn (int $piece) => ! $this->disk()->exists($release->piecePath($piece)),
        ));
    }

    protected function disk(): Filesystem
    {
        return $this->files->disk((string) config('store_updates.disk'));
    }
}
