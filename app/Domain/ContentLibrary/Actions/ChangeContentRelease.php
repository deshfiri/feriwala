<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Domain\ContentLibrary\Support\ContentNumbers;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/** A whole release at once (D92): unpublished, or deleted once it is. */
class ChangeContentRelease
{
    public function __construct(
        protected ContentNumbers $numbers,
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
     * Never while Partners see it. A draft was never seen and goes altogether, so its uploads can be cleared;
     * what has been out is kept as the record, and the others are counted without it.
     */
    public function delete(User $actor, ContentRelease $release): void
    {
        ContentLibraryPolicy::authorize(
            ContentLibraryPolicy::canDelete($actor) || ($release->status->isWaiting() && $release->created_by === $actor->id && ContentLibraryPolicy::canPublish($actor)),
            'You may not remove library content.',
        );

        $this->database->transaction(function () use ($actor, $release): void {
            $this->numbers->hold([$release->product_id]);

            /** @var ContentRelease $locked */
            $locked = ContentRelease::query()->lockForUpdate()->findOrFail($release->id);

            if ($locked->status === ContentStatus::Published) {
                throw new InvalidArgumentException((string) __('content_library.errors.unpublish_first'));
            }

            $this->record($actor, $locked, 'content_library.release_removed');

            if ($locked->status->isWaiting()) {
                $locked->forceDelete();

                return;
            }

            $items = ContentItem::query()->where('content_release_id', $locked->id);
            $types = $items->clone()->whereNotNull('serial')->distinct()->pluck('type')->map(fn (ContentType $type) => $type->value)->all();
            $items->delete();
            $locked->delete();
            $this->numbers->close($locked->product_id, array_values($types));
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
