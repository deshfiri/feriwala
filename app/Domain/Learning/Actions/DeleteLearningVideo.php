<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Learning\LearningCache;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Delete a learning video (decided 2026-12-14): soft, so its views and
 * everyone's progress stay behind it for the analytics, and audited. A video
 * people can watch is never deleted outright: it is unpublished first. A
 * draft, a scheduled, an unpublished or an archived one can go (owner,
 * 2026-12-23).
 */
class DeleteLearningVideo
{
    public function __construct(
        protected LearningCache $cache,
        protected RecordAuditLog $audit,
    ) {}

    public function handle(User $actor, LearningVideo $video): void
    {
        LearningCenterPolicy::authorize(LearningCenterPolicy::canDelete($actor), 'You may not delete learning videos.');

        if ($video->status === LearningVideoStatus::Published) {
            throw ValidationException::withMessages(['video' => __('learning.admin.errors.unpublish_first')]);
        }

        $video->delete();

        $this->audit->handle(new AuditEntry(
            action: 'learning.video_deleted',
            actorId: $actor->id,
            auditableType: LearningVideo::class,
            auditableId: $video->id,
            before: ['title' => $video->title, 'status' => $video->status->value],
            module: 'learning_center',
        ));

        $this->cache->bump();
    }
}
