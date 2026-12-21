<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Models\User;
use Illuminate\Database\DatabaseManager;

/** A whole release at once (D92): taken down, or deleted. */
class ChangeContentRelease
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function unpublish(User $actor, ContentRelease $release): void
    {
        ContentLibraryPolicy::authorize(ContentLibraryPolicy::canEdit($actor));

        $this->database->transaction(function () use ($actor, $release): void {
            /** @var ContentRelease $locked */
            $locked = ContentRelease::query()->lockForUpdate()->findOrFail($release->id);

            if ($locked->status !== ContentStatus::Published) {
                return;
            }

            foreach ($locked->items()->live()->lockForUpdate()->get() as $item) {
                $item->transitionTo(ContentStatus::Unpublished)->save();
            }

            $locked->transitionTo(ContentStatus::Unpublished)->forceFill(['updated_by' => $actor->id])->save();
            $this->record($actor, $locked, 'content_library.release_unpublished');
        });
    }

    /**
     * A draft was never seen and goes altogether, so its uploads can be cleared;
     * what has been out is kept as the record.
     */
    public function delete(User $actor, ContentRelease $release): void
    {
        ContentLibraryPolicy::authorize(
            ContentLibraryPolicy::canDelete($actor) || ($release->status->isWaiting() && $release->created_by === $actor->id && ContentLibraryPolicy::canPublish($actor)),
            'You may not remove library content.',
        );

        $this->database->transaction(function () use ($actor, $release): void {
            /** @var ContentRelease $locked */
            $locked = ContentRelease::query()->lockForUpdate()->findOrFail($release->id);

            $this->record($actor, $locked, 'content_library.release_removed');

            if ($locked->status->isWaiting()) {
                $locked->forceDelete();

                return;
            }

            SyncLibraryReleases::detach($locked);
            ContentItem::query()->where('content_release_id', $locked->id)->delete();
            $locked->delete();
        });
    }

    protected function record(User $actor, ContentRelease $release, string $action): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: ContentRelease::class,
            auditableId: $release->id,
            before: ['product_id' => $release->product_id, 'status' => $release->status->value, 'items' => $release->items()->count()],
            module: 'content_library',
        ));
    }
}
