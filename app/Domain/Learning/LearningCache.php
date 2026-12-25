<?php

namespace App\Domain\Learning;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * What every Partner sees alike — the categories and the dashboard's videos —
 * cached under a version that any change to a video or category moves on, so a
 * change is seen at once without tags (decided 2026-12-14). A person's own
 * progress is never cached.
 */
class LearningCache
{
    protected const VERSION_KEY = 'learning:version';

    /** Long enough to spare the database; a scheduled publication moves the version itself. */
    protected const TTL_MINUTES = 10;

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public function remember(string $key, Closure $build): mixed
    {
        return Cache::remember('learning:v'.$this->version().':'.$key, now()->addMinutes(self::TTL_MINUTES), $build);
    }

    public function bump(): void
    {
        Cache::forever(self::VERSION_KEY, $this->version() + 1);
    }

    /** Moves on with every change to a video or category. */
    public function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }
}
