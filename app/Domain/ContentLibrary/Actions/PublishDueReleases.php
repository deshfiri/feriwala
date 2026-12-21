<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Models\ContentRelease;
use Throwable;

/**
 * The minute sweep (D92): every scheduled release whose time has come goes out.
 * One that cannot is reported and tried again next minute, never holding back
 * the rest.
 */
class PublishDueReleases
{
    public function __construct(protected PublishContentRelease $publish) {}

    /** @return int how many went out */
    public function handle(): int
    {
        $published = 0;

        ContentRelease::query()
            ->where('status', ContentStatus::Scheduled->value)
            ->where('scheduled_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($releases) use (&$published): void {
                foreach ($releases as $release) {
                    try {
                        if ($this->publish->handle(null, $release)->status === ContentStatus::Published) {
                            $published++;
                        }
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $published;
    }
}
