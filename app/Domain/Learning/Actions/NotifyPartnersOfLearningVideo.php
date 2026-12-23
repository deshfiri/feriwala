<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Learning\Enums\LearningAudience;
use App\Domain\Learning\Jobs\DeliverLearningVideoNotification;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;

/**
 * Tell those a video is for that it has just gone live, when staff ticked
 * "Notify them" (decided 2026-12-14): the owners of activated business
 * accounts, approved vendors, or both, by the video's audience (D112). Once per
 * video: notified_at is written under the video's lock before anything is
 * sent, then each side is told in queued batches, as Partner Updates are.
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
        /** Who it is for, as it stood under the lock; null when it was not this call's to send. */
        $audience = $this->database->transaction(function () use ($video): ?LearningAudience {
            /** @var LearningVideo|null $locked */
            $locked = LearningVideo::query()->with('category')->lockForUpdate()->find($video->id);

            if ($locked === null || ! $locked->notify_partners || $locked->notified_at !== null || ! $locked->isVisible()) {
                return null;
            }

            $locked->forceFill(['notified_at' => CarbonImmutable::now()])->save();

            return $locked->audience;
        });

        if ($audience === null) {
            return false;
        }

        DB::afterCommit(function () use ($video, $audience): void {
            if (! $audience->reaches(LearningAudience::Partners)) {
                return;
            }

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

        DB::afterCommit(function () use ($video, $audience): void {
            if (! $audience->reaches(LearningAudience::Vendors)) {
                return;
            }

            // Vendors who may use their panel: the Learning Center is theirs once approved.
            Supplier::query()
                ->where('status', SupplierStatus::Approved->value)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->chunk(self::BATCH)
                ->each(fn ($batch) => DeliverLearningVideoNotification::dispatch($video->id, array_values($batch->all()), vendors: true));
        });

        $this->audit->handle(new AuditEntry(
            action: 'learning.video_announced',
            actorType: 'system',
            auditableType: LearningVideo::class,
            auditableId: $video->id,
            after: ['title' => $video->title, 'audience' => $audience->value],
            module: 'learning_center',
        ));

        return true;
    }
}
