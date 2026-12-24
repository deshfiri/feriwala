<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Jobs\MakeContentThumbnail;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Domain\ContentLibrary\Support\ExternalImage;
use App\Domain\Storage\Models\StoredFile;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Changes what one item holds and nothing else about it (D92): another file in
 * its place, other words, or another address. It keeps its id, its number and its
 * date, so every link to it still opens it. A picture's new address must give a
 * picture, and is looked at before the item is held (D123).
 */
class EditContentItem
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected ExternalImage $images,
    ) {}

    public function replaceFile(User $actor, ContentItem $item, string $fileId, ?string $thumbnailId, ?string $originalName): ContentItem
    {
        ContentLibraryPolicy::authorize(ContentLibraryPolicy::canEdit($actor), 'You may not edit library content.');

        return $this->database->transaction(function () use ($actor, $item, $fileId, $thumbnailId, $originalName): ContentItem {
            $locked = $this->lock($item);
            $file = StoredFile::query()->where('public_id', $fileId)->where('purpose', ContentFiles::PURPOSE)->lockForUpdate()->first();

            if ($locked->stored_file_id === null || $file === null || ContentItem::withTrashed()->where('stored_file_id', $file->id)->exists()) {
                throw new InvalidArgumentException((string) __('content_library.errors.file_missing'));
            }

            if (! in_array($locked->type, ContentType::forMime($file->mime_type), true)) {
                throw new InvalidArgumentException((string) __('content_library.errors.wrong_kind_of_file'));
            }

            $old = $locked->file;

            $locked->forceFill([
                'stored_file_id' => $file->id,
                'thumbnail_file_id' => $thumbnailId === null ? null : StoredFile::query()
                    ->where('public_id', $thumbnailId)->where('purpose', ContentFiles::THUMBNAIL_PURPOSE)->value('id'),
                'original_name' => SaveContentRelease::fileName($originalName),
            ])->save();

            // Not needed from now on: the sweep takes it a while after this.
            $old?->touch();

            if ($locked->thumbnail_file_id === null) {
                DB::afterCommit(fn () => MakeContentThumbnail::dispatch($locked->id));
            }

            $this->record($actor, $locked, 'content_library.file_replaced', ['file' => $old?->public_id], ['file' => $file->public_id]);

            return $locked->unsetRelation('file')->unsetRelation('thumbnail');
        });
    }

    /**
     * @param  array{body?: string|null, url?: string|null, label?: string|null, description?: string|null}  $words
     */
    public function rewrite(User $actor, ContentItem $item, array $words): ContentItem
    {
        ContentLibraryPolicy::authorize(ContentLibraryPolicy::canEdit($actor), 'You may not edit library content.');

        $picture = null;

        if ($item->isImageLink() && ($url = SaveContentRelease::link($words['url'] ?? null)) !== $item->url) {
            $picture = [$url, $this->images->check($url)];
        }

        return $this->database->transaction(function () use ($actor, $item, $words, $picture): ContentItem {
            $locked = $this->lock($item);

            $before = $locked->only(['body', 'url', 'label', 'description']);

            if ($locked->body !== null) {
                $body = SaveContentRelease::text($words['body'] ?? null);

                if ($body === '') {
                    throw new InvalidArgumentException((string) __('content_library.errors.empty_item'));
                }

                $locked->body = $body;
            } else {
                if ($locked->isImageLink()) {
                    // Another picture: the small one of the last is not its own.
                    if ($picture !== null) {
                        $locked->forceFill(['url' => $picture[0], 'link_mime_type' => $picture[1], 'thumbnail_file_id' => null]);
                        DB::afterCommit(fn () => MakeContentThumbnail::dispatch($locked->id));
                    }
                } elseif ($locked->stored_file_id === null) {
                    $locked->url = SaveContentRelease::link($words['url'] ?? null);
                }

                $locked->label = SaveContentRelease::text($words['label'] ?? null) ?: null;
                $locked->description = SaveContentRelease::words($words['description'] ?? null);
            }

            $locked->save();
            $this->record($actor, $locked, 'content_library.updated', $before, $locked->only(['body', 'url', 'label', 'description']));

            return $locked;
        });
    }

    protected function lock(ContentItem $item): ContentItem
    {
        /** @var ContentItem */
        return ContentItem::query()->with('file')->lockForUpdate()->findOrFail($item->id);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    protected function record(User $actor, ContentItem $item, string $action, array $before, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: ContentItem::class,
            auditableId: $item->id,
            before: $before,
            after: $after,
            module: 'content_library',
        ));
    }
}
