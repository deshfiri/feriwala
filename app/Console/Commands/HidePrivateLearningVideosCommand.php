<?php

namespace App\Console\Commands;

use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\PrivateR2Videos;
use App\Domain\Storage\R2StorageSettings;
use Illuminate\Console\Command;
use Throwable;

/**
 * `php artisan learning:hide-private-videos` -- moves private learning videos
 * saved before 2026-12-16 from the name staff gave them in R2 to one nobody can
 * know ({@see PrivateR2Videos}). Run by every deploy; a video already moved is
 * left as it is, so it does its work once.
 *
 * Says how many, never which or where: a deploy's log may be read by others.
 */
class HidePrivateLearningVideosCommand extends Command
{
    protected $signature = 'learning:hide-private-videos';

    protected $description = 'Move private learning videos in Cloudflare R2 to names nobody can know';

    public function handle(PrivateR2Videos $r2, R2StorageSettings $settings): int
    {
        $waiting = LearningVideo::query()
            ->whereNotNull('storage_key')
            ->where('storage_key', 'not like', PrivateR2Videos::FOLDER.'/%')
            ->get()
            ->groupBy('storage_key');

        if ($waiting->isEmpty()) {
            $this->components->info('Every private learning video already has a name nobody can know.');

            return self::SUCCESS;
        }

        if (! $settings->isAvailable()) {
            $this->components->warn($waiting->count().' private learning video(s) are waiting to be moved: Cloudflare R2 is not connected.');

            return self::FAILURE;
        }

        $moved = 0;

        foreach ($waiting as $key => $videos) {
            try {
                $hidden = $r2->hide((string) $key);
                LearningVideo::query()->whereKey($videos->modelKeys())->update(['storage_key' => $hidden]);
                $r2->forget((string) $key);
                $moved++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $this->components->info("Private learning videos moved to names nobody can know: {$moved}.");

        if ($moved < $waiting->count()) {
            $this->components->warn(($waiting->count() - $moved).' could not be moved and are tried again at the next deploy. They play as before.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
