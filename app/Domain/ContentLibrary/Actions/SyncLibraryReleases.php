<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Jobs\MakeContentThumbnail;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentLibraryItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Support\ContentNumbers;
use App\Domain\Storage\Models\StoredFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Puts what the content form saved in front of Partners (D92): one release for
 * each Product it was released to, and one item for each of its blocks.
 *
 * Saved again, an item keeps its number while its block is there, also when the
 * block holds another file or other words. What staff took down or deleted in the
 * list stays so. A block that is gone takes its item with it.
 */
class SyncLibraryReleases
{
    public function __construct(
        protected ImportEarlierContent $blocks,
        protected ContentNumbers $numbers,
        protected NotifyPartnersOfRelease $notify,
        protected DatabaseManager $database,
    ) {}

    /** @param  bool  $isNew  released just now, so Partners are told and see it as new */
    public function handle(ContentLibraryItem $item, bool $isNew): void
    {
        $this->database->transaction(function () use ($item, $isNew): void {
            ContentLibraryItem::query()->whereKey($item->id)->lockForUpdate()->first();

            $files = StoredFile::query()
                ->whereIn('public_id', array_filter([...array_column($item->blocks, 'file_id'), ...array_column($item->blocks, 'thumbnail_id')]))
                ->get()
                ->keyBy('public_id');

            $contents = array_values(array_filter(array_map(fn (array $block) => $this->contentOf($block, $files), $item->blocks)));
            $productIds = $item->products()->orderBy('products.id')->pluck('products.id')->map(fn ($id) => (int) $id);
            $releases = $productIds->map(fn (int $productId) => $this->release($item, $productId, $contents, $isNew));

            ContentRelease::query()
                ->where('source', ContentRelease::SOURCE_LIBRARY)->where('legacy_id', $item->id)
                ->whereNotIn('product_id', $productIds)
                ->get()
                ->each(function (ContentRelease $gone): void {
                    ContentItem::query()->where('content_release_id', $gone->id)->delete();
                    $gone->delete();
                });

            // Once for all its Products: whoever may use any of them is told once.
            if ($isNew && $releases->isNotEmpty()) {
                DB::afterCommit(fn () => $this->notify->handle($releases->first()));
            }
        });
    }

    /**
     * A release deleted in the list: the form no longer releases to that Product,
     * so saving it again does not bring the release back.
     */
    public static function detach(ContentRelease $release): void
    {
        if ($release->source !== ContentRelease::SOURCE_LIBRARY) {
            return;
        }

        $item = ContentLibraryItem::query()->find($release->legacy_id);
        $item?->products()->detach($release->product_id);

        if ($item !== null && ! $item->products()->exists()) {
            $item->delete();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $contents
     */
    protected function release(ContentLibraryItem $item, int $productId, array $contents, bool $isNew): ContentRelease
    {
        $now = CarbonImmutable::now();

        $release = ContentRelease::withTrashed()
            ->where('source', ContentRelease::SOURCE_LIBRARY)->where('legacy_id', $item->id)->where('product_id', $productId)
            ->lockForUpdate()
            ->first() ?? new ContentRelease([
                'source' => ContentRelease::SOURCE_LIBRARY,
                'legacy_id' => $item->id,
                'product_id' => $productId,
                'status' => ContentStatus::Published,
                'notify_partners' => $isNew,
                'published_at' => $isNew ? $item->published_at : $now,
                'created_by' => $item->created_by,
            ]);

        // Released to a Product again after it was taken off it.
        $isBack = $release->trashed();
        $release->forceFill(['legacy_title' => $item->title, 'updated_by' => $item->updated_by, 'deleted_at' => null])->save();

        $there = ContentItem::withTrashed()->with('file')->where('content_release_id', $release->id)->orderBy('sort_order')->orderBy('id')->get();
        $matched = $this->match($contents, $there);

        foreach ($contents as $place => $content) {
            $kept = $matched[$place] ?? null;

            if ($kept === null) {
                ContentItem::create([
                    ...$content,
                    'product_id' => $productId,
                    'content_release_id' => $release->id,
                    'serial' => $this->numbers->next($productId, $content['type'])[0],
                    'status' => $release->status,
                    'sort_order' => $place,
                    'created_by' => $item->updated_by,
                    'published_at' => $release->wasRecentlyCreated ? $release->published_at : $now,
                ]);

                continue;
            }

            // Its type is whatever staff made of it since.
            $kept->forceFill([
                ...array_diff_key($content, ['type' => true]),
                ...($content['thumbnail_file_id'] === null && $kept->stored_file_id === ($content['stored_file_id'] ?? null) ? ['thumbnail_file_id' => $kept->thumbnail_file_id] : []),
                'sort_order' => $place,
                ...($isBack ? ['deleted_at' => null] : []),
            ])->save();
        }

        $staying = array_map(fn (ContentItem $kept) => $kept->id, $matched);
        $there->whereNotIn('id', $staying)->each(fn (ContentItem $gone) => $gone->trashed() ? null : $gone->delete());

        $release->items()->whereNull('thumbnail_file_id')->whereNotNull('stored_file_id')->pluck('id')
            ->each(fn (int $id) => DB::afterCommit(fn () => MakeContentThumbnail::dispatch($id)));

        return $release;
    }

    /**
     * Which item each block already is: the one that holds the very same thing,
     * else the next one of its kind, whose content was changed.
     *
     * @param  list<array<string, mixed>>  $contents
     * @param  Collection<int, ContentItem>  $there
     * @return array<int, ContentItem> by the block's place
     */
    protected function match(array $contents, Collection $there): array
    {
        $left = $there->keyBy('id');
        $matched = [];

        foreach ($contents as $place => $content) {
            $same = $left->first(fn (ContentItem $item) => $item->stored_file_id === ($content['stored_file_id'] ?? null)
                && $item->body === ($content['body'] ?? null)
                && $item->url === ($content['url'] ?? null));

            if ($same !== null) {
                $matched[$place] = $same;
                $left->forget($same->id);
            }
        }

        foreach ($contents as $place => $content) {
            if (isset($matched[$place])) {
                continue;
            }

            $changed = $left->first(fn (ContentItem $item) => ! $item->trashed() && $this->couldBe($item, $content));

            if ($changed !== null) {
                $matched[$place] = $changed;
                $left->forget($changed->id);
            }
        }

        return $matched;
    }

    /**
     * Whether an item is the same kind of thing, so its number and type still fit.
     *
     * @param  array<string, mixed>  $content
     */
    protected function couldBe(ContentItem $item, array $content): bool
    {
        return match (true) {
            $content['body'] !== null => $item->body !== null,
            $content['url'] !== null => $item->url !== null,
            default => $item->file !== null && ContentType::forMime($item->file->mime_type)[0] === $content['type'],
        };
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  Collection<string, StoredFile>  $files
     * @return array<string, mixed>|null
     */
    protected function contentOf(array $block, Collection $files): ?array
    {
        $content = $this->blocks->itemOf($block, $files);

        return $content === null ? null : [
            // Every column a block decides, so one that was emptied is emptied here too.
            'stored_file_id' => null, 'body' => null, 'url' => null, 'label' => null, 'description' => null, 'alt' => null,
            ...array_diff_key($content, ['review_reason' => true]),
            'thumbnail_file_id' => $files->get((string) ($block['thumbnail_id'] ?? ''))?->id,
        ];
    }
}
