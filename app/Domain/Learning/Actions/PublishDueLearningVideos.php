<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Learning\LearningCache;
use App\Domain\Learning\Models\LearningVideo;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;

/**
 * The minute sweep (decided 2026-12-14): every scheduled learning video whose
 * time has come goes live, re-read under its lock so a video staff changed in
 * the meantime is left as they left it, and Partners are told when asked.
 */
class PublishDueLearningVideos
{
    public function __construct(
        protected NotifyPartnersOfLearningVideo $notify,
        protected LearningCache $cache,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @return int how many went live
     */
    public function handle(): int
    {
        $published = 0;

        LearningVideo::query()
            ->where('status', LearningVideoStatus::Scheduled->value)
            ->where('published_at', '<=', now())
            ->orderBy('id')
            ->chunkById(200, function ($videos) use (&$published): void {
                foreach ($videos as $video) {
                    $live = $this->database->transaction(function () use ($video): ?LearningVideo {
                        /** @var LearningVideo|null $locked */
                        $locked = LearningVideo::query()->lockForUpdate()->find($video->id);

                        if ($locked === null || $locked->status !== LearningVideoStatus::Scheduled || $locked->published_at?->isFuture() !== false) {
                            return null;
                        }

                        $locked->forceFill(['status' => LearningVideoStatus::Published])->save();

                        return $locked;
                    });

                    if ($live === null) {
                        continue;
                    }

                    $published++;

                    $this->audit->handle(new AuditEntry(
                        action: 'learning.video_published_on_schedule',
                        actorType: 'system',
                        auditableType: LearningVideo::class,
                        auditableId: $live->id,
                        after: ['title' => $live->title, 'published_at' => $live->published_at?->toIso8601String()],
                        module: 'learning_center',
                    ));

                    DB::afterCommit(fn () => $this->notify->handle($live));
                }
            });

        if ($published > 0) {
            $this->cache->bump();
        }

        return $published;
    }
}
