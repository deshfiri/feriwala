<?php

namespace App\Domain\Learning;

use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\R2StorageSettings;
use Throwable;

/**
 * Private Cloudflare R2 learning videos (decided 2026-12-15): a link into the
 * bucket connected in Banij's Storage settings. The bucket stays private; a
 * signed-in Partner plays the video through a link Banij signs at that
 * moment, valid for one viewing and then useless — never through a link that
 * could be passed around for good.
 */
class PrivateR2Videos
{
    /** No signed link lasts longer than this, however long the video. */
    public const MAX_MINUTES = 720;

    public function __construct(
        protected R2StorageSettings $settings,
        protected ManagedStorage $storage,
    ) {}

    /** Whether Banij can sign links into this bucket: R2 is on, and it is the bucket connected. */
    public function canSign(string $bucket): bool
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
     * A link to the video valid for one viewing: Storage settings' expiry, or
     * twice the video's length and half an hour more when that is longer, at
     * most twelve hours. Null when R2 is not reachable.
     */
    public function signedUrl(string $key, ?int $durationSeconds): ?string
    {
        if (! $this->settings->isAvailable()) {
            return null;
        }

        $minutes = min(self::MAX_MINUTES, max(
            $this->settings->signedUrlExpiryMinutes(),
            $durationSeconds === null ? 0 : (int) ceil($durationSeconds * 2 / 60) + 30,
        ));

        try {
            return $this->storage->resolveNamedDisk('r2')->temporaryUrl($key, now()->addMinutes($minutes));
        } catch (Throwable) {
            return null;
        }
    }
}
