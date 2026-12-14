<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Learning\LearningCache;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Models\User;

/**
 * Delete a learning video (decided 2026-12-14): soft, so its views and
 * everyone's progress stay behind it for the analytics, and audited.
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
