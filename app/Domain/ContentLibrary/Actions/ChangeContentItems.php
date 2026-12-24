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
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * One thing done to one or many items that are already in the library (D92):
 * their type changed, unpublished, published again, or deleted.
 *
 * A changed type gives the next number of the new type. What goes back up keeps
 * the number and date it had. What is deleted, or leaves its type, leaves no gap:
 * those after it move up. A deleted item stays as the record, as before D92.
 */
class ChangeContentItems
{
    public function __construct(
        protected ContentNumbers $numbers,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  list<string>  $publicIds
     * @return int how many were changed
     */
    public function setType(User $actor, array $publicIds, ContentType $type): int
    {
        ContentLibraryPolicy::authorize(ContentLibraryPolicy::canEdit($actor));

        return $this->change($actor, $publicIds, 'content_library.type_changed', function (Collection $items) use ($type): Collection {
            foreach ($items as $item) {
                $allowed = match (true) {
                    $item->body !== null => ContentType::forText(),
                    $item->isImageLink() => ContentType::forImageLink(),
                    $item->url !== null => ContentType::forLink(),
                    default => ContentType::forMime((string) $item->file?->mime_type),
                };

                if (! in_array($type, $allowed, true)) {
                    throw new InvalidArgumentException((string) __('content_library.errors.wrong_type'));
                }
            }

            $changing = $items->filter(fn (ContentItem $item) => $item->type !== $type);

            foreach ($changing->whereNotNull('serial')->groupBy('product_id')->sortKeys() as $productId => $ofProduct) {
                $serials = $this->numbers->next((int) $productId, $type, $ofProduct->count());

                foreach ($ofProduct->sortBy('serial')->values() as $place => $item) {
                    $item->serial = $serials[$place];
                }
            }

            // Looked at, even when it was right: it need not be looked at again.
            return $items->each(fn (ContentItem $item) => $item->forceFill(['type' => $type, 'review_reason' => null])->save());
        }, ['type' => $type->value]);
    }

    /** @param  list<string>  $publicIds */
    public function unpublish(User $actor, array $publicIds): int
    {
        ContentLibraryPolicy::authorize(ContentLibraryPolicy::canEdit($actor));

        return $this->change($actor, $publicIds, 'content_library.unpublished', fn (Collection $items) => $items
            ->filter(fn (ContentItem $item) => $item->status === ContentStatus::Published)
            ->each(fn (ContentItem $item) => $item->transitionTo(ContentStatus::Unpublished)->save()));
    }

    /**
     * Back in front of Partners. A draft is published with its release, not here.
     *
     * @param  list<string>  $publicIds
     */
    public function publish(User $actor, array $publicIds): int
    {
        ContentLibraryPolicy::authorize(ContentLibraryPolicy::canPublish($actor));

        return $this->change($actor, $publicIds, 'content_library.republished', fn (Collection $items) => $items
            ->filter(fn (ContentItem $item) => $item->status === ContentStatus::Unpublished)
            ->each(fn (ContentItem $item) => $item->transitionTo(ContentStatus::Published)->save()));
    }

    /**
     * Only what Partners do not see: it is unpublished first. None goes when one may not.
     *
     * @param  list<string>  $publicIds
     */
    public function delete(User $actor, array $publicIds): int
    {
        ContentLibraryPolicy::authorize(ContentLibraryPolicy::canDelete($actor), 'You may not remove library content.');

        return $this->change($actor, $publicIds, 'content_library.removed', function (Collection $items): Collection {
            if ($items->contains(fn (ContentItem $item) => $item->status === ContentStatus::Published)) {
                throw new InvalidArgumentException((string) __('content_library.errors.unpublish_first'));
            }

            return $items->each(fn (ContentItem $item) => $item->delete());
        });
    }

    /**
     * @param  list<string>  $publicIds
     * @param  callable(Collection<int, ContentItem>): Collection<int, ContentItem>  $work  answers those it changed
     * @param  array<string, mixed>  $after
     */
    protected function change(User $actor, array $publicIds, string $action, callable $work, array $after = []): int
    {
        return $this->database->transaction(function () use ($actor, $publicIds, $action, $work, $after): int {
            $products = ContentItem::query()->whereIn('public_id', $publicIds)->distinct()->orderBy('product_id')->pluck('product_id')->map(fn ($id) => (int) $id)->all();
            $this->numbers->hold(array_values($products));

            // The releases first and always in one order, as publishing takes them.
            $releases = ContentRelease::query()
                ->whereIn('id', ContentItem::query()->whereIn('public_id', $publicIds)->select('content_release_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $items = ContentItem::query()->with('file')->whereIn('public_id', $publicIds)->orderBy('id')->lockForUpdate()->get();
            $names = $items->mapWithKeys(fn (ContentItem $item) => [$item->id => "{$item->type->value} {$item->serial}"]);

            $had = $items->whereNotNull('serial')->groupBy('product_id')->map(fn (Collection $of) => $of->map(fn (ContentItem $item) => $item->type->value)->all());

            $changed = $work($items);

            // Nothing is left out of the count where nothing left it.
            if (in_array($action, ['content_library.removed', 'content_library.type_changed'], true)) {
                foreach ($had as $productId => $types) {
                    $this->numbers->close((int) $productId, array_values($types));
                }
            }

            $releases->each(fn (ContentRelease $release) => $this->settle($release));

            if ($changed->isNotEmpty()) {
                $this->audit->handle(new AuditEntry(
                    action: $action,
                    actorId: $actor->id,
                    auditableType: ContentRelease::class,
                    auditableId: $changed->first()->content_release_id,
                    before: ['items' => $changed->map(fn (ContentItem $item) => ['id' => $item->public_id, 'name' => $names[$item->id]])->values()->all()],
                    after: $after,
                    module: 'content_library',
                ));
            }

            return $changed->count();
        });
    }

    /** A release is out while any of its items is, and gone when none is left. */
    protected function settle(ContentRelease $release): void
    {
        $statuses = ContentItem::query()->where('content_release_id', $release->id)->distinct()->pluck('status');

        if ($statuses->isEmpty()) {
            $release->delete();

            return;
        }

        if ($release->status->isWaiting()) {
            return;
        }

        $stands = $statuses->contains(ContentStatus::Published) ? ContentStatus::Published : ContentStatus::Unpublished;

        if ($release->status !== $stands) {
            $release->transitionTo($stands)->save();
        }
    }
}
