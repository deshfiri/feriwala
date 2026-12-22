<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Learning\Jobs\DeliverLearningVideoNotification;
use App\Domain\Learning\Models\LearningVideo;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;

/**
 * Tell every Partner of a video that has just gone live, when staff ticked
 * "Notify partners" (decided 2026-12-14). Once per video: notified_at is
 * written under the video's lock before anything is sent, then the owners of
 * every business account are told in queued batches, as Partner Updates are.
 */
class NotifyPartnersOfLearningVideo
{
    public const BATCH = 200;

    public function __construct(
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
    ) {}

    public function handle(LearningVideo $video): bool
    {
        $claimed = $this->database->transaction(function () use ($video): bool {
            /** @var LearningVideo|null $locked */
            $locked = LearningVideo::query()->with('category')->lockForUpdate()->find($video->id);

            if ($locked === null || ! $locked->notify_partners || $locked->notified_at !== null || ! $locked->isVisible()) {
                return false;
            }

            $locked->forceFill(['notified_at' => CarbonImmutable::now()])->save();

            return true;
        });

        if (! $claimed) {
            return false;
        }

        DB::afterCommit(function () use ($video): void {
            // Only the activated: the Learning Center opens on activation (D109).
            BusinessAccount::query()
                ->whereNotNull('owner_id')
                ->whereIn('status', array_values(array_map(
                    fn (AccountStatus $status) => $status->value,
                    array_filter(AccountStatus::cases(), fn (AccountStatus $status) => $status->isActivated()),
                )))
                ->orderBy('owner_id')
                ->distinct()
                ->pluck('owner_id')
                ->map(fn ($id) => (int) $id)
                ->chunk(self::BATCH)
                ->each(fn ($batch) => DeliverLearningVideoNotification::dispatch($video->id, array_values($batch->all())));
        });

        $this->audit->handle(new AuditEntry(
            action: 'learning.video_announced',
            actorType: 'system',
            auditableType: LearningVideo::class,
            auditableId: $video->id,
            after: ['title' => $video->title],
            module: 'learning_center',
        ));

        return true;
    }
}
