<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Learning\LearningCache;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;

/**
 * Publish, unpublish or archive a learning video from the list (decided
 * 2026-12-14). Publishing a video whose publication time is still to come
 * schedules it; one with no time, or a past one, goes live now.
 */
class ChangeLearningVideoStatus
{
    public function __construct(
        protected NotifyPartnersOfLearningVideo $notify,
        protected LearningCache $cache,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function handle(User $actor, LearningVideo $video, LearningVideoStatus $to): LearningVideo
    {
        LearningCenterPolicy::authorize(LearningCenterPolicy::canPublish($actor), 'You may not publish learning videos.');

        $from = $video->status;

        $changed = $this->database->transaction(function () use ($actor, $video, $to): LearningVideo {
            /** @var LearningVideo $locked */
            $locked = LearningVideo::query()->lockForUpdate()->findOrFail($video->id);

            if ($to === LearningVideoStatus::Published) {
                $future = $locked->published_at !== null && $locked->published_at->isFuture();
                $locked->status = $future ? LearningVideoStatus::Scheduled : LearningVideoStatus::Published;
                $locked->published_at ??= CarbonImmutable::now();
            } else {
                $locked->status = $to;
            }

            $locked->updated_by = $actor->id;
            $locked->save();

            return $locked;
        });

        $this->audit->handle(new AuditEntry(
            action: 'learning.video_status_changed',
            actorId: $actor->id,
            auditableType: LearningVideo::class,
            auditableId: $changed->id,
            before: ['status' => $from->value],
            after: ['status' => $changed->status->value],
            module: 'learning_center',
        ));

        $this->cache->bump();

        if ($changed->status === LearningVideoStatus::Published && $from !== LearningVideoStatus::Published) {
            DB::afterCommit(fn () => $this->notify->handle($changed));
        }

        return $changed;
    }
}
